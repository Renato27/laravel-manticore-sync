<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Enabled
    |--------------------------------------------------------------------------
    |
    | Master switch for the model observer. When false, saving, deleting or
    | restoring a model never touches Manticore. Explicit calls such as
    | syncToManticore() are not affected.
    |
    */

    'enabled' => env('MANTICORE_SYNC_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    |
    | false runs the sync synchronously inside the request. A string is the
    | name of the queue connection the sync jobs are dispatched to.
    |
    */

    'queue' => env('MANTICORE_SYNC_QUEUE', false),

    /*
    |--------------------------------------------------------------------------
    | Queue name
    |--------------------------------------------------------------------------
    |
    | Optional queue (on the connection above) that receives the sync jobs.
    | null uses the connection's default queue.
    |
    */

    'queue_name' => env('MANTICORE_SYNC_QUEUE_NAME', null),

    /*
    |--------------------------------------------------------------------------
    | Chunk size
    |--------------------------------------------------------------------------
    |
    | How many models are read and written per batch by bulk operations such as
    | syncAllToManticore().
    |
    */

    'chunk' => 500,

    /*
    |--------------------------------------------------------------------------
    | After commit
    |--------------------------------------------------------------------------
    |
    | Wait for the surrounding database transaction to commit before syncing, so
    | Manticore never receives data that is later rolled back.
    |
    */

    'after_commit' => true,

    /*
    |--------------------------------------------------------------------------
    | Partial REPLACE
    |--------------------------------------------------------------------------
    |
    | Changing a full-text or columnar field needs a REPLACE. A partial REPLACE
    | (REPLACE INTO t SET ... WHERE id = ?) rewrites only the changed fields and
    | keeps stored vectors, but requires Manticore Buddy and stored fields.
    |
    |   'auto'  detect Buddy through SHOW VERSION
    |   true    always attempt it
    |   false   never use it, always send a full REPLACE
    |
    */

    'partial_replace' => env('MANTICORE_SYNC_PARTIAL_REPLACE', 'auto'),

    /*
    |--------------------------------------------------------------------------
    | Reuse vectors
    |--------------------------------------------------------------------------
    |
    | When a full REPLACE is unavoidable and no embedding source changed, resend
    | the vector already stored in Manticore instead of letting it be regenerated
    | (which costs an embedding call).
    |
    */

    'reuse_vectors' => true,
];
