<?php

use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use ManticoreSync\Writer\ValueNormalizer;
use Tests\TestCase;

uses(TestCase::class);

enum T5Status: string
{
    case Draft = 'draft';
}

function t5Sql(mixed $value): mixed
{
    return $value instanceof Expression
        ? 'expr:' . $value->getValue(DB::connection('manticore')->getQueryGrammar())
        : $value;
}

it('turns a list of integers into an integer tuple', function () {
    expect(t5Sql((new ValueNormalizer)->normalize([1, 2, 30])))->toBe('expr:(1, 2, 30)')
        ->and(t5Sql((new ValueNormalizer)->normalize(['4', '5'])))->toBe('expr:(4, 5)');
});

it('turns a list holding floats into a vector tuple through VectorCast', function () {
    expect(t5Sql((new ValueNormalizer)->normalize([0.1, 2, 0.5])))->toBe('expr:(0.1, 2.0, 0.5)');
});

it('turns an empty list into an empty tuple', function () {
    expect(t5Sql((new ValueNormalizer)->normalize([])))->toBe('expr:()');
});

it('json-encodes associative and nested arrays', function () {
    $normalizer = new ValueNormalizer;

    expect($normalizer->normalize(['a' => 1, 'b' => [2]]))->toBe('{"a":1,"b":[2]}')
        ->and($normalizer->normalize([[1, 2], [3]]))->toBe('[[1,2],[3]]')
        ->and($normalizer->normalize(['x', 'y']))->toBe('["x","y"]');
});

it('passes expressions, nulls and scalars through', function () {
    $normalizer = new ValueNormalizer;
    $expression = new Expression('(1, 2)');

    expect($normalizer->normalize($expression))->toBe($expression)
        ->and($normalizer->normalize(null))->toBeNull()
        ->and($normalizer->normalize('text'))->toBe('text')
        ->and($normalizer->normalize(7))->toBe(7)
        ->and($normalizer->normalize(1.5))->toBe(1.5);
});

it('converts booleans, dates and backed enums', function () {
    $normalizer = new ValueNormalizer;

    expect($normalizer->normalize(true))->toBe(1)
        ->and($normalizer->normalize(false))->toBe(0)
        ->and($normalizer->normalize(new DateTimeImmutable('2026-10-30T12:00:00Z')))->toBe(1793361600)
        ->and($normalizer->normalize(T5Status::Draft))->toBe('draft');
});

it('replaces null with the empty value of the column type, since Manticore rejects NULL', function () {
    $normalizer = new ValueNormalizer;

    expect($normalizer->forColumn(null, 'text'))->toBe('')
        ->and($normalizer->forColumn(null, 'string'))->toBe('')
        ->and($normalizer->forColumn(null, 'json'))->toBe('')
        ->and($normalizer->forColumn(null, 'uint'))->toBe(0)
        ->and($normalizer->forColumn(null, 'bigint'))->toBe(0)
        ->and($normalizer->forColumn(null, 'bool'))->toBe(0)
        ->and($normalizer->forColumn(null, 'timestamp'))->toBe(0)
        ->and(t5Sql($normalizer->forColumn(null, 'float')))->toBe('expr:0.0')
        ->and(t5Sql($normalizer->forColumn(null, 'mva')))->toBe('expr:()')
        ->and(t5Sql($normalizer->forColumn(null, 'mva64')))->toBe('expr:()')
        ->and(t5Sql($normalizer->forColumn(null, 'float_vector')))->toBe('expr:()');
});

it('sends numeric columns unquoted, since Manticore silently ignores a quoted UPDATE value', function () {
    $normalizer = new ValueNormalizer;

    expect($normalizer->forColumn('10', 'uint'))->toBe(10)
        ->and($normalizer->forColumn(true, 'bool'))->toBe(1)
        ->and(t5Sql($normalizer->forColumn('2.5', 'float')))->toBe('expr:2.5')
        ->and(t5Sql($normalizer->forColumn(3, 'float')))->toBe('expr:3.0')
        ->and($normalizer->forColumn('2026-10-30T12:00:00.000000Z', 'timestamp'))->toBe(1793361600)
        ->and($normalizer->forColumn(new DateTimeImmutable('2026-10-30T12:00:00Z'), 'timestamp'))->toBe(1793361600)
        ->and($normalizer->forColumn('1793361600', 'timestamp'))->toBe(1793361600);
});

it('json-encodes any array bound for a json column', function () {
    $normalizer = new ValueNormalizer;

    expect($normalizer->forColumn([1, 2], 'json'))->toBe('[1,2]')
        ->and($normalizer->forColumn(['a' => 1], 'json'))->toBe('{"a":1}')
        ->and($normalizer->forColumn('{"a":1}', 'json'))->toBe('{"a":1}');
});

it('sends text columns as strings and lists as tuples', function () {
    $normalizer = new ValueNormalizer;

    expect($normalizer->forColumn(5, 'text'))->toBe('5')
        ->and($normalizer->forColumn('hello', 'string'))->toBe('hello')
        ->and(t5Sql($normalizer->forColumn([3, 4], 'mva')))->toBe('expr:(3, 4)')
        ->and(t5Sql($normalizer->forColumn([3.0, '4'], 'mva64')))->toBe('expr:(3, 4)')
        ->and(t5Sql($normalizer->forColumn([0.25, 1], 'float_vector')))->toBe('expr:(0.25, 1.0)');
});
