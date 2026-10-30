<?php

namespace Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use ManticoreSync\Concerns\SyncsToManticore;

class Post extends Model
{
    use SoftDeletes;
    use SyncsToManticore;

    protected $table = 'posts';

    protected $guarded = [];

    public static bool $shouldSync = true;

    /**
     * @return bool
     */
    public function shouldSyncToManticore(): bool
    {
        return static::$shouldSync;
    }
}
