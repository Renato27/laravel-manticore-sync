<?php

namespace Tests\Fixtures;

/**
 * VectorDoc keyed by a UUID, for an index declared with `id uuid`.
 */
class UuidVectorDoc extends VectorDoc
{
    public $incrementing = false;

    protected $keyType = 'string';
}
