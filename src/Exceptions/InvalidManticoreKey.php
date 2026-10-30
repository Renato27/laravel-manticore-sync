<?php

namespace ManticoreSync\Exceptions;

use InvalidArgumentException;

class InvalidManticoreKey extends InvalidArgumentException
{
    /**
     * @param  string  $model
     * @param  mixed  $key
     * @return static
     */
    public static function forModel(string $model, mixed $key): static
    {
        return new static(sprintf(
            'The key [%s] of %s cannot be a Manticore document id, which must be a positive integer. '
            . 'Override manticoreKey() to map the model to an integer id (for example when using UUID keys).',
            is_scalar($key) ? (string) $key : get_debug_type($key),
            $model,
        ));
    }
}
