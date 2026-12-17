<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /** php artisan migrate --seed: a local copy with the demo menu, orders and accounts. */
    public function run(): void
    {
        $this->call(DemoSeeder::class);
    }
}
