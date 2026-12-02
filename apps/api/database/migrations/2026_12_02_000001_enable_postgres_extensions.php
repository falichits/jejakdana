<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS postgis');
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        DB::statement('CREATE EXTENSION IF NOT EXISTS pgcrypto');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Extensions (postgis, pg_trgm, pgcrypto) are database-level prerequisites
        // shared with preinstalled PostGIS extensions; keep enabled on rollback.
    }
};
