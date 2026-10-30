<?php

use ManticoreSync\Index\IndexSchema;

function t4Row(string $field, string $type, string $properties = ''): object
{
    return (object) ['Field' => $field, 'Type' => $type, 'Properties' => $properties];
}

function t4VectorSchema(): IndexSchema
{
    return new IndexSchema(
        [
            t4Row('id', 'bigint'),
            t4Row('title', 'text', 'indexed stored'),
            t4Row('body', 'text', 'indexed stored'),
            t4Row('tag', 'text', 'indexed stored'),
            t4Row('price', 'uint'),
            t4Row('emb', 'float_vector', 'knn'),
        ],
        "CREATE TABLE t (\nid bigint,\ntitle text,\nbody text,\ntag text,\nprice integer,\nemb float_vector knn_type='hnsw' hnsw_similarity='L2' model_name='sentence-transformers/all-MiniLM-L6-v2' from='title,body' api_timeout='10'\n)"
    );
}

function t4ColumnarSchema(): IndexSchema
{
    return new IndexSchema(
        [
            t4Row('id', 'bigint'),
            t4Row('title', 'text', 'indexed stored'),
            t4Row('price', 'uint', 'columnar'),
            t4Row('n', 'uint'),
        ],
        "CREATE TABLE col (\nid bigint,\ntitle text,\nprice integer engine='columnar',\nn integer\n)"
    );
}

function t4NotStoredSchema(): IndexSchema
{
    return new IndexSchema(
        [
            t4Row('id', 'bigint'),
            t4Row('title', 'text', 'indexed'),
            t4Row('tag', 'text', 'indexed stored'),
            t4Row('price', 'uint'),
        ],
        "CREATE TABLE ns (\nid bigint,\ntitle text indexed,\ntag text,\nprice integer\n)"
    );
}

it('lists fields without the id', function () {
    expect(t4VectorSchema()->fields())->toBe(['title', 'body', 'tag', 'price', 'emb'])
        ->and(t4VectorSchema()->hasField('title'))->toBeTrue()
        ->and(t4VectorSchema()->hasField('nope'))->toBeFalse();
});

it('classifies full-text and stored fields', function () {
    $s = t4VectorSchema();

    expect($s->isFullText('title'))->toBeTrue()
        ->and($s->isStored('title'))->toBeTrue()
        ->and($s->isFullText('tag'))->toBeTrue()
        ->and($s->isStored('tag'))->toBeTrue()
        ->and($s->isFullText('price'))->toBeFalse()
        ->and($s->isStored('price'))->toBeFalse()
        ->and($s->allFullTextStored())->toBeTrue();
});

it('detects non-stored full-text fields', function () {
    $s = t4NotStoredSchema();

    expect($s->isFullText('title'))->toBeTrue()
        ->and($s->isStored('title'))->toBeFalse()
        ->and($s->allFullTextStored())->toBeFalse();
});

it('classifies columnar attributes from Properties or engine', function () {
    $s = t4ColumnarSchema();

    expect($s->isColumnar('price'))->toBeTrue()
        ->and($s->isColumnar('n'))->toBeFalse()
        ->and($s->isRowWiseAttribute('price'))->toBeFalse()
        ->and($s->isRowWiseAttribute('n'))->toBeTrue();

    $fromCreateOnly = new IndexSchema(
        [t4Row('id', 'bigint'), t4Row('price', 'uint')],
        "CREATE TABLE x (\nid bigint,\nprice integer engine='columnar'\n)"
    );

    expect($fromCreateOnly->isColumnar('price'))->toBeTrue();
});

it('classifies row-wise attributes', function () {
    $s = t4VectorSchema();

    expect($s->isRowWiseAttribute('price'))->toBeTrue()
        ->and($s->isRowWiseAttribute('title'))->toBeFalse()
        ->and($s->isRowWiseAttribute('emb'))->toBeFalse()
        ->and($s->isRowWiseAttribute('missing'))->toBeFalse();
});

it('detects vectors and their auto-embedding sources', function () {
    $s = t4VectorSchema();

    expect($s->isVector('emb'))->toBeTrue()
        ->and($s->isVector('title'))->toBeFalse()
        ->and($s->vectors())->toBe(['emb'])
        ->and($s->autoEmbeddingSources('emb'))->toBe(['title', 'body'])
        ->and($s->autoEmbeddingSources('title'))->toBeNull();
});

it('trims spaces inside the from list', function () {
    $s = new IndexSchema(
        [t4Row('id', 'bigint'), t4Row('title', 'text', 'indexed stored'), t4Row('body', 'text', 'indexed stored'), t4Row('emb', 'float_vector', 'knn')],
        "CREATE TABLE t (\nid bigint,\ntitle text,\nbody text,\nemb float_vector knn_type='hnsw' hnsw_similarity='L2' model_name='m/x' from='title, body ' api_timeout='10'\n)"
    );

    expect($s->autoEmbeddingSources('emb'))->toBe(['title', 'body']);
});

it('returns null sources for app-generated vectors and handles tables without vectors', function () {
    $app = new IndexSchema(
        [t4Row('id', 'bigint'), t4Row('emb', 'float_vector', 'knn')],
        "CREATE TABLE t (\nid bigint,\nemb float_vector knn_type='hnsw' hnsw_similarity='l2' knn_dims='3'\n)"
    );

    expect($app->isVector('emb'))->toBeTrue()
        ->and($app->autoEmbeddingSources('emb'))->toBeNull()
        ->and(t4ColumnarSchema()->vectors())->toBe([]);
});

it('accepts array rows too', function () {
    $s = new IndexSchema(
        [['Field' => 'id', 'Type' => 'bigint', 'Properties' => ''], ['Field' => 'title', 'Type' => 'text', 'Properties' => 'indexed stored']],
        "CREATE TABLE t (\nid bigint,\ntitle text\n)"
    );

    expect($s->fields())->toBe(['title'])->and($s->isStored('title'))->toBeTrue();
});

it('classifies a string attribute as row-wise', function () {
    $s = new IndexSchema(
        [t4Row('id', 'bigint'), t4Row('code', 'string')],
        "CREATE TABLE t (\nid bigint,\ncode string\n)"
    );

    expect($s->isFullText('code'))->toBeFalse()->and($s->isRowWiseAttribute('code'))->toBeTrue();
});

it('parses uppercase options and ignores trailing table options', function () {
    $s = new IndexSchema(
        [t4Row('id', 'bigint'), t4Row('title', 'text', 'indexed stored'), t4Row('price', 'uint'), t4Row('emb', 'float_vector', 'knn')],
        "CREATE TABLE t (\nid bigint,\ntitle text,\nprice integer ENGINE='columnar',\nemb float_vector KNN_TYPE='hnsw' MODEL_NAME='m/x' FROM='title'\n) min_infix_len='2'"
    );

    expect($s->autoEmbeddingSources('emb'))->toBe(['title'])
        ->and($s->isColumnar('price'))->toBeTrue()
        ->and($s->fields())->toBe(['title', 'price', 'emb']);
});

it('does not mistake a longer option name for model_name or from', function () {
    $s = new IndexSchema(
        [t4Row('id', 'bigint'), t4Row('emb', 'float_vector', 'knn')],
        "CREATE TABLE t (\nid bigint,\nemb float_vector xmodel_name='a' xfrom='title'\n)"
    );

    expect($s->autoEmbeddingSources('emb'))->toBeNull();
});

it('reports the DESC type of a field', function () {
    $schema = t4VectorSchema();

    expect($schema->type('title'))->toBe('text')
        ->and($schema->type('price'))->toBe('uint')
        ->and($schema->type('emb'))->toBe('float_vector')
        ->and($schema->type('missing'))->toBeNull();
});

it('never treats a stored-only text column as a row-wise attribute', function () {
    $schema = new IndexSchema(
        [
            t4Row('id', 'bigint'),
            t4Row('title', 'text', 'indexed stored'),
            t4Row('note', 'text', 'stored'),
            t4Row('price', 'uint'),
        ],
        "CREATE TABLE t5_probe (\nid bigint,\ntitle text,\nnote text stored,\nprice integer\n)"
    );

    expect($schema->isRowWiseAttribute('note'))->toBeFalse()
        ->and($schema->isFullText('note'))->toBeFalse()
        ->and($schema->isStored('note'))->toBeTrue()
        ->and($schema->isText('note'))->toBeTrue()
        ->and($schema->isText('title'))->toBeTrue()
        ->and($schema->isText('price'))->toBeFalse()
        ->and($schema->allFullTextStored())->toBeTrue()
        ->and($schema->isRowWiseAttribute('price'))->toBeTrue();
});
