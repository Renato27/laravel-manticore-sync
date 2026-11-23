<?php

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use ManticoreEloquent\Eloquent\Casts\VectorCast;
use ManticoreSync\Contracts\DocumentWriter;
use Tests\Fixtures\UuidVectorDoc;
use Tests\Fixtures\VectorDoc;

beforeEach(function () {
    $this->app['config']->set('manticore-eloquent.host', getenv('MANTICORE_HOST') ?: '127.0.0.1');
    $this->app['config']->set('manticore-eloquent.port', getenv('MANTICORE_PORT') ?: 9306);

    try {
        DB::connection('manticore')->getPdo();
    } catch (\Throwable $e) {
        $this->markTestSkipped('Manticore not reachable: ' . $e->getMessage());
    }

    VectorDoc::$embedCalls = 0;
    VectorDoc::$vectorSources = ['emb' => ['title']];

    DB::connection('manticore')->statement('DROP TABLE IF EXISTS t5_docs');
    DB::connection('manticore')->statement(
        "CREATE TABLE t5_docs (title text, body text, note text stored, price int, score float, tags multi, meta json, emb float_vector knn_type='hnsw' hnsw_similarity='l2' knn_dims='3')"
    );

    $this->queries = [];
    DB::connection('manticore')->listen(function ($query) {
        $kind = t5StatementKind($query->sql);

        if (! in_array($kind, ['desc', 'show'], true)) {
            $this->queries[] = $kind;
        }
    });
});

afterEach(function () {
    try {
        DB::connection('manticore')->statement('DROP TABLE IF EXISTS t5_docs');
    } catch (\Throwable) {
    }
});

/**
 * The statement kind, telling a partial REPLACE (`replace set`) from a full one (`replace values`).
 */
function t5StatementKind(string $sql): string
{
    $sql = strtolower(ltrim($sql));

    if (str_starts_with($sql, 'replace')) {
        return preg_match('/^replace into \S+ set .* where `?id`? = \?$/s', $sql) ? 'replace set' : 'replace values';
    }

    return strtok($sql, ' ');
}

function t5Make(int $id, array $attributes = []): VectorDoc
{
    return new VectorDoc(['id' => $id] + $attributes + [
        'title' => 'First title',
        'body'  => 'First body',
        'note'  => 'First note',
        'price' => 10,
        'score' => 1.5,
        'tags'  => [3, 4],
        'meta'  => ['color' => 'red'],
    ]);
}

function t5Row(int $id): ?array
{
    $row = DB::connection('manticore')->table('t5_docs')->where('id', $id)->first();

    if ($row === null) {
        return null;
    }

    $row = (array) $row;
    $row['emb'] = (new VectorCast)->get(null, 'emb', $row['emb'], []);

    return $row;
}

function t5Seed(object $test, VectorDoc $doc): void
{
    app(DocumentWriter::class)->sync(new Collection([$doc]));
    VectorDoc::$embedCalls = 0;
    $test->queries = [];
}

it('creates a full document with the app vector', function () {
    app(DocumentWriter::class)->sync(new Collection([t5Make(1)]));
    $queries = $this->queries;

    expect(t5Row(1))->toMatchArray([
        'title' => 'First title',
        'body'  => 'First body',
        'price' => 10,
        'tags'  => '3,4',
        'meta'  => '{"color":"red"}',
        'emb'   => [11.0, 0.5, 1.0],
    ])->and((float) t5Row(1)['score'])->toBe(1.5)
        ->and($queries)->toBe(['replace values'])
        ->and(VectorDoc::$embedCalls)->toBe(1);
});

it('updates a changed attribute in place and keeps the vector', function () {
    t5Seed($this, t5Make(1));

    app(DocumentWriter::class)->sync(new Collection([t5Make(1, ['price' => 25, 'score' => 2.5, 'tags' => [7]])]), [1 => ['price', 'score', 'tags']]);

    expect($this->queries)->toBe(['select', 'update'])
        ->and(t5Row(1))->toMatchArray(['price' => 25, 'tags' => '7', 'title' => 'First title', 'emb' => [11.0, 0.5, 1.0]])
        ->and((float) t5Row(1)['score'])->toBe(2.5)
        ->and(VectorDoc::$embedCalls)->toBe(0);
});

it('partially replaces text outside the sources without running the closure', function () {
    t5Seed($this, t5Make(1));

    app(DocumentWriter::class)->sync(new Collection([t5Make(1, ['body' => 'Second body'])]), [1 => ['body']]);

    expect($this->queries)->toBe(['select', 'replace set'])
        ->and(t5Row(1))->toMatchArray(['body' => 'Second body', 'title' => 'First title', 'price' => 10, 'emb' => [11.0, 0.5, 1.0]])
        ->and(VectorDoc::$embedCalls)->toBe(0);
});

it('partially replaces a stored-only text field, which UPDATE would reject', function () {
    t5Seed($this, t5Make(1));

    app(DocumentWriter::class)->sync(new Collection([t5Make(1, ['note' => 'Second note', 'price' => 30])]), [1 => ['note', 'price']]);

    expect($this->queries)->toBe(['select', 'replace set'])
        ->and(t5Row(1))->toMatchArray(['note' => 'Second note', 'price' => 30, 'body' => 'First body', 'emb' => [11.0, 0.5, 1.0]])
        ->and(VectorDoc::$embedCalls)->toBe(0);
});

it('runs the closure once and changes the vector when a source changed', function () {
    t5Seed($this, t5Make(1));

    app(DocumentWriter::class)->sync(new Collection([t5Make(1, ['title' => 'New'])]), [1 => ['title']]);

    expect($this->queries)->toBe(['select', 'replace set'])
        ->and(t5Row(1))->toMatchArray(['title' => 'New', 'body' => 'First body', 'emb' => [3.0, 0.5, 1.0]])
        ->and(VectorDoc::$embedCalls)->toBe(1);
});

it('sends a full REPLACE with the stored vector when partial REPLACE is off', function () {
    config()->set('manticore-sync.partial_replace', false);
    t5Seed($this, t5Make(1));

    app(DocumentWriter::class)->sync(new Collection([t5Make(1, ['body' => 'Second body'])]), [1 => ['body']]);

    expect($this->queries)->toBe(['select', 'replace values'])
        ->and(t5Row(1))->toMatchArray(['body' => 'Second body', 'note' => 'First note', 'price' => 10, 'tags' => '3,4', 'emb' => [11.0, 0.5, 1.0]])
        ->and(VectorDoc::$embedCalls)->toBe(0);
});

it('writes a whole document for a missing id even with a change list', function () {
    app(DocumentWriter::class)->sync(new Collection([t5Make(5, ['body' => 'Only body'])]), [5 => ['body']]);

    expect($this->queries)->toBe(['select', 'replace values'])
        ->and(t5Row(5))->toMatchArray(['title' => 'First title', 'body' => 'Only body', 'price' => 10, 'emb' => [11.0, 0.5, 1.0]]);
});

it('finds every existing document of a batch larger than the default limit of 20', function () {
    app(DocumentWriter::class)->sync(new Collection(array_map(fn ($id) => t5Make($id), range(1, 25))));
    $this->queries = [];

    app(DocumentWriter::class)->sync(
        new Collection(array_map(fn ($id) => t5Make($id, ['price' => 99]), range(1, 25))),
        array_fill_keys(range(1, 25), ['price'])
    );

    expect(array_count_values($this->queries))->toBe(['select' => 1, 'update' => 25])
        ->and(DB::connection('manticore')->table('t5_docs')->where('price', 99)->count())->toBe(25);
});

it('removes documents', function () {
    app(DocumentWriter::class)->sync(new Collection([t5Make(1), t5Make(2), t5Make(3)]));

    app(DocumentWriter::class)->remove('t5_docs', [1, 3]);

    expect(t5Row(1))->toBeNull()
        ->and(t5Row(3))->toBeNull()
        ->and(t5Row(2))->not->toBeNull();
});

it('syncs a document of a UUID index, resending the vector instead of a partial REPLACE', function () {
    DB::connection('manticore')->statement('DROP TABLE t5_docs');
    DB::connection('manticore')->statement(
        "CREATE TABLE t5_docs (id uuid, title text, body text, note text stored, price int, score float, tags multi, meta json, emb float_vector knn_type='hnsw' hnsw_similarity='l2' knn_dims='3')"
    );
    $uuid = '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d';
    $make = fn (array $attributes = []) => new UuidVectorDoc(['id' => strtoupper($uuid)] + t5Make(1, $attributes)->getAttributes());
    $row = function () use ($uuid) {
        $row = (array) DB::connection('manticore')->table('t5_docs')->where('id', $uuid)->first();

        return $row === [] ? null : ['emb' => (new VectorCast)->get(null, 'emb', $row['emb'], [])] + $row;
    };

    t5Seed($this, $make());

    app(DocumentWriter::class)->sync(new Collection([$make(['price' => 25])]), [$uuid => ['price']]);
    expect($this->queries)->toBe(['select', 'update'])
        ->and($row())->toMatchArray(['id' => $uuid, 'price' => 25, 'title' => 'First title', 'emb' => [11.0, 0.5, 1.0]]);

    $this->queries = [];
    app(DocumentWriter::class)->sync(new Collection([$make(['price' => 25, 'body' => 'Second body'])]), [$uuid => ['body']]);
    expect($this->queries)->toBe(['select', 'replace values'])
        ->and($row())->toMatchArray(['body' => 'Second body', 'note' => 'First note', 'price' => 25, 'emb' => [11.0, 0.5, 1.0]])
        ->and(VectorDoc::$embedCalls)->toBe(0);

    app(DocumentWriter::class)->remove('t5_docs', [$uuid]);
    expect($row())->toBeNull();
});
