<?php

declare(strict_types=1);

namespace App\Domain\Pengadaan\Models;

use App\Domain\Shared\Enums\ProvenanceLabel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Pembayaran extends Model
{
    protected $table = 'pembayaran';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'kontrak_id',
        'termin',
        'tanggal',
        'nilai',
        'progres_fisik_pct',
        'sumber_dokumen_id',
        'provenance_label',
        'status_verifikasi',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tanggal' => 'date',
            'nilai' => 'decimal:2',
            'progres_fisik_pct' => 'decimal:2',
            'provenance_label' => ProvenanceLabel::class,
        ];
    }

    public function kontrak(): BelongsTo
    {
        return $this->belongsTo(Kontrak::class, 'kontrak_id');
    }

    public function sumberDokumen(): BelongsTo
    {
        return $this->belongsTo(Dokumen::class, 'sumber_dokumen_id');
    }
}
