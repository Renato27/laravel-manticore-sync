<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Schema;
use ManticoreSync\Contracts\DocumentWriter;
use ManticoreSync\Jobs\RemoveDocuments;
use ManticoreSync\Jobs\SyncDocuments;
use Tests\Fixtures\BadIndexPost;
use Tests\Fixtures\NotSearchable;
use Tests\Fixtures\Post;
use Tests\Fixtures\RecordingManticoreConnection;

beforeEach(function () {
    Schema::create('posts', function (Blueprint $table) {
        $table->increments('id');
        $table->string('title')->nullable();
        $table->text('body')->nullable();
        $table->integer('price')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });

    Post::$shouldSync = true;
    config(['manticore-sync.queue' => false, 'manticore-sync.chunk' => 500]);

    Post::withoutSyncingToManticore(function () {
        foreach (range(1, 25) as $i) {
            Post::create(['title' => "Post $i", 'body' => 'x', 'price' => $i]);
        }
    });

    $this->writer = new class implements DocumentWriter {
        public array $synced = [];

        public array $removed = [];

        public function sync(Collection $models, array $changedFields = []): void
        {
            $this->synced[] = ['ids' => $models->modelKeys(), 'changed' => $changedFields];
        }

        public function remove(string $index, array $ids): void
        {
            $this->removed[] = [$index, $ids];
        }
    };
    $this->app->instance(DocumentWriter::class, $this->writer);

    $this->manticore = new RecordingManticoreConnection;
    $this->app['db']->extend('recording', fn () => $this->manticore);
    config(['database.connections.recording' => ['driver' => 'recording'], 'manticore-eloquent.connection' => 'recording']);
});

it('imports every record in chunks through the writer', function () {
    $this->artisan('manticore:import', ['model' => Post::class, '--chunk' => 10])
        ->expectsOutputToContain('Imported 25 records')
        ->assertSuccessful();

    expect(array_map(fn ($c) => count($c['ids']), $this->writer->synced))->toBe([10, 10, 5])
        ->and($this->writer->synced[0]['changed'])->toBe([])
        ->and($this->manticore->statements)->toBe([]);
});

it('uses the configured chunk size by default', function () {
    config(['manticore-sync.chunk' => 20]);

    $this->artisan('manticore:import', ['model' => Post::class])->assertSuccessful();

    expect(array_map(fn ($c) => count($c['ids']), $this->writer->synced))->toBe([20, 5]);
});

it('skips soft deleted records', function () {
    Post::find(3)->delete();

    $this->artisan('manticore:import', ['model' => Post::class])
        ->expectsOutputToContain('Imported 24 records');

    expect($this->writer->synced[0]['ids'])->not->toContain(3);
});

it('skips records that should not be synced without removing them', function () {
    Post::$shouldSync = false;

    $this->artisan('manticore:import', ['model' => Post::class])
        ->expectsOutputToContain('Imported 0 records');

    expect($this->writer->synced)->toBe([])->and($this->writer->removed)->toBe([]);
});

it('truncates the index on the manticore connection with --fresh', function () {
    $this->artisan('manticore:import', ['model' => Post::class, '--fresh' => true])->assertSuccessful();

    expect($this->manticore->sql())->toBe(['TRUNCATE TABLE posts']);
});

it('does not truncate without --fresh', function () {
    $this->artisan('manticore:import', ['model' => Post::class])->assertSuccessful();

    expect($this->manticore->sql())->toBe([]);
});

it('refuses an index name that is not a plain identifier', function () {
    $this->artisan('manticore:import', ['model' => BadIndexPost::class, '--fresh' => true])->assertFailed();

    expect($this->manticore->statements)->toBe([])->and($this->writer->synced)->toBe([]);
});

it('fails for a class that does not use the trait', function () {
    $this->artisan('manticore:import', ['model' => NotSearchable::class])
        ->expectsOutputToContain('SyncsToManticore')
        ->assertFailed();

    expect($this->writer->synced)->toBe([]);
});

it('fails for a class that does not exist', function () {
    $this->artisan('manticore:import', ['model' => 'App\\Nope'])->assertFailed();
});

it('syncs a query in chunks with the builder macro', function () {
    Post::query()->where('price', '<=', 12)->syncToManticore(5);

    expect(array_map(fn ($c) => count($c['ids']), $this->writer->synced))->toBe([5, 5, 2]);
});

it('queues the sync jobs per chunk when a queue is configured', function () {
    config(['manticore-sync.queue' => 'redis']);
    Bus::fake();

    Post::query()->syncToManticore(10);

    Bus::assertDispatched(SyncDocuments::class, 3);
    expect($this->writer->synced)->toBe([]);
});

it('removes a query from the index in chunks with the builder macro', function () {
    Post::query()->where('price', '<=', 12)->removeFromManticore(5);

    expect($this->writer->removed)->toBe([
        ['posts', [1, 2, 3, 4, 5]],
        ['posts', [6, 7, 8, 9, 10]],
        ['posts', [11, 12]],
    ]);
});

it('queues the removal jobs when a queue is configured', function () {
    config(['manticore-sync.queue' => 'redis']);
    Bus::fake();

    Post::query()->removeFromManticore(10);

    Bus::assertDispatched(RemoveDocuments::class, 3);
});

it('throws from the macros when the model does not use the trait', function () {
    NotSearchable::query()->syncToManticore();
})->throws(InvalidArgumentException::class, 'SyncsToManticore');

it('throws from removeFromManticore when the model does not use the trait', function () {
    NotSearchable::query()->removeFromManticore();
})->throws(InvalidArgumentException::class, 'SyncsToManticore');
