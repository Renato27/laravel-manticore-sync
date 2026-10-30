<?php

use Illuminate\Support\Facades\DB;
use ManticoreSync\Index\IndexInspector;

beforeEach(function () {
    $this->app['config']->set('manticore-eloquent.host', getenv('MANTICORE_HOST') ?: '127.0.0.1');
    $this->app['config']->set('manticore-eloquent.port', getenv('MANTICORE_PORT') ?: 9306);

    try {
        DB::connection('manticore')->getPdo();
    } catch (\Throwable $e) {
        $this->markTestSkipped('Manticore not reachable: ' . $e->getMessage());
    }

    DB::connection('manticore')->statement('DROP TABLE IF EXISTS t4_docs');
    DB::connection('manticore')->statement(
        "CREATE TABLE t4_docs (title text, body text indexed, price int, tags multi, meta json, score float engine='columnar', emb float_vector knn_type='hnsw' hnsw_similarity='l2' knn_dims='3')"
    );
});

afterEach(function () {
    try {
        DB::connection('manticore')->statement('DROP TABLE IF EXISTS t4_docs');
    } catch (\Throwable) {
    }
});

it('classifies the real columns of an index', function () {
    $schema = app(IndexInspector::class)->schema('t4_docs');

    expect($schema->fields())->toBe(['title', 'body', 'price', 'tags', 'meta', 'score', 'emb'])
        ->and($schema->isFullText('title'))->toBeTrue()
        ->and($schema->isStored('title'))->toBeTrue()
        ->and($schema->isFullText('body'))->toBeTrue()
        ->and($schema->isStored('body'))->toBeFalse()
        ->and($schema->allFullTextStored())->toBeFalse()
        ->and($schema->isRowWiseAttribute('price'))->toBeTrue()
        ->and($schema->isRowWiseAttribute('tags'))->toBeTrue()
        ->and($schema->isRowWiseAttribute('meta'))->toBeTrue()
        ->and($schema->isColumnar('score'))->toBeTrue()
        ->and($schema->isRowWiseAttribute('score'))->toBeFalse()
        ->and($schema->vectors())->toBe(['emb'])
        ->and($schema->autoEmbeddingSources('emb'))->toBeNull();
});

it('finds Buddy on the test container', function () {
    expect(app(IndexInspector::class)->buddyAvailable())->toBeTrue();
});
