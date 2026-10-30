<?php

namespace Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use ManticoreSync\Concerns\SyncsToManticore;

/**
 * A document with an app-computed vector; the closure counts its calls.
 */
class VectorDoc extends Model
{
    use SyncsToManticore;

    protected $table = 't5_docs';

    protected $guarded = [];

    public $timestamps = false;

    public static int $embedCalls = 0;

    /**
     * @var array<string, list<string>>
     */
    public static array $vectorSources = ['emb' => ['title']];

    /**
     * @return array<string, array{sources: list<string>, using: callable}>
     */
    public function manticoreVectors(): array
    {
        return array_map(fn (array $sources) => [
            'sources' => $sources,
            'using'   => function () {
                static::$embedCalls++;

                return [(float) strlen((string) $this->title), 0.5, (float) static::$embedCalls];
            },
        ], static::$vectorSources);
    }
}
