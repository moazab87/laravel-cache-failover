<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('items')->insertOrIgnore([
            'id' => 1,
            'description' => 'A brass compass for a fictional expedition.',
        ]);
    }
}
