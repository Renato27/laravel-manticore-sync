<?php

namespace ManticoreSync\Writer;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use ManticoreEloquent\Eloquent\Casts\VectorCast;
use ManticoreSync\Contracts\DocumentWriter;
use ManticoreSync\Index\IndexSchema;
use ManticoreSync\Index\IndexInspector;
use Psr\Log\LoggerInterface;

/**
 * Picks, per document, the cheapest statement that leaves it correct:
 *
 *   step 0  SELECT id[, vectors] ... WHERE id IN (...) for every document that has a change list
 *   step 1  CREATE   full REPLACE: no change list, or the document is missing
 *   step 2  UPDATE   only row-wise attributes changed
 *   step 3  PARTIAL  full-text/columnar changed, no vector source changed
 *   step 4  a source changed: auto-embedding -> FULL without the vector, app vector -> PARTIAL with it
 *   step 5  FULL     full REPLACE resending the stored vectors, when partial REPLACE is unavailable
 *
 * @phpstan-type Plan array{
 *     model: \Illuminate\Database\Eloquent\Model,
 *     step: string,
 *     fields: list<string>,
 *     fresh: list<string>,
 *     vectors: array<string, array{sources: list<string>, using: callable|null}>,
 *     current: array<string, list<float>>
 * }
 */
class ManticoreDocumentWriter implements DocumentWriter
{
    protected const CREATE = 'create';

    protected const UPDATE = 'update';

    protected const PARTIAL = 'partial';

    protected const FULL = 'full';

    /**
     * App vectors computed during the current sync, by model object id and field.
     *
     * @var array<int, array<string, list<float>>>
     */
    protected array $computed = [];

    /**
     * @param  \ManticoreSync\Index\IndexInspector  $inspector
     * @param  \Illuminate\Database\ConnectionResolverInterface  $resolver
     * @param  \Illuminate\Contracts\Config\Repository  $config
     * @param  \ManticoreSync\Writer\ValueNormalizer  $normalizer
     * @param  \Psr\Log\LoggerInterface  $logger
     */
    public function __construct(
        protected IndexInspector $inspector,
        protected ConnectionResolverInterface $resolver,
        protected Repository $config,
        protected ValueNormalizer $normalizer,
        protected LoggerInterface $logger,
    ) {
    }

    /**
     * @param  \Illuminate\Support\Collection<int, \Illuminate\Database\Eloquent\Model>  $models
     * @param  array<int|string, list<string>>  $changedFields
     * @return void
     */
    public function sync(Collection $models, array $changedFields = []): void
    {
        try {
            foreach ($models->groupBy(fn (Model $model) => $model->searchableAs()) as $index => $group) {
                $this->syncIndex((string) $index, $group, $changedFields);
            }
        } finally {
            $this->computed = [];
        }
    }

    /**
     * @param  string  $index
     * @param  list<int|string>  $ids
     * @return void
     */
    public function remove(string $index, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $this->connection()->table($index)->whereIn('id', $ids)->delete();
    }

    /**
     * @param  string  $index
     * @param  \Illuminate\Support\Collection<int, \Illuminate\Database\Eloquent\Model>  $models
     * @param  array<int|string, list<string>>  $changedFields
     * @return void
     */
    protected function syncIndex(string $index, Collection $models, array $changedFields): void
    {
        $schema = $this->inspector->schema($index);
        $plans = [];

        foreach ($models as $model) {
            $key = $model->manticoreKey();

            $plan = array_key_exists($key, $changedFields)
                ? $this->planChange($index, $schema, $model, $changedFields[$key])
                : $this->planCreate($schema, $model);

            if ($plan !== null) {
                $plans[$key] = $plan;
            }
        }

        $this->write($index, $schema, $this->checkExistence($index, $schema, $plans));
    }

    /**
     * Step 1: write the whole document, regenerating every generated vector.
     *
     * @param  \ManticoreSync\Index\IndexSchema  $schema
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return Plan
     */
    protected function planCreate(IndexSchema $schema, Model $model): array
    {
        $vectors = $this->generatedVectors($schema, $model);

        return $this->plan($model, self::CREATE, [], array_keys($vectors), $vectors);
    }

    /**
     * Steps 2 to 5 for a document assumed to exist; null when nothing the index holds changed.
     *
     * @param  string  $index
     * @param  \ManticoreSync\Index\IndexSchema  $schema
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @param  list<string>  $changed
     * @return Plan|null
     */
    protected function planChange(string $index, IndexSchema $schema, Model $model, array $changed): ?array
    {
        $vectors = $this->generatedVectors($schema, $model);

        $stale = array_keys(array_filter($vectors, fn (array $vector) => array_intersect($vector['sources'], $changed) !== []));

        $fields = array_values(array_filter(
            $changed,
            fn (string $field) => $schema->hasField($field) && ! isset($vectors[$field])
        ));

        $this->logMissingFields($index, $model, array_values(array_filter($changed, fn (string $field) => ! $schema->hasField($field))));

        if ($fields === [] && $stale === []) {
            return null;
        }

        $regeneratedByManticore = array_filter($stale, fn (string $vector) => $vectors[$vector]['using'] === null);

        $step = match (true) {
            $stale === [] && $this->onlyRowWise($schema, $fields)          => self::UPDATE,
            $regeneratedByManticore !== []                                 => self::FULL,
            // Buddy's partial REPLACE takes numeric ids only; the driver's UUID fallback would
            // re-read the document and regenerate auto-embeddings, so a UUID goes to step 5.
            ! is_int($model->manticoreKey())                               => self::FULL,
            $this->partialReplaceEnabled() && $schema->allFullTextStored() => self::PARTIAL,
            default                                                        => self::FULL,
        };

        return $this->plan($model, $step, $fields, $stale, $vectors);
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @param  string  $step
     * @param  list<string>  $fields  changed fields the index holds
     * @param  list<string>  $fresh  generated vectors to regenerate (app: compute, auto: omit)
     * @param  array<string, array{sources: list<string>, using: callable|null}>  $vectors
     * @return Plan
     */
    protected function plan(Model $model, string $step, array $fields, array $fresh, array $vectors): array
    {
        return ['model' => $model, 'step' => $step, 'fields' => $fields, 'fresh' => $fresh, 'vectors' => $vectors, 'current' => []];
    }

    /**
     * Step 0: documents with a change list that turn out missing become CREATE (a partial REPLACE
     * would leave a half document, an UPDATE a silent no-op); FULL plans get their stored vectors.
     * Manticore returns 20 rows unless told otherwise, hence the explicit limit.
     *
     * @param  string  $index
     * @param  \ManticoreSync\Index\IndexSchema  $schema
     * @param  array<int|string, Plan>  $plans
     * @return array<int|string, Plan>
     */
    protected function checkExistence(string $index, IndexSchema $schema, array $plans): array
    {
        $ids = array_keys(array_filter($plans, fn (array $plan) => $plan['step'] !== self::CREATE));

        if ($ids === []) {
            return $plans;
        }

        $vectors = [];

        foreach ($ids as $id) {
            if ($plans[$id]['step'] === self::FULL) {
                $vectors = array_merge($vectors, $this->reusableVectors($schema, $plans[$id]));
            }
        }

        $vectors = array_values(array_unique($vectors));
        $found = [];

        $rows = $this->connection()->table($index)
            ->select(['id', ...$vectors])
            ->whereIn('id', $ids)
            ->limit(count($ids))
            ->get();

        foreach ($rows as $row) {
            $row = (array) $row;

            $found[$row['id']] = array_map(
                fn ($value) => (new VectorCast)->get(null, '', $value, []),
                array_intersect_key($row, array_flip($vectors))
            );
        }

        foreach ($ids as $id) {
            if (! isset($found[$id])) {
                $plans[$id] = $this->planCreate($schema, $plans[$id]['model']);
            } elseif ($plans[$id]['step'] === self::FULL) {
                $plans[$id]['current'] = $found[$id];
            }
        }

        return $plans;
    }

    /**
     * Vectors a FULL plan resends as stored instead of regenerating them.
     *
     * @param  \ManticoreSync\Index\IndexSchema  $schema
     * @param  Plan  $plan
     * @return list<string>
     */
    protected function reusableVectors(IndexSchema $schema, array $plan): array
    {
        return array_values(array_filter(
            $schema->vectors(),
            fn (string $vector) => ! in_array($vector, $plan['fresh'], true)
                && ($this->reuseVectors() || ! isset($plan['vectors'][$vector]))
        ));
    }

    /**
     * @param  string  $index
     * @param  \ManticoreSync\Index\IndexSchema  $schema
     * @param  array<int|string, Plan>  $plans
     * @return void
     */
    protected function write(string $index, IndexSchema $schema, array $plans): void
    {
        $replace = [];
        $fallback = [];

        foreach ($plans as $id => $plan) {
            if ($plan['step'] === self::UPDATE) {
                $this->update($index, $schema, $plan);
            } elseif ($plan['step'] !== self::PARTIAL) {
                $replace[$id] = $plan;
            } elseif (! $this->partialReplace($index, $schema, $plan)) {
                $fallback[$id] = ['step' => self::FULL] + $plan;
            }
        }

        if ($fallback !== []) {
            $replace += $this->checkExistence($index, $schema, $fallback);
        }

        $this->replace($index, $schema, $replace);
    }

    /**
     * Step 2: in-place UPDATE of the changed row-wise attributes.
     *
     * @param  string  $index
     * @param  \ManticoreSync\Index\IndexSchema  $schema
     * @param  Plan  $plan
     * @return void
     */
    protected function update(string $index, IndexSchema $schema, array $plan): void
    {
        $this->connection()->table($index)
            ->where('id', $plan['model']->manticoreKey())
            ->update($this->changedValues($schema, $plan));
    }

    /**
     * Steps 3 and 4 (app vector): REPLACE ... SET of the changed fields plus any recomputed vector.
     * False when partial REPLACE is unavailable or failed, so the caller falls back to step 5.
     *
     * @param  string  $index
     * @param  \ManticoreSync\Index\IndexSchema  $schema
     * @param  Plan  $plan
     * @return bool
     */
    protected function partialReplace(string $index, IndexSchema $schema, array $plan): bool
    {
        if (! $this->partialReplaceEnabled()) {
            return false;
        }

        $values = $this->changedValues($schema, $plan);

        foreach ($plan['fresh'] as $vector) {
            $values[$vector] = $this->normalizer->forColumn($this->computeVector($plan['model'], $vector, $plan['vectors'][$vector]['using']), $schema->type($vector));
        }

        try {
            $this->connection()->table($index)->replaceWhereId($plan['model']->manticoreKey(), $values);
        } catch (QueryException $e) {
            $this->inspector->markBuddyUnavailable();
            $this->logger->warning('Manticore partial REPLACE failed, falling back to a full REPLACE.', [
                'index' => $index,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * Steps 1, 4 (auto-embedding) and 5: full REPLACE, batched per set of columns.
     *
     * @param  string  $index
     * @param  \ManticoreSync\Index\IndexSchema  $schema
     * @param  array<int|string, Plan>  $plans
     * @return void
     */
    protected function replace(string $index, IndexSchema $schema, array $plans): void
    {
        $batches = [];

        foreach ($plans as $plan) {
            $row = $this->fullRow($schema, $plan);
            ksort($row);
            $batches[implode(',', array_keys($row))][] = $row;
        }

        foreach ($batches as $rows) {
            $this->connection()->table($index)->replace($rows);
        }
    }

    /**
     * Every field the index has (a full REPLACE resets whatever it omits). A generated vector is
     * omitted only when Manticore must regenerate it.
     *
     * @param  \ManticoreSync\Index\IndexSchema  $schema
     * @param  Plan  $plan
     * @return array<string, mixed>
     */
    protected function fullRow(IndexSchema $schema, array $plan): array
    {
        $document = $plan['model']->toManticoreDocument();
        $row = ['id' => $plan['model']->manticoreKey()];

        foreach ($schema->fields() as $field) {
            $value = $schema->isVector($field)
                ? $this->vectorValue($field, $plan, $document)
                : ($document[$field] ?? null);

            if ($value !== null || ! $schema->isVector($field)) {
                $row[$field] = $this->normalizer->forColumn($value, $schema->type($field));
            }
        }

        return $row;
    }

    /**
     * @param  string  $field
     * @param  Plan  $plan
     * @param  array<string, mixed>  $document
     * @return mixed  null to leave the column out
     */
    protected function vectorValue(string $field, array $plan, array $document): mixed
    {
        $current = $plan['current'][$field] ?? null;

        if (! isset($plan['vectors'][$field])) {
            return array_key_exists($field, $document) ? $document[$field] : $current;
        }

        if ($current !== null && ! in_array($field, $plan['fresh'], true)) {
            return $current;
        }

        $using = $plan['vectors'][$field]['using'];

        return $using === null ? null : $this->computeVector($plan['model'], $field, $using);
    }

    /**
     * @param  \ManticoreSync\Index\IndexSchema  $schema
     * @param  Plan  $plan
     * @return array<string, mixed>
     */
    protected function changedValues(IndexSchema $schema, array $plan): array
    {
        $document = $plan['model']->toManticoreDocument();
        $values = [];

        foreach ($plan['fields'] as $field) {
            $values[$field] = $this->normalizer->forColumn($document[$field] ?? null, $schema->type($field));
        }

        return $values;
    }

    /**
     * The index's vectors that the app or Manticore generates, with the fields they are built from.
     * An auto-embedding without FROM counts every text field as a source (worst case: a needless re-embed).
     *
     * @param  \ManticoreSync\Index\IndexSchema  $schema
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @return array<string, array{sources: list<string>, using: callable|null}>
     */
    protected function generatedVectors(IndexSchema $schema, Model $model): array
    {
        $app = $model->manticoreVectors();
        $vectors = [];

        foreach ($schema->vectors() as $vector) {
            if (isset($app[$vector])) {
                $vectors[$vector] = ['sources' => $app[$vector]['sources'], 'using' => $app[$vector]['using']];

                continue;
            }

            $sources = $schema->autoEmbeddingSources($vector);

            if ($sources !== null) {
                $vectors[$vector] = [
                    'sources' => $sources ?: array_values(array_filter($schema->fields(), fn (string $field) => $schema->isText($field))),
                    'using'   => null,
                ];
            }
        }

        return $vectors;
    }

    /**
     * Run an app vector's closure at most once per model and sync.
     *
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @param  string  $field
     * @param  callable  $using
     * @return list<float>
     */
    protected function computeVector(Model $model, string $field, callable $using): array
    {
        return $this->computed[spl_object_id($model)][$field] ??= array_values($using());
    }

    /**
     * @param  \ManticoreSync\Index\IndexSchema  $schema
     * @param  list<string>  $fields
     * @return bool
     */
    protected function onlyRowWise(IndexSchema $schema, array $fields): bool
    {
        foreach ($fields as $field) {
            if (! $schema->isRowWiseAttribute($field)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  string  $index
     * @param  \Illuminate\Database\Eloquent\Model  $model
     * @param  list<string>  $fields
     * @return void
     */
    protected function logMissingFields(string $index, Model $model, array $fields): void
    {
        if ($fields !== []) {
            $this->logger->debug("Ignoring changed fields the Manticore index [{$index}] does not have.", [
                'index'  => $index,
                'id'     => $model->manticoreKey(),
                'fields' => $fields,
            ]);
        }
    }

    /**
     * @return bool
     */
    protected function partialReplaceEnabled(): bool
    {
        $setting = $this->config->get('manticore-sync.partial_replace', 'auto');

        if ($setting === 'auto') {
            return $this->inspector->buddyAvailable();
        }

        return filter_var($setting, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return bool
     */
    protected function reuseVectors(): bool
    {
        return (bool) $this->config->get('manticore-sync.reuse_vectors', true);
    }

    /**
     * @return \Illuminate\Database\ConnectionInterface
     */
    protected function connection(): ConnectionInterface
    {
        return $this->resolver->connection((string) $this->config->get('manticore-eloquent.connection', 'manticore'));
    }
}
