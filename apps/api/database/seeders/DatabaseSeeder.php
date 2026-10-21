<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     *
     * No users or organizations are seeded: accounts are created through registration.
     */
    public function run(): void
    {
        $this->call([
            AccessControlSeeder::class,
            ComplianceVersionSeeder::class,
            TaxCategorySeeder::class,
            ZatcaApiProfileSeeder::class,
            ZatcaErrorCatalogSeeder::class,
        ]);
    }
}
