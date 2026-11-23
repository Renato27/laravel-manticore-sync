<?php

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Collection;
use ManticoreSync\Contracts\DocumentWriter;
use ManticoreSync\Index\IndexInspector;
use ManticoreSync\Index\IndexSchema;
use ManticoreSync\Writer\ManticoreDocumentWriter;
use ManticoreSync\Writer\ValueNormalizer;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Tests\Fixtures\RecordingManticoreConnection;
use Tests\Fixtures\UuidVectorDoc;
use Tests\Fixtures\VectorDoc;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    VectorDoc::$embedCalls = 0;
    VectorDoc::$vectorSources = ['emb' => ['title']];
    config()->set('manticore-sync.partial_replace', 'auto');
    config()->set('manticore-sync.reuse_vectors', true);

    $this->connection = new RecordingManticoreConnection;
    $this->buddy = true;
    $this->logger = new NullLogger;
    $this->schema = t5Schema();
});

/**
 * The t5_docs index: stored text, row-wise attributes, a columnar attribute and an app vector.
 */
function t5Schema(string $emb = "emb float_vector knn_type='hnsw' hnsw_similarity='L2' knn_dims='3'", string $bodyProperties = 'indexed stored', bool $note = false): IndexSchema
{
    $desc = [
        (object) ['Field' => 'id', 'Type' => 'bigint', 'Properties' => ''],
        (object) ['Field' => 'title', 'Type' => 'text', 'Properties' => 'indexed stored'],
        (object) ['Field' => 'body', 'Type' => 'text', 'Properties' => $bodyProperties],
        (object) ['Field' => 'price', 'Type' => 'uint', 'Properties' => ''],
        (object) ['Field' => 'updated_at', 'Type' => 'timestamp', 'Properties' => ''],
        (object) ['Field' => 'tags', 'Type' => 'mva', 'Properties' => ''],
        (object) ['Field' => 'score', 'Type' => 'float', 'Properties' => 'columnar'],
        (object) ['Field' => 'emb', 'Type' => 'float_vector', 'Properties' => 'knn'],
    ];

    if ($note) {
        $desc[] = (object) ['Field' => 'note', 'Type' => 'text', 'Properties' => 'stored'];
        $emb .= ",\nnote text stored";
    }

    $create = "CREATE TABLE t5_docs (\nid bigint,\ntitle text,\nbody text,\nprice integer,\nupdated_at timestamp,\ntags multi,\nscore float engine='columnar',\n{$emb}\n)";

    return new IndexSchema($desc, $create);
}

function t5AutoEmbedding(string $from = 'title'): string
{
    return "emb float_vector knn_type='hnsw' hnsw_similarity='L2' model_name='sentence-transformers/all-MiniLM-L6-v2' from='{$from}' api_timeout='10'";
}

function t5Writer(object $test): ManticoreDocumentWriter
{
    $inspector = Mockery::mock(IndexInspector::class);
    $inspector->shouldReceive('schema')->with('t5_docs')->andReturnUsing(fn () => $test->schema);
    $inspector->shouldReceive('buddyAvailable')->andReturnUsing(fn () => $test->buddy);
    $inspector->shouldReceive('markBuddyUnavailable')->andReturnUsing(function () use ($test) {
        $test->buddy = false;
    });

    $resolver = Mockery::mock(ConnectionResolverInterface::class);
    $resolver->shouldReceive('connection')->with('manticore')->andReturn($test->connection);

    return new ManticoreDocumentWriter($inspector, $resolver, app('config'), new ValueNormalizer, $test->logger);
}

function t5Doc(int $id, array $attributes = []): VectorDoc
{
    return new VectorDoc(['id' => $id] + $attributes + [
        'title'      => 'Title ' . $id,
        'body'       => 'Body ' . $id,
        'price'      => 10,
        'updated_at' => 1793361600,
        'tags'       => [1, 2],
        'score'      => 0.5,
    ]);
}

function t5Stored(object $test, int ...$ids): void
{
    foreach ($ids as $id) {
        $test->connection->documents[$id] = ['emb' => '0.100000,0.200000,0.300000'];
    }
}

it('is bound to the DocumentWriter contract', function () {
    expect(app(DocumentWriter::class))->toBeInstanceOf(ManticoreDocumentWriter::class);
});

it('writes a full document with the app vector, without an existence check, when there is no change list', function () {
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1)]));

    $replaces = $this->connection->statementsStartingWith('replace');

    expect($this->connection->statementsStartingWith('select'))->toBe([])
        ->and($replaces)->toHaveCount(1)
        ->and($replaces[0]['sql'])->toBe('replace into `t5_docs` (`body`, `emb`, `id`, `price`, `score`, `tags`, `title`, `updated_at`) values (?, (7.0, 0.5, 1.0), ?, ?, 0.5, (1, 2), ?, ?)')
        ->and($replaces[0]['bindings'])->toBe(['Body 1', 1, 10, 'Title 1', 1793361600])
        ->and(VectorDoc::$embedCalls)->toBe(1);
});

it('checks existence with an explicit limit, so more than 20 ids are all found', function () {
    $ids = range(1, 25);
    t5Stored($this, ...$ids);

    t5Writer($this)->sync(
        new Collection(array_map(fn ($id) => t5Doc($id), $ids)),
        array_fill_keys($ids, ['price'])
    );

    $select = $this->connection->statementsStartingWith('select');

    expect($select)->toHaveCount(1)
        ->and($select[0]['sql'])->toBe('select `id` from `t5_docs` where `id` in (' . implode(', ', array_fill(0, 25, '?')) . ') limit 25')
        ->and($this->connection->statementsStartingWith('update'))->toHaveCount(25)
        ->and($this->connection->statementsStartingWith('replace'))->toBe([]);
});

it('updates in place when only row-wise attributes changed', function () {
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['price' => 20])]), [1 => ['price', 'updated_at', 'tags']]);

    expect($this->connection->statementsStartingWith('replace'))->toBe([])
        ->and($this->connection->statementsStartingWith('update'))->toBe([[
            'sql'      => 'update `t5_docs` set `price` = ?, `updated_at` = ?, `tags` = (1, 2) where `id` = ?',
            'bindings' => [20, 1793361600, 1],
        ]])
        ->and(VectorDoc::$embedCalls)->toBe(0);
});

it('partially replaces a full-text field outside the vector sources without embedding', function () {
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['body' => 'New body'])]), [1 => ['body', 'updated_at']]);

    expect($this->connection->statementsStartingWith('replace'))->toBe([[
        'sql'      => 'replace into `t5_docs` set `body` = ?, `updated_at` = ? where `id` = ?',
        'bindings' => ['New body', 1793361600, 1],
    ]])
        ->and($this->connection->statementsStartingWith('update'))->toBe([])
        ->and(VectorDoc::$embedCalls)->toBe(0);
});

it('partially replaces a stored-only text field, which UPDATE cannot change', function () {
    $this->schema = t5Schema(note: true);
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['note' => 'New note'])]), [1 => ['note', 'price']]);

    expect($this->connection->statementsStartingWith('update'))->toBe([])
        ->and($this->connection->statementsStartingWith('replace'))->toBe([[
            'sql'      => 'replace into `t5_docs` set `note` = ?, `price` = ? where `id` = ?',
            'bindings' => ['New note', 10, 1],
        ]]);
});

it('counts a stored-only text field as a source of an auto-embedding without FROM', function () {
    $this->schema = t5Schema(t5AutoEmbedding(''), note: true);
    VectorDoc::$vectorSources = [];
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['note' => 'New note'])]), [1 => ['note']]);

    expect($this->connection->statementsStartingWith('replace')[0]['sql'])->toStartWith('replace into `t5_docs` (`body`, `id`, `note`,');
});

it('partially replaces a columnar attribute', function () {
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['score' => 0.75])]), [1 => ['score']]);

    expect($this->connection->sql())->toContain('replace into `t5_docs` set `score` = 0.75 where `id` = ?');
});

it('recomputes the app vector once and sends it in the partial REPLACE when a source changed', function () {
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['title' => 'Renamed title'])]), [1 => ['title', 'price']]);

    expect($this->connection->statementsStartingWith('replace'))->toBe([[
        'sql'      => 'replace into `t5_docs` set `title` = ?, `price` = ?, `emb` = (13.0, 0.5, 1.0) where `id` = ?',
        'bindings' => ['Renamed title', 10, 1],
    ]])
        ->and(VectorDoc::$embedCalls)->toBe(1);
});

it('sends a full REPLACE with the new app vector when a source changed and partial REPLACE is off', function () {
    config()->set('manticore-sync.partial_replace', false);
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['title' => 'Renamed title'])]), [1 => ['title']]);

    $replaces = $this->connection->statementsStartingWith('replace');

    expect($replaces)->toHaveCount(1)
        ->and($replaces[0]['sql'])->toStartWith('replace into `t5_docs` (`body`, `emb`, `id`,')
        ->and($replaces[0]['sql'])->toContain('(13.0, 0.5, 1.0)')
        ->and(VectorDoc::$embedCalls)->toBe(1);
});

it('resends the stored vector in a full REPLACE when partial REPLACE is off and no source changed', function () {
    config()->set('manticore-sync.partial_replace', false);
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['body' => 'New body'])]), [1 => ['body']]);

    expect($this->connection->statementsStartingWith('select')[0]['sql'])->toStartWith('select `id`, `emb` from `t5_docs`')
        ->and($this->connection->statementsStartingWith('replace'))->toHaveCount(1)
        ->and($this->connection->statementsStartingWith('replace')[0]['sql'])->toContain('values (?, (0.1, 0.2, 0.3), ?,')
        ->and(VectorDoc::$embedCalls)->toBe(0);
});

it('recomputes the app vector in the fallback REPLACE when reuse_vectors is off', function () {
    config()->set('manticore-sync.partial_replace', false);
    config()->set('manticore-sync.reuse_vectors', false);
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['body' => 'New body'])]), [1 => ['body']]);

    expect($this->connection->statementsStartingWith('select')[0]['sql'])->toStartWith('select `id` from')
        ->and($this->connection->statementsStartingWith('replace')[0]['sql'])->toContain('(7.0, 0.5, 1.0)')
        ->and(VectorDoc::$embedCalls)->toBe(1);
});

it('uses the full REPLACE fallback when a full-text field is not stored', function () {
    $this->schema = t5Schema(bodyProperties: 'indexed');
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['body' => 'New body'])]), [1 => ['body']]);

    expect($this->connection->statementsStartingWith('replace'))->toHaveCount(1)
        ->and($this->connection->statementsStartingWith('replace')[0]['sql'])->toContain(') values (')
        ->and(VectorDoc::$embedCalls)->toBe(0);
});

it('asks the inspector for Buddy in auto mode and skips partial REPLACE without it', function () {
    $this->buddy = false;
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['body' => 'New body'])]), [1 => ['body']]);

    expect($this->connection->statementsStartingWith('replace')[0]['sql'])->toContain(') values (');
});

it('attempts partial REPLACE regardless of Buddy when forced on', function () {
    config()->set('manticore-sync.partial_replace', true);
    $this->buddy = false;
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['body' => 'New body'])]), [1 => ['body']]);

    expect($this->connection->sql())->toContain('replace into `t5_docs` set `body` = ? where `id` = ?');
});

it('falls back to a full REPLACE with the stored vector and remembers it when partial REPLACE fails', function () {
    t5Stored($this, 1, 2);
    $this->connection->failPattern = '/^replace into `t5_docs` set/';

    t5Writer($this)->sync(
        new Collection([t5Doc(1, ['body' => 'New body']), t5Doc(2, ['body' => 'Other body'])]),
        [1 => ['body'], 2 => ['body']]
    );

    $sql = $this->connection->sql();

    expect($this->buddy)->toBeFalse()
        ->and($this->connection->statementsStartingWith('replace into `t5_docs` set'))->toHaveCount(1)
        ->and($sql[count($sql) - 2])->toBe('select `id`, `emb` from `t5_docs` where `id` in (?, ?) limit 2')
        ->and(end($sql))->toContain('values (?, (0.1, 0.2, 0.3), ?, ?, 0.5, (1, 2), ?, ?), (?, (0.1, 0.2, 0.3),')
        ->and(VectorDoc::$embedCalls)->toBe(0);
});

it('does not compute the app vector twice when its partial REPLACE fails', function () {
    t5Stored($this, 1);
    $this->connection->failPattern = '/^replace into `t5_docs` set/';

    t5Writer($this)->sync(new Collection([t5Doc(1, ['title' => 'Renamed title'])]), [1 => ['title']]);

    expect(end($this->connection->statements)['sql'])->toContain('(13.0, 0.5, 1.0)')
        ->and(VectorDoc::$embedCalls)->toBe(1);
});

it('regenerates an auto-embedding vector by a full REPLACE without its column when a source changed', function () {
    $this->schema = t5Schema(t5AutoEmbedding('title'));
    VectorDoc::$vectorSources = [];
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['title' => 'Renamed title'])]), [1 => ['title']]);

    $replaces = $this->connection->statementsStartingWith('replace');

    expect($replaces)->toHaveCount(1)
        ->and($replaces[0]['sql'])->toBe('replace into `t5_docs` (`body`, `id`, `price`, `score`, `tags`, `title`, `updated_at`) values (?, ?, ?, 0.5, (1, 2), ?, ?)');
});

it('partially replaces outside the auto-embedding sources and keeps the vector', function () {
    $this->schema = t5Schema(t5AutoEmbedding('title'));
    VectorDoc::$vectorSources = [];
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['body' => 'New body'])]), [1 => ['body']]);

    expect($this->connection->statementsStartingWith('replace')[0]['sql'])->toBe('replace into `t5_docs` set `body` = ? where `id` = ?');
});

it('resends the stored auto-embedding vector in the fallback REPLACE', function () {
    config()->set('manticore-sync.partial_replace', false);
    $this->schema = t5Schema(t5AutoEmbedding('title'));
    VectorDoc::$vectorSources = [];
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['body' => 'New body'])]), [1 => ['body']]);

    expect($this->connection->statementsStartingWith('replace')[0]['sql'])->toContain('(0.1, 0.2, 0.3)');
});

it('treats every full-text field as a source when the auto-embedding FROM is empty', function () {
    $this->schema = t5Schema(t5AutoEmbedding(''));
    VectorDoc::$vectorSources = [];
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['body' => 'New body'])]), [1 => ['body']]);

    expect($this->connection->statementsStartingWith('replace')[0]['sql'])->toBe('replace into `t5_docs` (`body`, `id`, `price`, `score`, `tags`, `title`, `updated_at`) values (?, ?, ?, 0.5, (1, 2), ?, ?)');
});

it('writes a changed UUID document with a full REPLACE resending its vector, as partial REPLACE takes numeric ids only', function () {
    $uuid = '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6d';
    $this->connection->documents[$uuid] = ['emb' => '0.100000,0.200000,0.300000'];
    $doc = new UuidVectorDoc(['id' => $uuid] + t5Doc(1, ['body' => 'New body'])->getAttributes());

    t5Writer($this)->sync(new Collection([$doc]), [$uuid => ['body']]);

    $replaces = $this->connection->statementsStartingWith('replace');

    expect($this->connection->statementsStartingWith('select')[0]['bindings'])->toBe([$uuid])
        ->and($replaces)->toHaveCount(1)
        ->and($replaces[0]['sql'])->toContain('values (?, (0.1, 0.2, 0.3), ?,')
        ->and($replaces[0]['bindings'])->toBe(['New body', $uuid, 10, 'Title 1', 1793361600])
        ->and(VectorDoc::$embedCalls)->toBe(0);
});

it('writes a full document for a missing id even with a change list', function () {
    t5Writer($this)->sync(new Collection([t5Doc(1, ['body' => 'New body'])]), [1 => ['body']]);

    expect($this->connection->statementsStartingWith('update'))->toBe([])
        ->and($this->connection->statementsStartingWith('replace into `t5_docs` set'))->toBe([])
        ->and($this->connection->statementsStartingWith('replace')[0]['sql'])->toContain('(`body`, `emb`, `id`, `price`, `score`, `tags`, `title`, `updated_at`)')
        ->and(VectorDoc::$embedCalls)->toBe(1);
});

it('lets each model of a batch take its own step', function () {
    t5Stored($this, 1, 2);

    t5Writer($this)->sync(
        new Collection([t5Doc(1, ['price' => 30]), t5Doc(2, ['body' => 'New body']), t5Doc(3), t5Doc(4)]),
        [1 => ['price'], 2 => ['body'], 3 => ['body']]
    );

    expect($this->connection->sql())->toBe([
        'select `id` from `t5_docs` where `id` in (?, ?, ?) limit 3',
        'update `t5_docs` set `price` = ? where `id` = ?',
        'replace into `t5_docs` set `body` = ? where `id` = ?',
        'replace into `t5_docs` (`body`, `emb`, `id`, `price`, `score`, `tags`, `title`, `updated_at`) values (?, (7.0, 0.5, 1.0), ?, ?, 0.5, (1, 2), ?, ?), (?, (7.0, 0.5, 2.0), ?, ?, 0.5, (1, 2), ?, ?)',
    ])->and(VectorDoc::$embedCalls)->toBe(2);
});

it('groups indexes separately', function () {
    $other = new class (['id' => 9, 'title' => 'x']) extends VectorDoc {
        public function searchableAs(): string
        {
            return 't5_other';
        }
    };

    $inspector = Mockery::mock(IndexInspector::class);
    $inspector->shouldReceive('schema')->with('t5_docs')->andReturn($this->schema);
    $inspector->shouldReceive('schema')->with('t5_other')->andReturn(new IndexSchema(
        [(object) ['Field' => 'title', 'Type' => 'text', 'Properties' => 'indexed stored']],
        "CREATE TABLE t5_other (\nid bigint,\ntitle text\n)"
    ));
    $resolver = Mockery::mock(ConnectionResolverInterface::class);
    $resolver->shouldReceive('connection')->andReturn($this->connection);

    (new ManticoreDocumentWriter($inspector, $resolver, app('config'), new ValueNormalizer, new NullLogger))
        ->sync(new Collection([t5Doc(1), $other]));

    expect($this->connection->statementsStartingWith('replace'))->toHaveCount(2)
        ->and($this->connection->sql())->toContain('replace into `t5_other` (`id`, `title`) values (?, ?)');
});

it('ignores changed fields the index lacks and logs them', function () {
    $this->logger = Mockery::spy(LoggerInterface::class);
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['price' => 20, 'internal' => 'x'])]), [1 => ['price', 'internal']]);

    expect($this->connection->statementsStartingWith('update')[0]['sql'])->toBe('update `t5_docs` set `price` = ? where `id` = ?');
    $this->logger->shouldHaveReceived('debug')->withArgs(fn ($message, $context) => str_contains($message, 'internal') || in_array('internal', $context['fields'] ?? [], true));
});

it('writes nothing when only fields the index lacks changed', function () {
    t5Stored($this, 1);

    t5Writer($this)->sync(new Collection([t5Doc(1, ['internal' => 'x'])]), [1 => ['internal']]);

    expect($this->connection->statementsStartingWith('update'))->toBe([])
        ->and($this->connection->statementsStartingWith('replace'))->toBe([]);
});

it('never computes or sends an app vector the index does not have', function () {
    VectorDoc::$vectorSources = ['emb' => ['title'], 'missing_vec' => ['title']];

    t5Writer($this)->sync(new Collection([t5Doc(1)]));

    expect($this->connection->statementsStartingWith('replace')[0]['sql'])->not->toContain('missing_vec')
        ->and(VectorDoc::$embedCalls)->toBe(1);
});

it('fills absent and null fields with empty values so batched rows share their columns', function () {
    $sparse = new VectorDoc(['id' => 2, 'title' => null]);

    t5Writer($this)->sync(new Collection([t5Doc(1), $sparse]));

    $replace = $this->connection->statementsStartingWith('replace')[0];

    expect($replace['sql'])->toEndWith('(?, (7.0, 0.5, 1.0), ?, ?, 0.5, (1, 2), ?, ?), (?, (0.0, 0.5, 2.0), ?, ?, 0.0, (), ?, ?)')
        ->and($replace['bindings'])->toBe(['Body 1', 1, 10, 'Title 1', 1793361600, '', 2, 0, '', 0]);
});

it('removes documents by id', function () {
    t5Writer($this)->remove('t5_docs', [3, 4]);

    expect($this->connection->statements)->toBe([[
        'sql'      => 'delete from `t5_docs` where `id` in (?, ?)',
        'bindings' => [3, 4],
    ]]);
});

it('removes nothing without ids', function () {
    t5Writer($this)->remove('t5_docs', []);

    expect($this->connection->statements)->toBe([]);
});
