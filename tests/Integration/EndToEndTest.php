<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ManticoreEloquent\Eloquent\Casts\VectorCast;
use Tests\Fixtures\AutoPost;

beforeEach(function () {
    $this->app['config']->set('manticore-eloquent.host', getenv('MANTICORE_HOST') ?: '127.0.0.1');
    $this->app['config']->set('manticore-eloquent.port', getenv('MANTICORE_PORT') ?: 9306);
    $this->app['config']->set('manticore-sync.queue', false);

    try {
        DB::connection('manticore')->getPdo();
    } catch (\Throwable $e) {
        $this->markTestSkipped('Manticore not reachable: ' . $e->getMessage());
    }

    $components = array_column(DB::connection('manticore')->select('SHOW VERSION'), 'Component');

    if (! in_array('Embeddings', $components, true)) {
        $this->markTestSkipped('This Manticore has no auto-embeddings.');
    }

    DB::connection('manticore')->statement('DROP TABLE IF EXISTS t7_posts');
    DB::connection('manticore')->statement(
        "CREATE TABLE t7_posts (title text, body text, tag text, price int, emb float_vector knn_type='hnsw' hnsw_similarity='L2' model_name='sentence-transformers/all-MiniLM-L6-v2' from='title,body')"
    );

    Schema::create('t7_posts', function (Blueprint $table) {
        $table->increments('id');
        $table->string('title');
        $table->text('body');
        $table->string('tag');
        $table->integer('price');
    });
});

afterEach(function () {
    try {
        DB::connection('manticore')->statement('DROP TABLE IF EXISTS t7_posts');
    } catch (\Throwable) {
    }
});

/**
 * @return array<string, mixed>|null  the document in the index, with the vector as a list of floats
 */
function t7Doc(int $id): ?array
{
    $row = DB::connection('manticore')->table('t7_posts')->where('id', $id)->first();

    if ($row === null) {
        return null;
    }

    $row = (array) $row;
    $row['emb'] = (new VectorCast)->get(null, 'emb', $row['emb'], []);

    return $row;
}

function t7Post(): AutoPost
{
    return AutoPost::create(['title' => 'red apple', 'body' => 'a sweet fruit', 'tag' => 'a', 'price' => 10]);
}

it('indexes a created model with a generated vector', function () {
    $post = t7Post();

    $doc = t7Doc($post->id);

    expect($doc)->toMatchArray(['title' => 'red apple', 'body' => 'a sweet fruit', 'tag' => 'a', 'price' => 10])
        ->and($doc['emb'])->toHaveCount(384)
        ->and(array_sum(array_map('abs', $doc['emb'])))->toBeGreaterThan(0.0);
});

it('keeps the vector when an attribute changes', function () {
    $post = t7Post();
    $before = t7Doc($post->id)['emb'];

    $post->update(['price' => 99]);

    expect(t7Doc($post->id)['price'])->toBe(99)
        ->and(t7Doc($post->id)['emb'])->toBe($before);
});

it('keeps the vector when a full-text field outside FROM changes', function () {
    $post = t7Post();
    $before = t7Doc($post->id)['emb'];

    $post->update(['tag' => 'b']);

    expect(t7Doc($post->id))->toMatchArray(['tag' => 'b', 'title' => 'red apple', 'price' => 10])
        ->and(t7Doc($post->id)['emb'])->toEqualWithDelta($before, 1e-5);
});

it('regenerates the vector when a source field changes', function () {
    $post = t7Post();
    $before = t7Doc($post->id)['emb'];

    $post->update(['title' => 'quantum chromodynamics']);

    $after = t7Doc($post->id);

    expect($after['title'])->toBe('quantum chromodynamics')
        ->and($after['body'])->toBe('a sweet fruit')
        ->and($after['emb'])->toHaveCount(384)
        ->and($after['emb'])->not->toEqualWithDelta($before, 1e-3);
});

it('removes the document when the model is deleted', function () {
    $post = t7Post();

    $post->delete();

    expect(t7Doc($post->id))->toBeNull();
});

it('finds the document through the driver on the manticore connection', function () {
    $post = t7Post();
    AutoPost::create(['title' => 'blue sky', 'body' => 'above', 'tag' => 'c', 'price' => 1]);

    $found = AutoPost::manticore()->match('apple')->get();

    expect($found)->toHaveCount(1)
        ->and($found->first()->id)->toBe($post->id)
        ->and($found->first()->getConnectionName())->toBe('manticore');
});

it('does not touch the index while syncing is muted', function () {
    AutoPost::withoutSyncingToManticore(fn () => t7Post());

    expect(DB::connection('manticore')->table('t7_posts')->count())->toBe(0);
});
