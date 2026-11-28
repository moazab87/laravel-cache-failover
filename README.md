# Laravel Cache Failover

A Laravel CLI demo that reads items through Redis and switches to a SQLite-backed cache when Redis is unavailable. It uses an item revision to keep reads current after updates, including when Redis recovers with an older entry still present.

## Features

- Read items through Redis with automatic database-cache fallback on Redis failures.
- Invalidate cached descriptions through database-backed revision keys.

## Setup

Use PHP 8.4.1 or later, Composer, PDO SQLite, and PhpRedis 6 or later. Use either a dedicated local Redis instance or an unused logical database on an existing local Redis instance.

```bash
composer install
cp .env.example .env
touch database/database.sqlite
php artisan migrate --seed
```

The seed creates item 1. Set `REDIS_HOST` and `REDIS_PORT` in `.env` to match your local instance. On a shared standalone instance, set `REDIS_CACHE_DB` to an unused logical database index and `CACHE_PREFIX` to a unique prefix for the run. Use a separate SQLite file for each run.

## Try it

On a fresh setup, run these commands with Redis reachable. The first read loads the item from SQLite and reports `origin`. The second reports `redis`.

```bash
php artisan item:show 1
php artisan item:show 1
```

Point the commands at an unused loopback port to simulate a connection failure while keeping the old entry on the original Redis instance. The first read reports `origin`, and the second reports `database`. The update advances the revision and the next read returns the new description.

```bash
REDIS_PORT=6399 php artisan item:show 1
REDIS_PORT=6399 php artisan item:show 1
php artisan item:update 1 'A compass with a blue dial.'
REDIS_PORT=6399 php artisan item:show 1
```

Return to the configured Redis port. The next read fills Redis under the new revision and reports `origin`. Another read reports `redis`. Run the sequence promptly to keep the original 60-second entry present during recovery.

```bash
php artisan item:show 1
php artisan item:show 1
```

## Architecture and cache flow

```mermaid
flowchart LR
    CLI[Artisan command] --> Reader[CachedItemReader]
    Reader -->|Current revision and payload on misses| Origin[(SQLite item table)]
    Reader -->|First lookup| Redis[(Redis cache)]
    Reader -->|Redis failure| Fallback[(SQLite cache table)]
    Update[UpdateItemService] -->|Update and increment revision| Origin
```

- `CachedItemReader` reads the current revision from SQLite and looks up `items:{id}:v{revision}` in Redis. On a healthy miss, it loads the item from SQLite and caches the payload for 60 seconds.
- If Redis throws a client exception or rejects a cache write, the reader tries the Laravel database store. A fallback hit is served immediately. A fallback miss is filled from the origin. If both caches fail and the item table is readable, the reader returns the item from the origin.
- `UpdateItemService` changes the description and increments the revision in one SQL statement. Older keys become unreachable for new reads and expire by TTL. If a write races a cache miss, the reader stores the payload under the revision returned with that payload.
- Connection and read timeouts default to 0.2 seconds each and are configurable via `REDIS_CONNECT_TIMEOUT` and `REDIS_READ_TIMEOUT`. Additional PhpRedis and Laravel command retries are configured to zero. Laravel may still reconnect and retry a safe read once after losing an established connection, so the timeout settings are per operation.

## Tests

```bash
composer test
```

The tests use real in-memory SQLite and Laravel's database cache. Array and exception-throwing doubles represent Redis, so the suite runs without a server. Coverage includes expiry, connection failures, read timeouts, failed cache writes, recovery with stale keys present, an update during a cache miss, and the CLI commands.

## Known limitations

- Each read queries SQLite for the authoritative revision, even on a cache hit. The benefit is avoiding a larger payload load. A read already in flight can still return the revision it observed before a concurrent update committed.
- The fallback uses the same SQLite database as the item table, so the demo requires the origin database to be available. A cold Redis key after recovery is filled from the origin.
- There is no circuit breaker, cross-store cache replication, or stampede protection. During outages each read attempts Redis first. Expired database rows from superseded keys may remain until pruned.
- If you reset the SQLite database, choose a new `CACHE_PREFIX` before rereading the seeded item. A fresh database restarts the revision sequence.
