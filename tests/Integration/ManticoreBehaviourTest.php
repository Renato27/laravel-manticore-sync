<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use ManticoreEloquent\Eloquent\Casts\VectorCast;

/*
| These tests pin down the Manticore behaviour the write strategy relies on. They talk to
| Manticore directly, so a server upgrade that changes any of it fails here first.
*/

beforeEach(function () {
    $this->app['config']->set('manticore-eloquent.host', getenv('MANTICORE_HOST') ?: '127.0.0.1');
    $this->app['config']->set('manticore-eloquent.port', getenv('MANTICORE_PORT') ?: 9306);

    try {
        DB::connection('manticore')->getPdo();
    } catch (\Throwable $e) {
        $this->markTestSkipped('Manticore not reachable: ' . $e->getMessage());
    }

    $components = array_column(DB::connection('manticore')->select('SHOW VERSION'), 'Component');

    if (! in_array('Embeddings', $components, true)) {
        $this->markTestSkipped('This Manticore has no auto-embeddings.');
    }

    foreach (['t7_auto', 't7_col', 't7_ns'] as $table) {
        DB::connection('manticore')->statement("DROP TABLE IF EXISTS {$table}");
    }

    DB::connection('manticore')->statement(
        "CREATE TABLE t7_auto (title text, body text, tag text, price int, emb float_vector knn_type='hnsw' hnsw_similarity='L2' model_name='sentence-transformers/all-MiniLM-L6-v2' from='title,body')"
    );
    DB::connection('manticore')->statement("CREATE TABLE t7_col (title text, price int engine='columnar', n int)");
    DB::connection('manticore')->statement('CREATE TABLE t7_ns (title text indexed, tag text, price int)');
});

afterEach(function () {
    try {
        foreach (['t7_auto', 't7_col', 't7_ns'] as $table) {
            DB::connection('manticore')->statement("DROP TABLE IF EXISTS {$table}");
        }
    } catch (\Throwable) {
    }
});

/**
 * @return string  the literal of a 384-dimension vector of 0.5
 */
function t7Vector(): string
{
    return '(' . implode(',', array_fill(0, 384, '0.5')) . ')';
}

function t7Sql(string $sql): void
{
    DB::connection('manticore')->statement($sql);
}

function t7Insert(int $id = 1): void
{
    t7Sql("INSERT INTO t7_auto (id, title, body, tag, price, emb) VALUES ({$id}, 'red apple', 'fruit', 'a', 10, " . t7Vector() . ')');
}

/**
 * True when the stored vector is still the explicit 0.5 one, false when Manticore generated it.
 */
function t7VectorKept(int $id = 1): bool
{
    $row = (array) DB::connection('manticore')->table('t7_auto')->where('id', $id)->first();
    $vector = (new VectorCast)->get(null, 'emb', $row['emb'], []);

    return count($vector) === 384 && array_sum(array_map(fn ($x) => abs($x - 0.5) < 1e-6 ? 0 : 1, $vector)) === 0;
}

/**
 * @return array<string, mixed>|null
 */
function t7Row(string $table, int $id): ?array
{
    $row = DB::connection('manticore')->table($table)->where('id', $id)->first();

    return $row === null ? null : (array) $row;
}

it('keeps the vector on an UPDATE of an attribute', function () {
    t7Insert();

    t7Sql('UPDATE t7_auto SET price = 20 WHERE id = 1');

    expect(t7Row('t7_auto', 1)['price'])->toBe(20)
        ->and(t7VectorKept())->toBeTrue();
});

it('keeps the vector on a partial REPLACE of a full-text field outside FROM', function () {
    t7Insert();

    t7Sql("REPLACE INTO t7_auto SET tag = 'b' WHERE id = 1");

    expect(t7Row('t7_auto', 1)['tag'])->toBe('b')
        ->and(t7Row('t7_auto', 1)['title'])->toBe('red apple')
        ->and(t7VectorKept())->toBeTrue();
});

it('keeps the vector on a partial REPLACE of an attribute', function () {
    t7Insert();

    t7Sql('REPLACE INTO t7_auto SET price = 25 WHERE id = 1');

    expect(t7Row('t7_auto', 1)['price'])->toBe(25)
        ->and(t7VectorKept())->toBeTrue();
});

it('keeps a stale vector on a partial REPLACE of a field in FROM', function () {
    t7Insert();

    t7Sql("REPLACE INTO t7_auto SET title = 'green car' WHERE id = 1");

    expect(t7Row('t7_auto', 1)['title'])->toBe('green car')
        ->and(t7VectorKept())->toBeTrue();
});

it('keeps an explicit vector on a full REPLACE', function () {
    t7Insert();

    t7Sql("REPLACE INTO t7_auto (id, title, body, tag, price, emb) VALUES (1, 'blue sky', 'x', 'c', 30, " . t7Vector() . ')');

    expect(t7Row('t7_auto', 1)['title'])->toBe('blue sky')
        ->and(t7VectorKept())->toBeTrue();
});

it('regenerates the vector on a full REPLACE without the vector column', function () {
    t7Insert();

    t7Sql("REPLACE INTO t7_auto (id, title, body, tag, price) VALUES (1, 'blue sky', 'x', 'd', 40)");

    expect(t7Row('t7_auto', 1)['title'])->toBe('blue sky')
        ->and(t7VectorKept())->toBeFalse();
});

it('keeps a generated vector on a partial REPLACE outside FROM', function () {
    t7Insert();
    t7Sql("REPLACE INTO t7_auto (id, title, body, tag, price) VALUES (1, 'blue sky', 'x', 'd', 40)");
    $generated = (new VectorCast)->get(null, 'emb', t7Row('t7_auto', 1)['emb'], []);

    t7Sql("REPLACE INTO t7_auto SET tag = 'e' WHERE id = 1");

    $after = (new VectorCast)->get(null, 'emb', t7Row('t7_auto', 1)['emb'], []);

    expect($after)->toHaveCount(384)
        ->and(array_map(fn ($a, $b) => abs($a - $b) < 1e-5, $generated, $after))->each->toBeTrue();
});

it('writes the vector a partial REPLACE passes explicitly', function () {
    t7Insert();
    t7Sql("REPLACE INTO t7_auto (id, title, body, tag, price) VALUES (1, 'blue sky', 'x', 'd', 40)");

    t7Sql("REPLACE INTO t7_auto SET title = 'new', emb = " . t7Vector() . ' WHERE id = 1');

    expect(t7Row('t7_auto', 1)['title'])->toBe('new')
        ->and(t7VectorKept())->toBeTrue();
});

it('generates a vector on INSERT without one', function () {
    t7Sql("INSERT INTO t7_auto (id, title, body, tag, price) VALUES (1, 'red apple', 'fruit', 'a', 10)");

    expect(t7VectorKept())->toBeFalse()
        ->and(count((new VectorCast)->get(null, 'emb', t7Row('t7_auto', 1)['emb'], [])))->toBe(384);
});

it('creates a half document on a partial REPLACE of a missing id', function () {
    t7Sql("REPLACE INTO t7_auto SET tag = 'only' WHERE id = 9");

    $row = t7Row('t7_auto', 9);

    expect($row)->not->toBeNull()
        ->and($row['tag'])->toBe('only')
        ->and($row['title'])->toBe('')
        ->and($row['price'])->toBe(0);
});

it('does nothing on an UPDATE of a missing id', function () {
    t7Sql('UPDATE t7_auto SET price = 5 WHERE id = 9');

    expect(t7Row('t7_auto', 9))->toBeNull();
});

it('rejects an UPDATE of a full-text field', function () {
    t7Insert();

    expect(fn () => t7Sql("UPDATE t7_auto SET tag = 'x' WHERE id = 1"))
        ->toThrow(QueryException::class, 'full-text field');
});

it('rejects an UPDATE of a columnar attribute and lets a partial REPLACE change it', function () {
    t7Sql("INSERT INTO t7_col (id, title, price, n) VALUES (1, 'a', 1, 1)");

    expect(fn () => t7Sql('UPDATE t7_col SET price = 2 WHERE id = 1'))
        ->toThrow(QueryException::class, 'columnar');

    t7Sql('REPLACE INTO t7_col SET price = 2 WHERE id = 1');

    expect(t7Row('t7_col', 1)['price'])->toBe(2);
});

it('rejects a partial REPLACE on a table with a non-stored field', function () {
    t7Sql("INSERT INTO t7_ns (id, title, tag, price) VALUES (1, 'a', 'b', 1)");

    expect(fn () => t7Sql("REPLACE INTO t7_ns SET tag = 'c' WHERE id = 1"))
        ->toThrow(QueryException::class, "doesn't have stored property");
});

it('lists Buddy in SHOW VERSION', function () {
    expect(array_column(DB::connection('manticore')->select('SHOW VERSION'), 'Component'))->toContain('Buddy');
});

it('shows MODEL_NAME and FROM in SHOW CREATE TABLE but not in DESC', function () {
    $create = (array) DB::connection('manticore')->selectOne('SHOW CREATE TABLE t7_auto');
    $desc = json_encode(DB::connection('manticore')->select('DESC t7_auto'));

    expect($create['Create Table'])->toContain("model_name='sentence-transformers/all-MiniLM-L6-v2'")->toContain("from='title,body'")
        ->and($desc)->not->toContain('model_name');
});
