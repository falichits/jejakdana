<?php

declare(strict_types=1);

use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\PresisiLokasi;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusPaket;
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
        Schema::create('penyedia', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->string('nama', 255);
            $table->string('nama_normalized', 255);
            $table->string('npwp_hmac', 64)->nullable()->unique();
            $table->string('bentuk_usaha', 60)->nullable();
            $table->text('alamat')->nullable();
            $table->foreignId('wilayah_id')->nullable()->constrained('wilayah')->nullOnDelete();
            $table->date('tanggal_berdiri')->nullable();
            $table->timestampsTz();
        });

        Schema::create('paket', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->string('lpse_kode', 20);
            $table->string('kode_paket', 40);
            $table->smallInteger('tahun');
            $table->text('nama');
            $table->string('jenis', 25);
            $table->string('metode', 30);
            $table->decimal('pagu', 18, 2)->nullable();
            $table->decimal('hps', 18, 2)->nullable();
            $table->decimal('nilai_kontrak', 18, 2)->nullable();
            $table->string('status', 20);
            $table->foreignId('instansi_id')->constrained('instansi');
            $table->foreignId('kegiatan_id')->nullable()->constrained('kegiatan')->nullOnDelete();
            $table->smallInteger('sumber_dana_id')->nullable();
            $table->foreign('sumber_dana_id')->references('id')->on('sumber_dana')->nullOnDelete();
            $table->string('satker', 255)->nullable();
            $table->string('ppk_inisial', 20)->nullable();
            $table->text('lokasi_text')->nullable();
            $table->foreignId('wilayah_id')->nullable()->constrained('wilayah')->nullOnDelete();
            $table->string('presisi_lokasi', 20);
            $table->date('jadwal_mulai')->nullable();
            $table->date('jadwal_selesai')->nullable();
            $table->string('provenance_label', 20)->default(ProvenanceLabel::Portal->value);
            $table->text('sumber_url');
            $table->timestampTz('pertama_dilihat');
            $table->timestampTz('terakhir_dilihat');
            $table->string('hash_konten', 64);
            $table->timestampsTz();

            $table->unique(['lpse_kode', 'tahun', 'kode_paket'], 'uq_paket_lpse_tahun_kode');
        });

        DB::statement('ALTER TABLE paket ADD COLUMN geom_titik GEOMETRY(Point, 4326) NULL');
        PostgresCheckConstraint::addIn('paket', 'jenis', 'chk_paket_jenis', JenisPaket::values());
        PostgresCheckConstraint::addIn('paket', 'metode', 'chk_paket_metode', MetodePengadaan::values());
        PostgresCheckConstraint::addIn('paket', 'status', 'chk_paket_status', StatusPaket::values());
        PostgresCheckConstraint::addIn('paket', 'presisi_lokasi', 'chk_paket_presisi_lokasi', PresisiLokasi::values());
        PostgresCheckConstraint::addIn('paket', 'provenance_label', 'chk_paket_provenance_label', ProvenanceLabel::values());

        Schema::create('peserta', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('paket_id')->constrained('paket')->cascadeOnDelete();
            $table->foreignId('penyedia_id')->constrained('penyedia');
            $table->decimal('harga_penawaran', 18, 2)->nullable();
            $table->decimal('harga_terkoreksi', 18, 2)->nullable();
            $table->string('hasil_kualifikasi', 60)->nullable();
            $table->boolean('menang')->default(false);
            $table->timestampsTz();

            $table->unique(['paket_id', 'penyedia_id'], 'uq_peserta_paket_penyedia');
        });

        Schema::create('jadwal_tahap', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('paket_id')->constrained('paket')->cascadeOnDelete();
            $table->smallInteger('urutan');
            $table->string('tahap', 100);
            $table->timestampTz('mulai')->nullable();
            $table->timestampTz('selesai')->nullable();
            $table->smallInteger('perubahan_count')->default(0);
            $table->timestampsTz();
        });

        Schema::create('kontrak', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('paket_id')->constrained('paket')->cascadeOnDelete();
            $table->foreignId('penyedia_id')->constrained('penyedia');
            $table->string('nomor', 100)->nullable();
            $table->decimal('nilai', 18, 2);
            $table->date('tanggal_ttd')->nullable();
            $table->date('tanggal_mulai')->nullable();
            $table->date('tanggal_selesai')->nullable();
            $table->foreignId('addendum_dari')->nullable()->constrained('kontrak')->nullOnDelete();
            $table->text('alasan_addendum')->nullable();
            $table->unsignedBigInteger('sumber_dokumen_id')->nullable();
            $table->string('provenance_label', 20);
            $table->timestampsTz();
        });

        PostgresCheckConstraint::addIn('kontrak', 'provenance_label', 'chk_kontrak_provenance_label', ProvenanceLabel::values());

        Schema::create('pembayaran', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('kontrak_id')->constrained('kontrak')->cascadeOnDelete();
            $table->string('termin', 30);
            $table->date('tanggal')->nullable();
            $table->decimal('nilai', 18, 2);
            $table->decimal('progres_fisik_pct', 5, 2)->nullable();
            $table->unsignedBigInteger('sumber_dokumen_id')->nullable();
            $table->string('provenance_label', 20);
            $table->string('status_verifikasi', 20);
            $table->timestampsTz();
        });

        PostgresCheckConstraint::addIn('pembayaran', 'provenance_label', 'chk_pembayaran_provenance_label', ProvenanceLabel::values());
        PostgresCheckConstraint::addIn('pembayaran', 'status_verifikasi', 'chk_pembayaran_status_verifikasi', ['resmi', 'permohonan', 'belum_diverifikasi']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pembayaran');
        Schema::dropIfExists('kontrak');
        Schema::dropIfExists('jadwal_tahap');
        Schema::dropIfExists('peserta');
        Schema::dropIfExists('paket');
        Schema::dropIfExists('penyedia');
    }
};
