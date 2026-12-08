<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Anggaran\Services\BelanjaAggregationService;
use App\Domain\Penyedia\Services\PenyediaQueryService;
use App\Domain\Shared\Support\CacheVersion;
use Database\Seeders\CompetitionDemoSeeder;
use Database\Seeders\NationalPublicDataSeeder;
use Illuminate\Console\Command;

class SeedDemoCommand extends Command
{
    protected $signature = 'jejakdana:seed-demo {--skip-boundaries : Skip importing 38 province geometries}';

    protected $description = 'Seed curated 7-layer demo data, import province boundaries, match RAB, compute findings, refresh views, and sync Meilisearch';

    public function handle(
        BelanjaAggregationService $belanjaAggregationService,
        PenyediaQueryService $penyediaQueryService,
    ): int {
        if (! $this->option('skip-boundaries') && is_file(storage_path('app/reference/indonesia-provinces-38.geojson'))) {
            $this->info('Importing 38 province boundaries...');
            $this->call('jejakdana:import-province-boundaries');
        }

        $this->info('Seeding curated 7-layer competition dataset...');
        $this->call('db:seed', ['--class' => CompetitionDemoSeeder::class, '--force' => true]);

        $this->info('Seeding verified national APBN 2026 & 38-province public budget dataset...');
        $this->call('db:seed', ['--class' => NationalPublicDataSeeder::class, '--force' => true]);

        $this->info('Importing detailed province datasets (Kab/Kota, Kecamatan, Desa/Gampong)...');
        $this->call('jejakdana:import-province-data', ['--all' => true, '--skip-refresh' => true]);

        $this->info('Matching RAB items against SHBJ & e-Katalog references...');
        $this->call('jejakdana:match-rab');

        $this->info('Evaluating deterministic findings...');
        $this->call('jejakdana:run-findings');

        $this->info('Refreshing materialized views & bumping caches...');
        $belanjaAggregationService->refreshWilayahSummary();
        $penyediaQueryService->refreshPenyediaSummary();
        CacheVersion::bump('wilayah');
        CacheVersion::bump('paket');
        CacheVersion::bump('penyedia');

        $this->info('Syncing Meilisearch indexes...');
        $this->call('jejakdana:search-sync');

        $this->info('[OK] JejakDana 7-layer demo environment is ready.');

        return self::SUCCESS;
    }
}
