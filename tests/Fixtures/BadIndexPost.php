<?php

namespace Tests\Fixtures;

class BadIndexPost extends Post
{
    /**
     * @return string
     */
    public function searchableAs(): string
    {
        return 'posts; DROP TABLE x';
    }
}
