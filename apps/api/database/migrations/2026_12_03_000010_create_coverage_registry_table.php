<?php

declare(strict_types=1);

use App\Domain\Shared\Support\PostgresCheckConstraint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coverage_registry', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('wilayah_id')->constrained('wilayah')->cascadeOnDelete();
            $table->smallInteger('tahun');
            $table->string('jenis_data', 40);
            $table->unsignedBigInteger('total_available')->default(0);
            $table->unsignedBigInteger('total_expected')->nullable();
            $table->decimal('coverage_pct', 6, 2)->nullable();
            $table->string('status', 25);
            $table->text('sumber_url')->nullable();
            $table->timestampTz('diambil_pada')->nullable();
            $table->text('catatan_batasan')->nullable();
            $table->timestampsTz();

            $table->unique(['wilayah_id', 'tahun', 'jenis_data'], 'uq_coverage_registry_scope');
            $table->index(['tahun', 'jenis_data', 'status'], 'idx_coverage_registry_lookup');
        });

        PostgresCheckConstraint::addIn('coverage_registry', 'jenis_data', 'chk_coverage_registry_jenis', [
            'wilayah',
            'apbn',
            'apbd',
            'program',
            'kegiatan',
            'paket',
            'dokumen',
            'rab',
            'kontrak',
            'pembayaran',
            'realisasi',
            'penerima_manfaat',
            'transfer',
            'harga_acuan',
        ]);

        PostgresCheckConstraint::addIn('coverage_registry', 'status', 'chk_coverage_registry_status', [
            'tersedia',
            'sebagian',
            'belum_tersedia',
            'tidak_dapat_diakses',
            'belum_diproses',
            'tidak_relevan',
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('coverage_registry');
    }
};
