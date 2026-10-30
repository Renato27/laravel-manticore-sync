<?php

namespace ManticoreSync\Index;

class IndexSchema
{
    /**
     * @var array<string, array{type: string, properties: string}>
     */
    protected array $columns = [];

    /**
     * @var array<string, string>
     */
    protected array $definitions = [];

    /**
     * @param  iterable<int, object|array<string, mixed>>  $descRows  Rows of DESC <index>.
     * @param  string  $createTable  The text of SHOW CREATE TABLE <index>.
     */
    public function __construct(iterable $descRows, string $createTable)
    {
        foreach ($descRows as $row) {
            $row = (array) $row;

            $name = (string) ($row['Field'] ?? reset($row));

            if (strtolower($name) === 'id') {
                continue;
            }

            $this->columns[$name] = [
                'type'       => strtolower(trim((string) ($row['Type'] ?? ''))),
                'properties' => strtolower(trim((string) ($row['Properties'] ?? ''))),
            ];
        }

        foreach (preg_split('/\R/', $createTable) ?: [] as $line) {
            if (preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)\s+(.*?),?\s*$/', $line, $m) && isset($this->columns[$m[1]])) {
                $this->definitions[$m[1]] = $m[2];
            }
        }
    }

    /**
     * Column names, without the id.
     *
     * @return list<string>
     */
    public function fields(): array
    {
        return array_keys($this->columns);
    }

    /**
     * @param  string  $field
     * @return bool
     */
    public function hasField(string $field): bool
    {
        return isset($this->columns[$field]);
    }

    /**
     * The DESC type of a field (e.g. `text`, `uint`, `mva`, `float_vector`), null when absent.
     *
     * @param  string  $field
     * @return string|null
     */
    public function type(string $field): ?string
    {
        return $this->columns[$field]['type'] ?? null;
    }

    /**
     * @param  string  $field
     * @return bool
     */
    public function isFullText(string $field): bool
    {
        return $this->hasField($field)
            && $this->columns[$field]['type'] === 'text'
            && $this->hasProperty($field, 'indexed');
    }

    /**
     * @param  string  $field
     * @return bool
     */
    public function isStored(string $field): bool
    {
        return $this->isText($field) && $this->hasProperty($field, 'stored');
    }

    /**
     * Any text column, full-text indexed or stored only; UPDATE can change neither.
     *
     * @param  string  $field
     * @return bool
     */
    public function isText(string $field): bool
    {
        return $this->hasField($field) && $this->columns[$field]['type'] === 'text';
    }

    /**
     * True when every full-text field keeps its original text (a partial REPLACE needs that).
     *
     * @return bool
     */
    public function allFullTextStored(): bool
    {
        foreach ($this->fields() as $field) {
            if ($this->isFullText($field) && ! $this->isStored($field)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  string  $field
     * @return bool
     */
    public function isColumnar(string $field): bool
    {
        if (! $this->hasField($field)) {
            return false;
        }

        return $this->hasProperty($field, 'columnar')
            || preg_match("/\bengine\s*=\s*'columnar'/i", $this->definitions[$field] ?? '') === 1;
    }

    /**
     * @param  string  $field
     * @return bool
     */
    public function isRowWiseAttribute(string $field): bool
    {
        return $this->hasField($field)
            && ! $this->isText($field)
            && ! $this->isColumnar($field)
            && ! $this->isVector($field);
    }

    /**
     * @param  string  $field
     * @return bool
     */
    public function isVector(string $field): bool
    {
        return $this->hasField($field) && $this->columns[$field]['type'] === 'float_vector';
    }

    /**
     * @return list<string>
     */
    public function vectors(): array
    {
        return array_values(array_filter($this->fields(), fn (string $field) => $this->isVector($field)));
    }

    /**
     * The FROM fields when Manticore generates the vector (MODEL_NAME), null when the app does.
     *
     * @param  string  $vector
     * @return list<string>|null
     */
    public function autoEmbeddingSources(string $vector): ?array
    {
        if (! $this->isVector($vector)) {
            return null;
        }

        $definition = $this->definitions[$vector] ?? '';

        if (preg_match("/\bmodel_name\s*=\s*'/i", $definition) !== 1
            || preg_match("/\bfrom\s*=\s*'([^']*)'/i", $definition, $m) !== 1) {
            return null;
        }

        return array_values(array_filter(array_map('trim', explode(',', $m[1])), fn (string $s) => $s !== ''));
    }

    /**
     * @param  string  $field
     * @param  string  $property
     * @return bool
     */
    protected function hasProperty(string $field, string $property): bool
    {
        return in_array($property, preg_split('/[\s,]+/', $this->columns[$field]['properties']) ?: [], true);
    }
}
