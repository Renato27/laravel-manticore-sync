<?php

namespace ManticoreSync\Contracts;

use Illuminate\Support\Collection;

interface DocumentWriter
{
    /**
     * Write the models' documents to their indexes, picking the cheapest correct statement.
     *
     * @param  \Illuminate\Support\Collection<int, \Illuminate\Database\Eloquent\Model>  $models
     * @param  array<int|string, list<string>>  $changedFields  document fields that changed, keyed by model key; a missing key means "full write"
     * @return void
     */
    public function sync(Collection $models, array $changedFields = []): void;

    /**
     * @param  string  $index
     * @param  list<int|string>  $ids
     * @return void
     */
    public function remove(string $index, array $ids): void;
}
