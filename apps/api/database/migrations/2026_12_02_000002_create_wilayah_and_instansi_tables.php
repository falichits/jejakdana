<?php

declare(strict_types=1);

use App\Domain\Shared\Support\PostgresCheckConstraint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('wilayah', function (Blueprint $table): void {
            $table->id();
            $table->string('kode_bps', 10)->unique();
            $table->string('nama', 120);
            $table->string('tipe', 20);
            $table->foreignId('parent_id')->nullable()->constrained('wilayah')->nullOnDelete();
            $table->integer('populasi')->nullable();
            $table->decimal('kemiskinan_pct', 5, 2)->nullable();
            $table->timestampsTz();
        });

        DB::statement('ALTER TABLE wilayah ADD COLUMN geom GEOMETRY(MultiPolygon, 4326) NULL');
        DB::statement('ALTER TABLE wilayah ADD COLUMN centroid GEOMETRY(Point, 4326) NULL');
        PostgresCheckConstraint::addIn('wilayah', 'tipe', 'chk_wilayah_tipe', [
            'nasional',
            'provinsi',
            'kabupaten',
            'kecamatan',
            'desa',
            'kelurahan',
        ]);

        Schema::create('instansi', function (Blueprint $table): void {
            $table->id();
            $table->string('nama', 255);
            $table->string('nama_normalized', 255);
            $table->string('tipe', 20);
            $table->foreignId('wilayah_id')->nullable()->constrained('wilayah')->nullOnDelete();
            $table->string('kode_satker', 40)->nullable();
            $table->string('domain_email', 120)->nullable();
            $table->string('ppid_email', 120)->nullable();
            $table->text('ppid_url')->nullable();
            $table->timestampsTz();
        });

        PostgresCheckConstraint::addIn('instansi', 'tipe', 'chk_instansi_tipe', [
            'kementerian',
            'lembaga',
            'opd_provinsi',
            'opd_kabkota',
            'kecamatan',
            'pemdes',
            'rt_rw',
            'bumn',
            'blu',
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('instansi');
        Schema::dropIfExists('wilayah');
    }
};
