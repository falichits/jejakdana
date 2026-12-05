<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Lightweight fixture used by API feature tests.
 *
 * It seeds only the demo hierarchy (national → East Java → Surabaya family)
 * plus reference data, so tests can assert exact counts without pulling in the
 * 91k-row national directory. Production/dev seeding still uses DatabaseSeeder.
 */
class TestFixtureSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            WilayahSeeder::class,
            SumberDanaSeeder::class,
            HariLiburSeeder::class,
            PipelineSourceSeeder::class,
        ]);
    }
}
