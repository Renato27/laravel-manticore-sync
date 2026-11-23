<?php

namespace Tests\Fixtures;

use Closure;
use Exception;
use Illuminate\Database\QueryException;
use ManticoreEloquent\Database\ManticoreConnection;
use RuntimeException;

/**
 * A Manticore connection that never touches a server: it records every statement, answers the
 * existence SELECT from $documents and can be told to fail statements matching a pattern.
 */
class RecordingManticoreConnection extends ManticoreConnection
{
    /**
     * @var list<array{sql: string, bindings: array<int, mixed>}>
     */
    public array $statements = [];

    /**
     * Stored documents by id: the columns the SELECT can read back (e.g. a vector string).
     *
     * @var array<int, array<string, mixed>>
     */
    public array $documents = [];

    public ?string $failPattern = null;

    public function __construct()
    {
        parent::__construct(fn () => throw new RuntimeException('No PDO in unit tests.'), '', '', ['name' => 'manticore']);
    }

    /**
     * @return list<string>
     */
    public function sql(): array
    {
        return array_column($this->statements, 'sql');
    }

    /**
     * @param  string  $prefix
     * @return list<array{sql: string, bindings: array<int, mixed>}>
     */
    public function statementsStartingWith(string $prefix): array
    {
        return array_values(array_filter($this->statements, fn (array $s) => str_starts_with($s['sql'], $prefix)));
    }

    /**
     * @param  string  $query
     * @param  array<int, mixed>  $bindings
     * @param  \Closure  $callback
     * @return mixed
     */
    protected function run($query, $bindings, Closure $callback)
    {
        // The driver's own DESC (column types for casting); no columns leaves values as given.
        if (str_starts_with($query, 'DESC ')) {
            return [];
        }

        $this->statements[] = ['sql' => $query, 'bindings' => $bindings];

        if ($this->failPattern !== null && preg_match($this->failPattern, $query)) {
            throw new QueryException('manticore', $query, $bindings, new Exception('Buddy is not running'));
        }

        if (str_starts_with($query, 'select')) {
            return array_values(array_map(
                fn ($id) => (object) (['id' => $id] + $this->documents[$id]),
                array_filter($bindings, fn ($id) => isset($this->documents[$id]))
            ));
        }

        return str_starts_with($query, 'replace') ? true : 1;
    }
}
