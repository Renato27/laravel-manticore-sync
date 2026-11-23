<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ManticoreSync\Contracts\DocumentWriter;
use ManticoreSync\Exceptions\InvalidManticoreKey;
use ManticoreSync\Jobs\RemoveDocuments;
use ManticoreSync\Jobs\SyncDocuments;
use Tests\Fixtures\DerivedPost;
use Tests\Fixtures\Post;
use Tests\Fixtures\UuidPost;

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
    config(['manticore-sync.queue' => false, 'manticore-sync.after_commit' => true]);
});

function makePost(array $attributes = []): Post
{
    Bus::fake();
    $id = Post::create($attributes + ['title' => 'Hello', 'body' => 'World', 'price' => 10])->id;
    Bus::fake();

    return Post::find($id);
}

it('dispatches a full sync when a model is created', function () {
    Bus::fake();

    $post = Post::create(['title' => 'Hello', 'body' => 'World', 'price' => 10]);

    Bus::assertDispatchedSync(SyncDocuments::class, fn (SyncDocuments $job) => $job->models->count() === 1
        && $job->models->first()->is($post)
        && $job->changedFields === []);
    Bus::assertNotDispatchedSync(RemoveDocuments::class);
});

it('dispatches only the changed document field on update', function () {
    $post = makePost();
    $post->timestamps = false;

    $post->update(['title' => 'Changed']);

    Bus::assertDispatchedSync(SyncDocuments::class, fn (SyncDocuments $job) => $job->changedFields === [$post->id => ['title']]);
});

it('diffs an update made on the very instance that was just created', function () {
    Bus::fake();
    $post = Post::create(['title' => 'Hello', 'body' => 'World', 'price' => 1]);
    Bus::fake();
    $post->timestamps = false;

    $post->update(['price' => 2]);

    Bus::assertDispatchedSyncTimes(SyncDocuments::class, 1);
    Bus::assertDispatchedSync(SyncDocuments::class, fn (SyncDocuments $job) => $job->changedFields === [$post->id => ['price']]);
});

it('keeps the old raw values available inside the saved event', function () {
    $post = makePost();
    $seen = [];
    Post::saved(function (Post $model) use (&$seen) {
        $seen = [$model->getRawOriginal('title'), $model->title];
    });

    $post->update(['title' => 'Changed']);

    expect($seen)->toBe(['Hello', 'Changed']);
});

it('dispatches nothing when a save changes nothing', function () {
    $post = makePost();

    $post->save();
    $post->title = 'Hello';
    $post->save();

    Bus::assertNothingDispatched();
});

it('reports document fields rather than model attributes in changedFields', function () {
    Bus::fake();
    $post = DerivedPost::find(DerivedPost::create(['title' => 'a', 'price' => 1])->id);
    Bus::fake();

    $post->update(['title' => 'b']);
    Bus::assertDispatchedSync(SyncDocuments::class, fn (SyncDocuments $job) => $job->changedFields === [$post->id => ['headline']]);

    Bus::fake();
    $post->update(['body' => 'only an attribute outside the document']);
    Bus::assertNothingDispatched();
});

it('dispatches a remove with index and id on delete', function () {
    $post = makePost();

    $post->delete();

    Bus::assertDispatchedSync(RemoveDocuments::class, fn (RemoveDocuments $job) => $job->index === 'posts' && $job->ids === [$post->id]);
    Bus::assertNotDispatchedSync(SyncDocuments::class);
});

it('dispatches exactly one remove on force delete', function () {
    $post = makePost();

    $post->forceDelete();

    Bus::assertDispatchedSyncTimes(RemoveDocuments::class, 1);
    Bus::assertDispatchedSync(RemoveDocuments::class, fn (RemoveDocuments $job) => $job->ids === [$post->id]);
});

it('dispatches one remove when force deleting an already soft deleted model', function () {
    $post = makePost();
    $post->delete();
    Bus::fake();

    $post->forceDelete();

    Bus::assertDispatchedSyncTimes(RemoveDocuments::class, 1);
});

it('dispatches a full sync on restore', function () {
    $post = makePost();
    $post->delete();
    Bus::fake();

    $post->restore();

    Bus::assertDispatchedSyncTimes(SyncDocuments::class, 1);
    Bus::assertDispatchedSync(SyncDocuments::class, fn (SyncDocuments $job) => $job->changedFields === [] && $job->models->first()->is($post));
    Bus::assertNotDispatchedSync(RemoveDocuments::class);
});

it('diffs a later update after a restore halted by a restoring listener', function () {
    $post = makePost();
    $post->delete();
    Post::restoring(fn () => false);
    $post->restore();
    Bus::fake();
    $post->timestamps = false;

    $post->update(['price' => 77]);

    Bus::assertDispatchedSyncTimes(SyncDocuments::class, 1);
    Bus::assertDispatchedSync(SyncDocuments::class, fn (SyncDocuments $job) => $job->changedFields === [$post->id => ['price']]);
})->afterEach(function () {
    Post::flushEventListeners();
    Post::clearBootedModels();
});

it('syncs exactly once after a restore halted by a saving listener when a later update persists it', function () {
    $post = makePost();
    $post->delete();
    $halt = true;
    Post::saving(function () use (&$halt) {
        return $halt ? false : null;
    });
    $post->restore();
    $halt = false;
    Bus::fake();

    $post->update(['price' => 77]);

    Bus::assertDispatchedSyncTimes(SyncDocuments::class, 1);
    Bus::assertNotDispatchedSync(RemoveDocuments::class);
})->afterEach(function () {
    Post::flushEventListeners();
    Post::clearBootedModels();
});

it('dispatches one full sync when a trashed model is un-trashed by a direct save', function () {
    $post = makePost();
    $post->delete();
    Bus::fake();

    $post->deleted_at = null;
    $post->save();

    Bus::assertDispatchedSyncTimes(SyncDocuments::class, 1);
    Bus::assertDispatchedSync(SyncDocuments::class, fn (SyncDocuments $job) => $job->changedFields === []);
});

it('does nothing when sync is disabled in config', function () {
    config(['manticore-sync.enabled' => false]);
    Bus::fake();

    $post = Post::create(['title' => 'x']);
    $post->update(['title' => 'y']);
    $post->delete();

    Bus::assertNothingDispatched();
});

it('does nothing inside withoutSyncingToManticore and returns the callback result', function () {
    Bus::fake();

    $result = Post::withoutSyncingToManticore(function () {
        expect(Post::isSyncingToManticore())->toBeFalse();
        Post::create(['title' => 'x'])->delete();

        return 'done';
    });

    expect($result)->toBe('done')
        ->and(Post::isSyncingToManticore())->toBeTrue();
    Bus::assertNothingDispatched();
});

it('restores the syncing flag when the callback throws', function () {
    try {
        Post::withoutSyncingToManticore(fn () => throw new RuntimeException('boom'));
    } catch (RuntimeException) {
    }

    expect(Post::isSyncingToManticore())->toBeTrue();
});

it('removes the document when shouldSyncToManticore is false', function () {
    $post = makePost();
    Post::$shouldSync = false;

    $post->update(['title' => 'Hidden']);

    Bus::assertDispatchedSync(RemoveDocuments::class, fn (RemoveDocuments $job) => $job->ids === [$post->id]);
    Bus::assertNotDispatchedSync(SyncDocuments::class);
});

it('computes changedFields for an update inside a committed transaction', function () {
    $post = makePost();

    DB::transaction(function () use ($post) {
        $post->update(['price' => 99]);
        Bus::assertNothingDispatched();
    });

    Bus::assertDispatchedSync(SyncDocuments::class, fn (SyncDocuments $job) => in_array('price', $job->changedFields[$post->id], true)
        && ! in_array('title', $job->changedFields[$post->id], true));
});

it('dispatches nothing when the transaction rolls back', function () {
    $post = makePost();

    try {
        DB::transaction(function () use ($post) {
            $post->update(['price' => 99]);
            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    Bus::assertNothingDispatched();
});

it('dispatches inside a transaction when after_commit is disabled', function () {
    config(['manticore-sync.after_commit' => false]);
    $post = makePost();

    DB::transaction(function () use ($post) {
        $post->update(['price' => 99]);
        Bus::assertDispatchedSyncTimes(SyncDocuments::class, 1);
    });
});

it('queues the jobs on the configured connection and queue', function () {
    config(['manticore-sync.queue' => 'redis', 'manticore-sync.queue_name' => 'search']);
    Bus::fake();

    $post = Post::create(['title' => 'x']);
    $post->delete();

    Bus::assertDispatched(SyncDocuments::class, fn (SyncDocuments $job) => $job->connection === 'redis' && $job->queue === 'search');
    Bus::assertDispatched(RemoveDocuments::class, fn (RemoveDocuments $job) => $job->connection === 'redis' && $job->queue === 'search');
    Bus::assertNotDispatchedSync(SyncDocuments::class);
});

it('derives the index, document and key defaults', function () {
    $post = makePost();

    expect($post->searchableAs())->toBe('posts')
        ->and($post->manticoreKey())->toBe($post->id)
        ->and($post->manticoreVectors())->toBe([])
        ->and($post->toManticoreDocument())->not->toHaveKey('id')
        ->and($post->toManticoreDocument())->toHaveKeys(['title', 'body', 'price']);
});

it('dispatches manual sync and remove', function () {
    $post = makePost();

    $post->syncToManticore();
    $post->removeFromManticore();

    Bus::assertDispatchedSync(SyncDocuments::class, fn (SyncDocuments $job) => $job->changedFields === []);
    Bus::assertDispatchedSync(RemoveDocuments::class, fn (RemoveDocuments $job) => $job->ids === [$post->id]);
});

it('takes a UUID key as the document id, in the lowercase Manticore reads it back in', function () {
    $post = new UuidPost;
    $post->id = '9B1DEB4D-3B7D-4BAD-9BDD-2B0D7B3DCB6D';

    expect($post->manticoreKey())->toBe('9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d');
});

it('rejects keys that are neither positive integers nor UUIDs Manticore accepts', function () {
    $post = new UuidPost;
    $post->id = '00000000-0000-0000-0000-000000000000';

    expect(fn () => $post->manticoreKey())->toThrow(InvalidManticoreKey::class, 'manticoreKey()');

    foreach ([0, -3, '0', 'abc', null] as $bad) {
        $post = new Post;
        $post->id = $bad;
        expect(fn () => $post->manticoreKey())->toThrow(InvalidManticoreKey::class);
    }

    $post->id = '42';
    expect($post->manticoreKey())->toBe(42);
});

it('hands the models and changed fields to the writer when a sync job runs', function () {
    $writer = Mockery::mock(DocumentWriter::class);
    $models = new Collection([makePost()]);
    $writer->shouldReceive('sync')->once()->with($models, [1 => ['title']]);

    (new SyncDocuments($models, [1 => ['title']]))->handle($writer);
});

it('hands the index and ids to the writer when a remove job runs', function () {
    $writer = Mockery::mock(DocumentWriter::class);
    $writer->shouldReceive('remove')->once()->with('posts', [1, 2]);

    (new RemoveDocuments('posts', [1, 2]))->handle($writer);
});
