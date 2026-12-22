<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * The data every database needs. Safe to run on a live database:
 * `php artisan db:seed --force`.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            ReferenceDataSeeder::class,
            MasterDataSeeder::class,
            HighSchoolSeeder::class,
        ]);
    }
}
