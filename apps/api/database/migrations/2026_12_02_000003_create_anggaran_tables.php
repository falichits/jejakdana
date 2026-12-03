<?php

declare(strict_types=1);

use App\Domain\Shared\Enums\JenisKegiatan;
use App\Domain\Shared\Enums\LevelPembelanjaan;
use App\Domain\Shared\Enums\ProvenanceLabel;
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
        Schema::create('sumber_dana', function (Blueprint $table): void {
            $table->smallIncrements('id');
            $table->string('kode', 20)->unique();
            $table->string('nama', 120);
            $table->string('tipe', 20);
        });

        PostgresCheckConstraint::addIn('sumber_dana', 'tipe', 'chk_sumber_dana_tipe', ['pusat', 'transfer', 'daerah', 'desa', 'lain']);

        Schema::create('program', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('instansi_id')->constrained('instansi');
            $table->foreignId('wilayah_id')->nullable()->constrained('wilayah')->nullOnDelete();
            $table->smallInteger('tahun');
            $table->string('kode', 40);
            $table->string('nama', 255);
            $table->decimal('pagu', 18, 2);
            $table->decimal('realisasi', 18, 2)->nullable();
            $table->smallInteger('sumber_dana_id');
            $table->foreign('sumber_dana_id')->references('id')->on('sumber_dana');
            $table->string('level_pembelanjaan', 20);
            $table->foreignId('transfer_id')->nullable()->constrained('program')->nullOnDelete();
            $table->boolean('is_transfer')->default(false);
            $table->string('provenance_label', 20);
            $table->text('sumber_url');
            $table->timestampTz('diambil_pada');
            $table->timestampsTz();

            $table->unique(['instansi_id', 'tahun', 'kode', 'level_pembelanjaan'], 'uq_program_instansi_tahun_kode_level');
        });

        DB::statement('ALTER TABLE program ADD CONSTRAINT chk_program_pagu CHECK (pagu >= 0)');
        PostgresCheckConstraint::addIn('program', 'level_pembelanjaan', 'chk_program_level_pembelanjaan', LevelPembelanjaan::values());
        PostgresCheckConstraint::addIn('program', 'provenance_label', 'chk_program_provenance_label', ProvenanceLabel::values());

        Schema::create('kegiatan', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('program_id')->constrained('program')->cascadeOnDelete();
            $table->string('kode', 40);
            $table->string('nama', 255);
            $table->decimal('pagu', 18, 2);
            $table->decimal('realisasi', 18, 2)->nullable();
            $table->string('jenis', 20);
            $table->string('provenance_label', 20);
            $table->text('sumber_url');
            $table->timestampTz('diambil_pada');
            $table->timestampsTz();
        });

        PostgresCheckConstraint::addIn('kegiatan', 'jenis', 'chk_kegiatan_jenis', JenisKegiatan::values());
        PostgresCheckConstraint::addIn('kegiatan', 'provenance_label', 'chk_kegiatan_provenance_label', ProvenanceLabel::values());

        Schema::create('penerima_manfaat', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('kegiatan_id')->constrained('kegiatan')->cascadeOnDelete();
            $table->string('nama_penerima', 200);
            $table->string('jenis_penerima', 20);
            $table->integer('jumlah_penerima')->default(1);
            $table->decimal('nilai', 18, 2);
            $table->string('periode', 30);
            $table->foreignId('wilayah_id')->constrained('wilayah');
            $table->string('provenance_label', 20);
            $table->text('sumber_url');
            $table->timestampTz('diambil_pada');
            $table->timestampsTz();

            $table->unique(['kegiatan_id', 'nama_penerima', 'periode'], 'uq_penerima_kegiatan_nama_periode');
        });

        PostgresCheckConstraint::addIn('penerima_manfaat', 'jenis_penerima', 'chk_penerima_manfaat_jenis', ['rt', 'rw', 'kelompok', 'individu_anonim', 'lembaga']);
        DB::statement('ALTER TABLE penerima_manfaat ADD CONSTRAINT chk_penerima_manfaat_jumlah CHECK (jumlah_penerima > 0)');
        DB::statement('ALTER TABLE penerima_manfaat ADD CONSTRAINT chk_penerima_manfaat_nilai CHECK (nilai >= 0)');
        PostgresCheckConstraint::addIn('penerima_manfaat', 'provenance_label', 'chk_penerima_manfaat_provenance_label', ProvenanceLabel::values());
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('penerima_manfaat');
        Schema::dropIfExists('kegiatan');
        Schema::dropIfExists('program');
        Schema::dropIfExists('sumber_dana');
    }
};
