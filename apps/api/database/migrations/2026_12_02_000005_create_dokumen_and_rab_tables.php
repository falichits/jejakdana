<?php

declare(strict_types=1);

use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusAksesDokumen;
use App\Domain\Shared\Support\PostgresCheckConstraint;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('dokumen', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('paket_id')->constrained('paket')->cascadeOnDelete();
            $table->string('tipe', 30);
            $table->string('judul', 255);
            $table->text('url_asli')->nullable();
            $table->string('object_key', 255)->nullable();
            $table->string('mime_type', 80)->nullable();
            $table->string('hash_sha256', 64)->nullable();
            $table->bigInteger('ukuran_bytes')->nullable();
            $table->string('status_akses', 25);
            $table->string('provenance_label', 20);
            $table->timestampTz('diambil_pada');
            $table->timestampsTz();
        });

        PostgresCheckConstraint::addIn('dokumen', 'tipe', 'chk_dokumen_tipe', [
            'pengumuman',
            'dokumen_pemilihan',
            'kontrak',
            'addendum',
            'rab',
            'boq',
            'berita_acara',
            'laporan',
            'jawaban_ppid',
        ]);
        PostgresCheckConstraint::addIn('dokumen', 'status_akses', 'chk_dokumen_status_akses', StatusAksesDokumen::values());
        PostgresCheckConstraint::addIn('dokumen', 'provenance_label', 'chk_dokumen_provenance_label', ProvenanceLabel::values());

        Schema::table('kontrak', function (Blueprint $table): void {
            $table->foreign('sumber_dokumen_id')->references('id')->on('dokumen')->nullOnDelete();
        });

        Schema::table('pembayaran', function (Blueprint $table): void {
            $table->foreign('sumber_dokumen_id')->references('id')->on('dokumen')->nullOnDelete();
        });

        Schema::create('rab_item', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('paket_id')->constrained('paket')->cascadeOnDelete();
            $table->string('kode', 30)->nullable();
            $table->text('uraian');
            $table->text('uraian_normalized');
            $table->string('satuan', 30);
            $table->decimal('volume', 14, 3);
            $table->decimal('harga_satuan', 18, 2);
            $table->decimal('jumlah', 18, 2);
            $table->foreignId('sumber_dokumen_id')->nullable()->constrained('dokumen')->nullOnDelete();
            $table->string('provenance_label', 20);
            $table->timestampsTz();
        });

        PostgresCheckConstraint::addIn('rab_item', 'provenance_label', 'chk_rab_item_provenance_label', ProvenanceLabel::values());

        Schema::create('harga_acuan', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('wilayah_id')->constrained('wilayah');
            $table->smallInteger('tahun');
            $table->string('kode', 40)->nullable();
            $table->text('uraian');
            $table->text('uraian_normalized');
            $table->string('satuan', 30);
            $table->decimal('harga', 18, 2);
            $table->string('jenis_acuan', 25);
            $table->text('sumber_url');
            $table->timestampTz('diambil_pada');
            $table->timestampsTz();
        });

        PostgresCheckConstraint::addIn('harga_acuan', 'jenis_acuan', 'chk_harga_acuan_jenis', ['shbj_daerah', 'e_katalog', 'ihk', 'standar_nasional']);

        Schema::create('rab_perbandingan', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('rab_item_id')->unique()->constrained('rab_item')->cascadeOnDelete();
            $table->foreignId('harga_acuan_id')->constrained('harga_acuan');
            $table->foreignId('ekatalog_acuan_id')->nullable()->constrained('harga_acuan')->nullOnDelete();
            $table->string('match_method', 20);
            $table->decimal('match_score', 4, 3)->nullable();
            $table->decimal('selisih_rupiah', 18, 2);
            $table->decimal('selisih_pct', 8, 2);
            $table->decimal('toleransi_pct', 5, 2)->default(15.00);
            $table->boolean('di_atas_acuan');
            $table->timestampTz('dihitung_pada');
        });

        PostgresCheckConstraint::addIn('rab_perbandingan', 'match_method', 'chk_rab_perbandingan_match_method', ['kode_eksak', 'trigram_auto', 'manual_kurasi']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rab_perbandingan');
        Schema::dropIfExists('harga_acuan');
        Schema::dropIfExists('rab_item');

        Schema::table('pembayaran', function (Blueprint $table): void {
            $table->dropForeign(['sumber_dokumen_id']);
        });

        Schema::table('kontrak', function (Blueprint $table): void {
            $table->dropForeign(['sumber_dokumen_id']);
        });

        Schema::dropIfExists('dokumen');
    }
};
