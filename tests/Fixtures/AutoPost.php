<?php

namespace Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use ManticoreEloquent\Concerns\HasManticore;
use ManticoreSync\Concerns\SyncsToManticore;

/**
 * A relational row indexed in Manticore, whose vector Manticore generates from title and body.
 */
class AutoPost extends Model
{
    use HasManticore;
    use SyncsToManticore;

    protected $table = 't7_posts';

    protected $guarded = [];

    public $timestamps = false;
}
