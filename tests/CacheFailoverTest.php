<?php

namespace Tests;

use App\CachedItemReader;
use App\ItemCacheKey;
use App\UpdateItemService;
use Illuminate\Cache\Repository;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RedisException;

final class CacheFailoverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.stores.redis.driver' => 'test-primary']);
        $this->usePrimary(Cache::store('array'));

        $this->seed();
    }

    public function test_a_healthy_primary_is_filled_on_a_miss_and_used_until_expiry(): void
    {
        $reader = app(CachedItemReader::class);

        $first = $reader->read(1);
        $this->assertSame('origin', $first['source']);
        $this->assertSame($first['item'], Cache::store('redis')->get(ItemCacheKey::forRevision(1, 1)));
        $this->assertDatabaseCount('cache', 0);
        $this->assertSame(['source' => 'redis', 'item' => $first['item']], $reader->read(1));

        $this->travel(61)->seconds();

        $this->assertSame($first, $reader->read(1));
    }

    public function test_a_cold_redis_connection_failure_populates_the_database_cache(): void
    {
        $this->setPrimaryFailureOnRead('Connection refused');
        $reader = app(CachedItemReader::class);

        $first = $reader->read(1);

        $this->assertSame('origin', $first['source']);
        $this->assertDatabaseCount('cache', 1);
        $this->assertSame(['source' => 'database', 'item' => $first['item']], $reader->read(1));
    }

    public function test_a_redis_read_timeout_uses_an_existing_database_cache_entry(): void
    {
        $this->setPrimaryFailureOnRead('read error on connection');
        $payload = ['id' => 1, 'revision' => 1, 'description' => 'A cached brass compass.'];
        Cache::store('database')->put(ItemCacheKey::forRevision(1, 1), $payload, 60);

        $this->assertSame(
            ['source' => 'database', 'item' => $payload],
            app(CachedItemReader::class)->read(1),
        );
    }

    #[DataProvider('writeFailures')]
    public function test_a_redis_write_failure_still_populates_the_fallback(bool $throws): void
    {
        $primary = $this->createMock(Repository::class);
        $primary->expects($this->once())->method('get')->willReturn(null);
        $write = $primary->expects($this->once())->method('put');
        if ($throws) {
            $write->willThrowException(new RedisException('Connection closed'));
        } else {
            $write->willReturn(false);
        }
        $this->usePrimary($primary);

        $first = app(CachedItemReader::class)->read(1);

        $this->assertSame('origin', $first['source']);
        $this->assertSame($first['item'], Cache::store('database')->get(ItemCacheKey::forRevision(1, 1)));
    }

    public static function writeFailures(): array
    {
        return ['exception' => [true], 'false result' => [false]];
    }

    public function test_updating_during_an_outage_cannot_revive_an_old_key_when_redis_recovers(): void
    {
        $reader = app(CachedItemReader::class);
        $healthyPrimary = Cache::store('redis');
        $old = $reader->read(1)['item'];

        $this->setPrimaryFailureOnRead('Connection refused');
        $reader->read(1);
        $this->assertTrue(app(UpdateItemService::class)->update(1, 'A compass with a blue dial.'));
        $new = ['id' => 1, 'revision' => 2, 'description' => 'A compass with a blue dial.'];
        $this->assertSame(['source' => 'origin', 'item' => $new], $reader->read(1));
        $this->assertSame(['source' => 'database', 'item' => $new], $reader->read(1));

        $this->usePrimary($healthyPrimary);
        $this->assertSame($old, $healthyPrimary->get(ItemCacheKey::forRevision(1, 1)));
        $this->assertSame($old, Cache::store('database')->get(ItemCacheKey::forRevision(1, 1)));
        $this->assertSame(['source' => 'origin', 'item' => $new], $reader->read(1));
        $this->assertSame(['source' => 'redis', 'item' => $new], $reader->read(1));
    }

    public function test_a_miss_stores_a_concurrent_update_under_the_payloads_own_revision(): void
    {
        DB::listen(function (QueryExecuted $query): void {
            if (str_starts_with($query->sql, 'select "revision" from "items"')) {
                app(UpdateItemService::class)->update(1, 'A compass with a silver dial.');
            }
        });

        $result = app(CachedItemReader::class)->read(1);

        $this->assertSame(2, $result['item']['revision']);
        $this->assertNull(Cache::store('redis')->get(ItemCacheKey::forRevision(1, 1)));
        $this->assertSame($result['item'], Cache::store('redis')->get(ItemCacheKey::forRevision(1, 2)));
    }

    public function test_both_cache_stores_can_fail_while_the_item_remains_readable(): void
    {
        $this->setPrimaryFailureOnRead('Connection refused');
        Schema::drop('cache');

        $result = app(CachedItemReader::class)->read(1);

        $this->assertSame('origin', $result['source']);
        $this->assertSame(1, $result['item']['revision']);
    }

    public function test_an_origin_database_error_propagates(): void
    {
        Schema::drop('items');

        $this->expectException(QueryException::class);

        app(CachedItemReader::class)->read(1);
    }

    public function test_a_programming_error_in_the_cache_is_not_treated_as_an_outage(): void
    {
        $primary = $this->createStub(Repository::class);
        $primary->method('get')->willThrowException(new LogicException('Invalid cache configuration'));
        $this->usePrimary($primary);

        $this->expectException(LogicException::class);

        app(CachedItemReader::class)->read(1);
    }

    public function test_the_demo_commands_round_trip_a_description_as_json(): void
    {
        $this->artisan('item:update', ['id' => '1', 'description' => '<info>Compass</info>'])
            ->expectsOutput('Item updated.')
            ->assertSuccessful();

        $this->artisan('item:show', ['id' => '1'])
            ->expectsOutput('{"source":"origin","item":{"id":1,"revision":2,"description":"<info>Compass<\/info>"}}')
            ->assertSuccessful();

        $this->artisan('item:show', ['id' => '99'])->expectsOutput('Item not found.')->assertFailed();
    }

    private function setPrimaryFailureOnRead(string $message): void
    {
        $primary = $this->createStub(Repository::class);
        $primary->method('get')->willThrowException(new RedisException($message));
        $this->usePrimary($primary);
    }

    private function usePrimary(Repository $primary): void
    {
        Cache::forgetDriver('redis');
        Cache::extend('test-primary', static fn (): Repository => $primary);
    }
}
