<?php

declare(strict_types=1);

namespace App\Domain\Partisipasi\Models;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\StatusModerasi;
use App\Domain\Shared\Traits\HasPublicId;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LaporanWarga extends Model
{
    use HasPublicId;

    protected $table = 'laporan_warga';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'paket_id',
        'jenis',
        'status_lapangan',
        'kategori_ketidaksesuaian',
        'catatan',
        'lat',
        'lng',
        'geohash',
        'waktu_server',
        'foto_json',
        'pelapor_fingerprint_hash',
        'status_moderasi',
        'alasan_moderasi',
        'anonimisasi_pada',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'lat' => 'decimal:7',
            'lng' => 'decimal:7',
            'waktu_server' => 'immutable_datetime',
            'foto_json' => 'array',
            'status_moderasi' => StatusModerasi::class,
            'anonimisasi_pada' => 'immutable_datetime',
        ];
    }

    public function paket(): BelongsTo
    {
        return $this->belongsTo(Paket::class, 'paket_id');
    }
}
