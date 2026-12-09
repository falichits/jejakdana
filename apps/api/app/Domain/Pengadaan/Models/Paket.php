<?php

declare(strict_types=1);

namespace App\Domain\Pengadaan\Models;

use App\Domain\Anggaran\Models\Kegiatan;
use App\Domain\Anggaran\Models\SumberDana;
use App\Domain\Pipeline\Models\Snapshot;
use App\Domain\Shared\Enums\JenisPaket;
use App\Domain\Shared\Enums\MetodePengadaan;
use App\Domain\Shared\Enums\PresisiLokasi;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusPaket;
use App\Domain\Shared\Traits\HasPublicId;
use App\Domain\Temuan\Models\Temuan;
use App\Domain\Wilayah\Models\Instansi;
use App\Domain\Wilayah\Models\Wilayah;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Paket extends Model
{
    use HasPublicId;

    protected $table = 'paket';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'lpse_kode',
        'kode_paket',
        'kode_rup',
        'tahun',
        'nama',
        'jenis',
        'metode',
        'pagu',
        'hps',
        'nilai_kontrak',
        'status',
        'instansi_id',
        'kegiatan_id',
        'sumber_dana_id',
        'satker',
        'ppk_inisial',
        'lokasi_text',
        'wilayah_id',
        'presisi_lokasi',
        'jadwal_mulai',
        'jadwal_selesai',
        'provenance_label',
        'sumber_url',
        'metadata_spse',
        'pertama_dilihat',
        'terakhir_dilihat',
        'hash_konten',
        'metadata_spse',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tahun' => 'integer',
            'jenis' => JenisPaket::class,
            'metode' => MetodePengadaan::class,
            'pagu' => 'decimal:2',
            'hps' => 'decimal:2',
            'nilai_kontrak' => 'decimal:2',
            'status' => StatusPaket::class,
            'presisi_lokasi' => PresisiLokasi::class,
            'jadwal_mulai' => 'date',
            'jadwal_selesai' => 'date',
            'provenance_label' => ProvenanceLabel::class,
            'metadata_spse' => 'array',
            'pertama_dilihat' => 'immutable_datetime',
            'terakhir_dilihat' => 'immutable_datetime',
            'metadata_spse' => 'array',
        ];
    }

    public function instansi(): BelongsTo
    {
        return $this->belongsTo(Instansi::class, 'instansi_id');
    }

    public function wilayah(): BelongsTo
    {
        return $this->belongsTo(Wilayah::class, 'wilayah_id');
    }

    public function sumberDana(): BelongsTo
    {
        return $this->belongsTo(SumberDana::class, 'sumber_dana_id');
    }

    public function kegiatan(): BelongsTo
    {
        return $this->belongsTo(Kegiatan::class, 'kegiatan_id');
    }

    public function peserta(): HasMany
    {
        return $this->hasMany(Peserta::class, 'paket_id');
    }

    public function jadwalTahap(): HasMany
    {
        return $this->hasMany(JadwalTahap::class, 'paket_id');
    }

    public function kontrak(): HasMany
    {
        return $this->hasMany(Kontrak::class, 'paket_id');
    }

    public function dokumen(): HasMany
    {
        return $this->hasMany(Dokumen::class, 'paket_id');
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(Snapshot::class, 'paket_id');
    }

    public function temuan(): HasMany
    {
        return $this->hasMany(Temuan::class, 'paket_id');
    }
}
