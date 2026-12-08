<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE paket ALTER COLUMN lpse_kode TYPE VARCHAR(50)');
    }

    public function down(): void
    {
        // Keep widened column on rollback if values exceed 20 chars
        DB::statement('ALTER TABLE paket ALTER COLUMN lpse_kode TYPE VARCHAR(50)');
    }
};
