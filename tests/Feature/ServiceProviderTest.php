<?php

use Illuminate\Support\Facades\DB;
use ManticoreSync\Contracts\DocumentWriter;
use ManticoreSync\ManticoreSyncServiceProvider;

it('merges the package config with its defaults', function () {
    expect(config('manticore-sync'))->toBe([
        'enabled'         => true,
        'queue'           => false,
        'queue_name'      => null,
        'chunk'           => 500,
        'after_commit'    => true,
        'partial_replace' => 'auto',
        'reuse_vectors'   => true,
    ]);
});

it('publishes the config under the config tag', function () {
    $paths = ManticoreSyncServiceProvider::pathsToPublish(ManticoreSyncServiceProvider::class, 'config');

    expect(array_keys($paths))->toHaveCount(1)
        ->and(realpath(array_keys($paths)[0]))->toBe(realpath(__DIR__ . '/../../config/manticore-sync.php'))
        ->and(array_values($paths)[0])->toEndWith('manticore-sync.php');
});

it('has the manticore connection registered by the driver', function () {
    expect(config('database.connections.manticore.driver'))->toBe('manticore')
        ->and(DB::connection('manticore'))->toBeInstanceOf(ManticoreEloquent\Database\ManticoreConnection::class);
});

it('defaults the app connection to in-memory sqlite', function () {
    expect(config('database.default'))->toBe('sqlite');
});

it('exposes the DocumentWriter contract with sync and remove', function () {
    $reflection = new ReflectionClass(DocumentWriter::class);

    expect($reflection->isInterface())->toBeTrue()
        ->and($reflection->getMethod('sync')->getNumberOfParameters())->toBe(2)
        ->and($reflection->getMethod('remove')->getNumberOfParameters())->toBe(2);
});
