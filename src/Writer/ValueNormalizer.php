<?php

namespace ManticoreSync\Writer;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Query\Expression;
use ManticoreEloquent\Eloquent\Casts\VectorCast;

class ValueNormalizer
{
    /**
     * Column types Manticore stores as integers (DESC reports `int` as `uint`).
     */
    protected const INTEGER_TYPES = ['uint', 'int', 'integer', 'bigint', 'bool', 'timestamp'];

    /**
     * Column types written as a tuple.
     */
    protected const TUPLE_TYPES = ['mva', 'mva64', 'float_vector'];

    /**
     * Turn a document value into something Manticore accepts, without knowing the column.
     *
     * @param  mixed  $value
     * @return mixed
     */
    public function normalize(mixed $value): mixed
    {
        return match (true) {
            $value === null, $value instanceof Expression => $value,
            $value instanceof BackedEnum                  => $value->value,
            $value instanceof DateTimeInterface           => $value->getTimestamp(),
            is_bool($value)                               => (int) $value,
            is_array($value)                              => $this->normalizeArray($value),
            default                                       => $value,
        };
    }

    /**
     * Normalize a value for a column of the given DESC type. Manticore rejects NULL, so null
     * becomes the column's empty value; numbers go out unquoted, because an UPDATE given a
     * quoted number for a numeric column is silently ignored.
     *
     * @param  mixed  $value
     * @param  string|null  $type
     * @return mixed
     */
    public function forColumn(mixed $value, ?string $type): mixed
    {
        if ($value === null) {
            return $this->emptyValue($type);
        }

        if ($type === 'json' && is_array($value)) {
            return json_encode($value);
        }

        if (in_array($type, ['mva', 'mva64'], true) && is_array($value)) {
            return $this->integerTuple($value);
        }

        $value = $this->normalize($value);

        return match (true) {
            $value instanceof Expression                    => $value,
            $type === 'timestamp'                           => $this->timestamp($value),
            in_array($type, self::INTEGER_TYPES, true)      => (int) $value,
            $type === 'float'                               => $this->floatLiteral($value),
            in_array($type, ['text', 'string'], true)       => is_scalar($value) ? (string) $value : $value,
            default                                         => $value,
        };
    }

    /**
     * @param  string|null  $type
     * @return mixed
     */
    protected function emptyValue(?string $type): mixed
    {
        return match (true) {
            in_array($type, self::TUPLE_TYPES, true)   => new Expression('()'),
            in_array($type, self::INTEGER_TYPES, true) => 0,
            $type === 'float'                          => $this->floatLiteral(0),
            default                                    => '',
        };
    }

    /**
     * A list of numbers is a tuple (MVA or vector); anything else is JSON.
     *
     * @param  array<int|string, mixed>  $value
     * @return mixed
     */
    protected function normalizeArray(array $value): mixed
    {
        if (! array_is_list($value) || array_filter($value, fn ($item) => ! is_numeric($item)) !== []) {
            return json_encode($value);
        }

        if (array_filter($value, fn ($item) => filter_var($item, FILTER_VALIDATE_INT) === false) === []) {
            return $this->integerTuple($value);
        }

        return (new VectorCast)->set(null, '', $value, []);
    }

    /**
     * An integer tuple; UPDATE refuses a float tuple for an MVA column.
     *
     * @param  array<int|string, mixed>  $value
     * @return \Illuminate\Database\Query\Expression
     */
    protected function integerTuple(array $value): Expression
    {
        return new Expression('(' . implode(', ', array_map(fn ($item) => (int) $item, $value)) . ')');
    }

    /**
     * @param  mixed  $value
     * @return \Illuminate\Database\Query\Expression
     */
    protected function floatLiteral(mixed $value): Expression
    {
        return new Expression(var_export((float) $value, true));
    }

    /**
     * @param  mixed  $value
     * @return mixed
     */
    protected function timestamp(mixed $value): mixed
    {
        if (is_numeric($value)) {
            return (int) $value;
        }

        $time = is_string($value) ? strtotime($value) : false;

        return $time === false ? $value : $time;
    }
}
