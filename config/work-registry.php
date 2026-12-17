<?php

declare(strict_types=1);

return [

    /*
     | Redis connection (config/database.php) holding the registry. Use one without
     | a serializer or compression option: values are written by Lua scripts.
     */
    'connection' => env('WORK_REGISTRY_REDIS_CONNECTION', 'default'),

    /*
     | Prefix of every key. Keys look like `work-registry:{<runId>}:run`; the
     | `{runId}` hash tag keeps all keys of a run in one Redis Cluster slot.
     */
    'prefix' => env('WORK_REGISTRY_PREFIX', 'work-registry:'),

    /*
     | Seconds a run's keys live without activity. Every write refreshes it, so a
     | run whose last worker died disappears instead of leaking keys forever.
     */
    'ttl' => (int) env('WORK_REGISTRY_TTL', 60 * 60 * 24),

    /*
     | Seconds a finished run stays readable (progress, inspect) before it expires.
     */
    'retain_finished_for' => (int) env('WORK_REGISTRY_RETAIN', 60 * 60),

];
