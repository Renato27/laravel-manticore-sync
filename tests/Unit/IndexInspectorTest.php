<?php

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use ManticoreSync\Index\IndexInspector;
use ManticoreSync\Index\IndexSchema;
use Tests\TestCase;

uses(TestCase::class);

function t4Inspector(array $selects, ?array &$log = null): IndexInspector
{
    $log = [];
    $log2 = &$log;

    $connection = Mockery::mock(ConnectionInterface::class);
    $connection->shouldReceive('select')->andReturnUsing(function ($sql) use ($selects, &$log2) {
        $log2[] = $sql;

        return $selects[$sql] ?? [];
    });

    $resolver = Mockery::mock(ConnectionResolverInterface::class);
    $resolver->shouldReceive('connection')->with('manticore')->andReturn($connection);

    return new IndexInspector($resolver);
}

function t4Responses(): array
{
    return [
        'DESC docs' => [
            (object) ['Field' => 'id', 'Type' => 'bigint', 'Properties' => ''],
            (object) ['Field' => 'title', 'Type' => 'text', 'Properties' => 'indexed stored'],
        ],
        'SHOW CREATE TABLE docs' => [
            (object) ['Table' => 'docs', 'Create Table' => "CREATE TABLE docs (\nid bigint,\ntitle text\n)"],
        ],
    ];
}

it('builds a schema from DESC and SHOW CREATE TABLE', function () {
    $schema = t4Inspector(t4Responses(), $log)->schema('docs');

    expect($schema)->toBeInstanceOf(IndexSchema::class)
        ->and($schema->fields())->toBe(['title'])
        ->and($log)->toBe(['DESC docs', 'SHOW CREATE TABLE docs']);
});

it('caches the schema per index', function () {
    $inspector = t4Inspector(t4Responses(), $log);

    expect($inspector->schema('docs'))->toBe($inspector->schema('docs'))
        ->and($log)->toHaveCount(2);

    $inspector->forget('docs');
    $inspector->schema('docs');
    expect($log)->toHaveCount(4);

    $inspector->forget();
    $inspector->schema('docs');
    expect($log)->toHaveCount(6);
});

it('rejects invalid identifiers', function (string $name) {
    t4Inspector([])->schema($name);
})->with(['docs; DROP TABLE x', '1docs', 'a-b', ''])->throws(InvalidArgumentException::class);

it('detects Buddy in SHOW VERSION and caches it', function () {
    $inspector = t4Inspector(['SHOW VERSION' => [
        (object) ['Component' => 'Daemon', 'Version' => '29.9.0'],
        (object) ['Component' => 'Buddy', 'Version' => 'v4.4.3'],
    ]], $log);

    expect($inspector->buddyAvailable())->toBeTrue()
        ->and($inspector->buddyAvailable())->toBeTrue()
        ->and($log)->toBe(['SHOW VERSION']);
});

it('reports Buddy missing and can be marked unavailable', function () {
    $without = t4Inspector(['SHOW VERSION' => [(object) ['Component' => 'Daemon', 'Version' => '29.9.0']]]);
    expect($without->buddyAvailable())->toBeFalse();

    $with = t4Inspector(['SHOW VERSION' => [(object) ['Component' => 'Buddy', 'Version' => 'v4']]]);
    expect($with->buddyAvailable())->toBeTrue();
    $with->markBuddyUnavailable();
    expect($with->buddyAvailable())->toBeFalse();
});

it('is bound as a singleton', function () {
    expect(app(IndexInspector::class))->toBe(app(IndexInspector::class));
});

it('does not cache a failed Buddy lookup', function () {
    $calls = 0;
    $connection = Mockery::mock(ConnectionInterface::class);
    $connection->shouldReceive('select')->with('SHOW VERSION')->andReturnUsing(function () use (&$calls) {
        if (++$calls === 1) {
            throw new RuntimeException('gone away');
        }

        return [(object) ['Component' => 'Buddy', 'Version' => 'v4']];
    });
    $resolver = Mockery::mock(ConnectionResolverInterface::class);
    $resolver->shouldReceive('connection')->with('manticore')->andReturn($connection);
    $inspector = new IndexInspector($resolver);

    expect(fn () => $inspector->buddyAvailable())->toThrow(RuntimeException::class)
        ->and($inspector->buddyAvailable())->toBeTrue();
});
