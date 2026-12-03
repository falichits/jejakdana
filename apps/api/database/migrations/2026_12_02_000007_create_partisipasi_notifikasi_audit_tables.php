<?php

declare(strict_types=1);

use App\Domain\Shared\Enums\StatusModerasi;
use App\Domain\Shared\Enums\StatusPpid;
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
        Schema::create('permintaan_informasi', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('paket_id')->nullable()->constrained('paket')->nullOnDelete();
            $table->foreignId('instansi_id')->constrained('instansi');
            $table->jsonb('dokumen_diminta');
            $table->text('isi_permintaan');
            $table->string('token_hash', 64)->unique();
            $table->date('tanggal_kirim')->nullable();
            $table->date('tenggat_awal')->nullable();
            $table->date('tenggat_perpanjangan')->nullable();
            $table->string('status', 20);
            $table->string('pdf_object_key', 255)->nullable();
            $table->string('keberatan_pdf_key', 255)->nullable();
            $table->foreignId('jawaban_dokumen_id')->nullable()->constrained('dokumen')->nullOnDelete();
            $table->string('hash_bukti', 64);
            $table->timestampsTz();
        });

        PostgresCheckConstraint::addIn('permintaan_informasi', 'status', 'chk_permintaan_informasi_status', StatusPpid::values());

        Schema::create('hari_libur', function (Blueprint $table): void {
            $table->date('tanggal')->primary();
            $table->string('keterangan', 120);
        });

        Schema::create('laporan_warga', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('paket_id')->constrained('paket')->cascadeOnDelete();
            $table->string('jenis', 25);
            $table->string('status_lapangan', 25)->nullable();
            $table->string('kategori_ketidaksesuaian', 25)->nullable();
            $table->string('catatan', 300);
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->string('geohash', 12)->nullable();
            $table->timestampTz('waktu_server')->useCurrent();
            $table->jsonb('foto_json')->default(DB::raw("'[]'::jsonb"));
            $table->string('pelapor_fingerprint_hash', 64);
            $table->string('status_moderasi', 20);
            $table->text('alasan_moderasi')->nullable();
            $table->timestampTz('anonimisasi_pada');
            $table->timestampsTz();
        });

        DB::statement('ALTER TABLE laporan_warga ADD COLUMN geom_titik GEOMETRY(Point, 4326) NULL');
        PostgresCheckConstraint::addIn('laporan_warga', 'jenis', 'chk_laporan_warga_jenis', ['kondisi_lapangan', 'ketidaksesuaian', 'pertanyaan']);
        PostgresCheckConstraint::addIn('laporan_warga', 'status_lapangan', 'chk_laporan_warga_status_lapangan', ['belum_dikerjakan', 'berjalan', 'selesai', 'rusak_lagi']);
        PostgresCheckConstraint::addIn('laporan_warga', 'status_moderasi', 'chk_laporan_warga_status_moderasi', StatusModerasi::values());

        Schema::create('tanggapan_resmi', function (Blueprint $table): void {
            $table->id();
            $table->string('objek_tipe', 20);
            $table->unsignedBigInteger('objek_id');
            $table->foreignId('instansi_id')->constrained('instansi');
            $table->text('isi');
            $table->string('email_pengirim_hash', 64);
            $table->string('verifikasi', 20);
            $table->string('verify_token_hash', 64)->nullable();
            $table->foreignId('dokumen_id')->nullable()->constrained('dokumen')->nullOnDelete();
            $table->timestampTz('tanggal_tanggapan');
            $table->timestampsTz();
        });

        PostgresCheckConstraint::addIn('tanggapan_resmi', 'objek_tipe', 'chk_tanggapan_resmi_objek_tipe', ['paket', 'penyedia', 'instansi']);
        PostgresCheckConstraint::addIn('tanggapan_resmi', 'verifikasi', 'chk_tanggapan_resmi_verifikasi', ['domain', 'surat', 'belum']);

        Schema::create('langganan', function (Blueprint $table): void {
            $table->id();
            $table->string('user_hash', 64);
            $table->string('unsubscribe_token_hash', 64)->unique();
            $table->text('push_endpoint');
            $table->text('push_keys_encrypted');
            $table->jsonb('filter')->default(DB::raw("'{}'::jsonb"));
            $table->string('frekuensi', 15);
            $table->string('status', 15);
            $table->smallInteger('notif_sent_this_week')->default(0);
            $table->timestampTz('terakhir_kirim')->nullable();
            $table->smallInteger('failed_count')->default(0);
            $table->timestampsTz();
        });

        PostgresCheckConstraint::addIn('langganan', 'frekuensi', 'chk_langganan_frekuensi', ['harian', 'mingguan']);
        PostgresCheckConstraint::addIn('langganan', 'status', 'chk_langganan_status', ['aktif', 'berhenti', 'mati']);

        Schema::create('pengingat', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('langganan_id')->constrained('langganan')->cascadeOnDelete();
            $table->string('tipe', 25);
            $table->timestampTz('jadwal_kirim');
            $table->string('status', 15);
            $table->jsonb('payload');
            $table->string('payload_hash', 64)->unique();
            $table->smallInteger('percobaan')->default(0);
            $table->timestampsTz();
        });

        PostgresCheckConstraint::addIn('pengingat', 'tipe', 'chk_pengingat_tipe', ['ppid_tenggat', 'perubahan_data', 'proyek_baru', 'kalender']);
        PostgresCheckConstraint::addIn('pengingat', 'status', 'chk_pengingat_status', ['pending', 'terkirim', 'gagal', 'dibatalkan']);

        Schema::create('audit_log', function (Blueprint $table): void {
            $table->id();
            $table->string('aktor_tipe', 20);
            $table->string('aktor_id', 64);
            $table->string('aksi', 60);
            $table->string('objek_tipe', 30);
            $table->string('objek_id', 64);
            $table->jsonb('metadata');
            $table->timestampTz('waktu')->useCurrent();
            $table->string('hash_prev', 64);
            $table->string('hash_self', 64);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('audit_log');
        Schema::dropIfExists('pengingat');
        Schema::dropIfExists('langganan');
        Schema::dropIfExists('tanggapan_resmi');
        Schema::dropIfExists('laporan_warga');
        Schema::dropIfExists('hari_libur');
        Schema::dropIfExists('permintaan_informasi');
    }
};
