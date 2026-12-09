<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paket', function (Blueprint $table): void {
            if (! Schema::hasColumn('paket', 'kode_rup')) {
                $table->string('kode_rup', 40)->nullable()->after('kode_paket');
                $table->index('kode_rup', 'idx_paket_kode_rup');
            }

            if (! Schema::hasColumn('paket', 'metadata_spse')) {
                $table->jsonb('metadata_spse')->nullable()->after('sumber_url');
            }
        });
    }

    public function down(): void
    {
        Schema::table('paket', function (Blueprint $table): void {
            if (Schema::hasColumn('paket', 'kode_rup')) {
                $table->dropIndex('idx_paket_kode_rup');
                $table->dropColumn('kode_rup');
            }

            if (Schema::hasColumn('paket', 'metadata_spse')) {
                $table->dropColumn('metadata_spse');
            }
        });
    }
};
