<?php

namespace App;

use Illuminate\Support\Facades\DB;

final class UpdateItemService
{
    public function update(int $id, string $description): bool
    {
        // A single SQL statement makes the description and revision visible together.
        return DB::table('items')->where('id', $id)->increment('revision', 1, [
            'description' => $description,
        ]) === 1;
    }
}
