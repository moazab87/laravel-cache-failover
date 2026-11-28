<?php

return [
    'default' => env('DB_CONNECTION', 'sqlite'),

    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
        ],
    ],

    'migrations' => ['table' => 'migrations'],

    'redis' => [
        'client' => 'phpredis',
        'cache' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('REDIS_PORT', 6379),
            'database' => (int) env('REDIS_CACHE_DB', 0),
            'timeout' => max(0.001, (float) env('REDIS_CONNECT_TIMEOUT', 0.2)),
            'read_timeout' => max(0.001, (float) env('REDIS_READ_TIMEOUT', 0.2)),
            'max_retries' => 0,
            'command_retries' => 0,
            'persistent' => false,
        ],
    ],
];
