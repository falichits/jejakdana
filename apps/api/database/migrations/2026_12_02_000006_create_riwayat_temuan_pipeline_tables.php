<?php

declare(strict_types=1);

use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\StatusSumberPipeline;
use App\Domain\Shared\Enums\TingkatTemuan;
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
        Schema::create('snapshot', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('paket_id')->constrained('paket')->cascadeOnDelete();
            $table->string('raw_archive_key', 255);
            $table->string('hash_konten', 64);
            $table->jsonb('payload');
            $table->jsonb('diff')->nullable();
            $table->timestampTz('diambil_pada');
        });

        DB::statement('ALTER TABLE snapshot ADD COLUMN changed_fields TEXT[] NULL');

        Schema::create('temuan', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('paket_id')->constrained('paket')->cascadeOnDelete();
            $table->string('jenis', 40);
            $table->string('tingkat', 15);
            $table->string('judul_netral', 200);
            $table->jsonb('detail');
            $table->string('versi_algoritma', 20);
            $table->boolean('is_active')->default(true);
            $table->timestampTz('dihitung_pada');

            $table->unique(['paket_id', 'jenis', 'versi_algoritma'], 'uq_temuan_paket_jenis_versi');
        });

        PostgresCheckConstraint::addIn('temuan', 'jenis', 'chk_temuan_jenis', JenisTemuan::values());
        PostgresCheckConstraint::addIn('temuan', 'tingkat', 'chk_temuan_tingkat', TingkatTemuan::values());

        Schema::create('pipeline_sources', function (Blueprint $table): void {
            $table->id();
            $table->string('kode', 30)->unique();
            $table->string('nama', 120);
            $table->text('base_url');
            $table->foreignId('wilayah_id')->nullable()->constrained('wilayah')->nullOnDelete();
            $table->boolean('robots_allowed')->default(true);
            $table->timestampTz('robots_checked_at')->nullable();
            $table->string('status', 25);
            $table->smallInteger('consecutive_failures')->default(0);
            $table->timestampTz('circuit_open_until')->nullable();
            $table->timestampTz('last_success_at')->nullable();
            $table->text('catatan_batasan')->nullable();
            $table->timestampsTz();
        });

        PostgresCheckConstraint::addIn('pipeline_sources', 'status', 'chk_pipeline_sources_status', StatusSumberPipeline::values());

        Schema::create('pipeline_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('source_id')->constrained('pipeline_sources')->cascadeOnDelete();
            $table->string('stage', 20);
            $table->string('status', 20);
            $table->integer('fetched_count')->default(0);
            $table->integer('parsed_count')->default(0);
            $table->integer('changed_count')->default(0);
            $table->text('error_summary')->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();
        });

        PostgresCheckConstraint::addIn('pipeline_runs', 'status', 'chk_pipeline_runs_status', ['running', 'success', 'partial', 'failed']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pipeline_runs');
        Schema::dropIfExists('pipeline_sources');
        Schema::dropIfExists('temuan');
        Schema::dropIfExists('snapshot');
    }
};
