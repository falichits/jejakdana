<?php

declare(strict_types=1);

namespace App\Domain\Pengadaan\Models;

use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Shared\Enums\ProvenanceLabel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Kontrak extends Model
{
    protected $table = 'kontrak';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'paket_id',
        'penyedia_id',
        'nomor',
        'nilai',
        'tanggal_ttd',
        'tanggal_mulai',
        'tanggal_selesai',
        'addendum_dari',
        'alasan_addendum',
        'sumber_dokumen_id',
        'provenance_label',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'nilai' => 'decimal:2',
            'tanggal_ttd' => 'date',
            'tanggal_mulai' => 'date',
            'tanggal_selesai' => 'date',
            'provenance_label' => ProvenanceLabel::class,
        ];
    }

    public function paket(): BelongsTo
    {
        return $this->belongsTo(Paket::class, 'paket_id');
    }

    public function penyedia(): BelongsTo
    {
        return $this->belongsTo(Penyedia::class, 'penyedia_id');
    }

    public function addendumDari(): BelongsTo
    {
        return $this->belongsTo(self::class, 'addendum_dari');
    }

    public function addenda(): HasMany
    {
        return $this->hasMany(self::class, 'addendum_dari');
    }

    public function pembayaran(): HasMany
    {
        return $this->hasMany(Pembayaran::class, 'kontrak_id');
    }

    public function sumberDokumen(): BelongsTo
    {
        return $this->belongsTo(Dokumen::class, 'sumber_dokumen_id');
    }
}
