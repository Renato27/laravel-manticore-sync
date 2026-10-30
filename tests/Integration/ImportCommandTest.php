<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\ImportDoc;

beforeEach(function () {
    $this->app['config']->set('manticore-eloquent.host', getenv('MANTICORE_HOST') ?: '127.0.0.1');
    $this->app['config']->set('manticore-eloquent.port', getenv('MANTICORE_PORT') ?: 9306);

    try {
        DB::connection('manticore')->getPdo();
    } catch (\Throwable $e) {
        $this->markTestSkipped('Manticore not reachable: ' . $e->getMessage());
    }

    DB::connection('manticore')->statement('DROP TABLE IF EXISTS t6_docs');
    DB::connection('manticore')->statement('CREATE TABLE t6_docs (title text, price int)');

    Schema::create('t6_docs', function (Blueprint $table) {
        $table->increments('id');
        $table->string('title');
        $table->integer('price');
    });

    ImportDoc::withoutSyncingToManticore(function () {
        foreach (range(1, 25) as $i) {
            ImportDoc::create(['title' => "doc $i", 'price' => $i]);
        }
    });
});

afterEach(function () {
    try {
        DB::connection('manticore')->statement('DROP TABLE IF EXISTS t6_docs');
    } catch (\Throwable) {
    }
});

function t6Count(): int
{
    return (int) DB::connection('manticore')->selectOne('SELECT count(*) AS c FROM t6_docs')->c;
}

it('imports 25 rows in chunks of 10 into the real index', function () {
    $this->artisan('manticore:import', ['model' => ImportDoc::class, '--chunk' => 10])
        ->expectsOutputToContain('Imported 25 records')
        ->assertSuccessful();

    expect(t6Count())->toBe(25);
});

it('replaces the previous content with --fresh', function () {
    DB::connection('manticore')->statement("INSERT INTO t6_docs (id, title, price) VALUES (999, 'stale', 1)");

    $this->artisan('manticore:import', ['model' => ImportDoc::class, '--chunk' => 10, '--fresh' => true])->assertSuccessful();

    expect(t6Count())->toBe(25)
        ->and(DB::connection('manticore')->select('SELECT id FROM t6_docs WHERE id = 999'))->toBe([]);
});

it('syncs and removes a query through the builder macros', function () {
    ImportDoc::query()->where('price', '<=', 12)->syncToManticore(5);
    expect(t6Count())->toBe(12);

    ImportDoc::query()->where('price', '<=', 4)->removeFromManticore(3);
    expect(t6Count())->toBe(8);
});
