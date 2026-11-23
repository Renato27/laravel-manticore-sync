<?php

namespace ManticoreSync\Concerns;

use Illuminate\Support\Collection;
use InvalidArgumentException;
use ManticoreEloquent\Database\Query\DocumentId;
use ManticoreSync\Exceptions\InvalidManticoreKey;
use ManticoreSync\Jobs\RemoveDocuments;
use ManticoreSync\Jobs\SyncDocuments;
use ManticoreSync\Observers\ManticoreObserver;

trait SyncsToManticore
{
    /**
     * Per-class switch flipped by withoutSyncingToManticore().
     *
     * @var array<class-string, bool>
     */
    protected static array $manticoreSyncingDisabled = [];

    /**
     * Register the observer's handlers (observe() cannot be called while a model is booting).
     *
     * @return void
     */
    public static function bootSyncsToManticore(): void
    {
        foreach (['created', 'updated', 'deleted', 'forceDeleted'] as $event) {
            static::registerModelEvent($event, fn ($model) => app(ManticoreObserver::class)->{$event}($model));
        }
    }

    /**
     * The index this model is written to.
     *
     * @return string
     */
    public function searchableAs(): string
    {
        return $this->getTable();
    }

    /**
     * The document sent to the index: every attribute except the primary key.
     *
     * @return array<string, mixed>
     */
    public function toManticoreDocument(): array
    {
        return array_diff_key($this->attributesToArray(), [$this->getKeyName() => true]);
    }

    /**
     * The Manticore document id: a positive integer, or a UUID in the lowercase Manticore
     * reads it back in.
     *
     * @return int|string
     *
     * @throws \ManticoreSync\Exceptions\InvalidManticoreKey
     */
    public function manticoreKey(): int|string
    {
        $key = $this->getKey();

        try {
            $id = is_int($key) || is_string($key) ? DocumentId::normalize($key) : null;
        } catch (InvalidArgumentException) {
            $id = null;
        }

        if ($id === null) {
            throw InvalidManticoreKey::forModel(static::class, $key);
        }

        return is_string($id) ? strtolower($id) : $id;
    }

    /**
     * Whether this model belongs in the index; when false, saving removes it.
     *
     * @return bool
     */
    public function shouldSyncToManticore(): bool
    {
        return true;
    }

    /**
     * Vectors computed by the app, keyed by document field:
     * ['embedding' => ['sources' => ['title', 'body'], 'using' => fn () => [...floats]]].
     *
     * @return array<string, array{sources: list<string>, using: callable}>
     */
    public function manticoreVectors(): array
    {
        return [];
    }

    /**
     * Dispatch a full sync of this model.
     *
     * @return void
     */
    public function syncToManticore(): void
    {
        SyncDocuments::send(new Collection([$this]));
    }

    /**
     * Dispatch the removal of this model's document.
     *
     * @return void
     */
    public function removeFromManticore(): void
    {
        RemoveDocuments::send($this->searchableAs(), [$this->manticoreKey()]);
    }

    /**
     * Run the callback with the observer muted for this model class.
     *
     * @param  callable  $callback
     * @return mixed
     */
    public static function withoutSyncingToManticore(callable $callback): mixed
    {
        $previous = static::$manticoreSyncingDisabled[static::class] ?? false;
        static::$manticoreSyncingDisabled[static::class] = true;

        try {
            return $callback();
        } finally {
            static::$manticoreSyncingDisabled[static::class] = $previous;
        }
    }

    /**
     * @return bool
     */
    public static function isSyncingToManticore(): bool
    {
        return ! (static::$manticoreSyncingDisabled[static::class] ?? false);
    }
}
