<?php

return [
    'default' => 'array',
    'prefix' => env('CACHE_PREFIX', 'showcase_cache_failover:'),
    'stores' => [
        'array' => ['driver' => 'array'],
        'redis' => [
            'driver' => 'redis',
            'connection' => 'cache',
        ],
        'database' => [
            'driver' => 'database',
            'table' => 'cache',
        ],
    ],
];
