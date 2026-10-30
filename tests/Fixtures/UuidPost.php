<?php

namespace Tests\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUuids;

class UuidPost extends Post
{
    use HasUuids;
}
