<?php

declare(strict_types=1);

namespace App\Domain\Partisipasi\Models;

use App\Domain\Pengadaan\Models\Dokumen;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\StatusPpid;
use App\Domain\Shared\Traits\HasPublicId;
use App\Domain\Wilayah\Models\Instansi;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PermintaanInformasi extends Model
{
    use HasPublicId;

    protected $table = 'permintaan_informasi';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'paket_id',
        'instansi_id',
        'dokumen_diminta',
        'isi_permintaan',
        'token_hash',
        'tanggal_kirim',
        'tenggat_awal',
        'tenggat_perpanjangan',
        'status',
        'pdf_object_key',
        'keberatan_pdf_key',
        'jawaban_dokumen_id',
        'hash_bukti',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'dokumen_diminta' => 'array',
            'tanggal_kirim' => 'date',
            'tenggat_awal' => 'date',
            'tenggat_perpanjangan' => 'date',
            'status' => StatusPpid::class,
        ];
    }

    public function paket(): BelongsTo
    {
        return $this->belongsTo(Paket::class, 'paket_id');
    }

    public function instansi(): BelongsTo
    {
        return $this->belongsTo(Instansi::class, 'instansi_id');
    }

    public function jawabanDokumen(): BelongsTo
    {
        return $this->belongsTo(Dokumen::class, 'jawaban_dokumen_id');
    }
}
