<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Activity Log Storage
    |--------------------------------------------------------------------------
    |
    | The database connection the activity_logs table lives on. Defaults to
    | the dedicated "logs" SQLite connection so audit rows never touch the
    | main hospital database.
    |
    */

    'connection' => env('ACTIVITY_LOG_DB_CONNECTION', 'logs'),

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    |
    | Entries are written by a queued job. Null uses the default queue.
    |
    */

    'queue' => env('ACTIVITY_LOG_QUEUE'),

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    |
    | Entries older than this many days are removed by the scheduled
    | model:prune run.
    |
    */

    'retention_days' => (int) env('ACTIVITY_LOG_RETENTION_DAYS', 180),

];
