<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            RbacSeeder::class,
            OrganizationSeeder::class,
            CoaSeeder::class,
            MasterDataSeeder::class,
            BillingTypeSeeder::class,
            CatalogProductSeeder::class,
            HonorComponentSeeder::class,
            AttendanceShiftSeeder::class,
        ]);
    }
}
