<?php

namespace App;

use Illuminate\Cache\CacheManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RedisException;

final class CachedItemReader
{
    private const TTL_SECONDS = 60;

    public function __construct(private readonly CacheManager $cache) {}

    /**
     * @return array{source: string, item: array{id: int, revision: int, description: string}}|null
     */
    public function read(int $id): ?array
    {
        $items = DB::table('items')->where('id', $id);
        $revision = $items->value('revision');

        if ($revision === null) {
            return null;
        }

        $key = ItemCacheKey::forRevision($id, (int) $revision);
        $payload = null;

        foreach (['redis', 'database'] as $storeName) {
            try {
                $store = $this->cache->store($storeName);
                $cached = $store->get($key);
            } catch (RedisException|QueryException) {
                continue;
            }

            if ($cached !== null) {
                return ['source' => $storeName, 'item' => $cached];
            }

            $payload ??= $this->loadPayload($id);

            if ($payload === null) {
                return null;
            }

            // A concurrent update may have advanced the revision since the initial lookup.
            $key = ItemCacheKey::forRevision($id, $payload['revision']);

            try {
                if ($store->put($key, $payload, self::TTL_SECONDS)) {
                    break;
                }
            } catch (RedisException|QueryException) {
                continue;
            }
        }

        $payload ??= $this->loadPayload($id);

        return $payload === null ? null : ['source' => 'origin', 'item' => $payload];
    }

    /** @return array{id: int, revision: int, description: string}|null */
    private function loadPayload(int $id): ?array
    {
        $row = DB::table('items')->where('id', $id)->first(['revision', 'description']);

        return $row === null ? null : [
            'id' => $id,
            'revision' => (int) $row->revision,
            'description' => $row->description,
        ];
    }
}
