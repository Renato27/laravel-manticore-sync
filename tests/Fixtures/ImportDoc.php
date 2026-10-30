<?php

namespace Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use ManticoreSync\Concerns\SyncsToManticore;

class ImportDoc extends Model
{
    use SyncsToManticore;

    protected $table = 't6_docs';

    protected $guarded = [];

    public $timestamps = false;
}
