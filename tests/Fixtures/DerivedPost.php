<?php

namespace Tests\Fixtures;

class DerivedPost extends Post
{
    /**
     * @return array<string, mixed>
     */
    public function toManticoreDocument(): array
    {
        return ['headline' => strtoupper((string) $this->title), 'price' => $this->price];
    }
}
