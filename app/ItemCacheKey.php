<?php

namespace App;

final class ItemCacheKey
{
    public static function forRevision(int $id, int $revision): string
    {
        return "items:{$id}:v{$revision}";
    }
}
