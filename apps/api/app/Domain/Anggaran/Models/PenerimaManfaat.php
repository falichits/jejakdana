<?php

declare(strict_types=1);

namespace App\Domain\Anggaran\Models;

use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Wilayah\Models\Wilayah;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PenerimaManfaat extends Model
{
    protected $table = 'penerima_manfaat';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'kegiatan_id',
        'nama_penerima',
        'jenis_penerima',
        'jumlah_penerima',
        'nilai',
        'periode',
        'wilayah_id',
        'provenance_label',
        'sumber_url',
        'diambil_pada',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'jumlah_penerima' => 'integer',
            'nilai' => 'decimal:2',
            'provenance_label' => ProvenanceLabel::class,
            'diambil_pada' => 'immutable_datetime',
        ];
    }

    public function kegiatan(): BelongsTo
    {
        return $this->belongsTo(Kegiatan::class, 'kegiatan_id');
    }

    public function wilayah(): BelongsTo
    {
        return $this->belongsTo(Wilayah::class, 'wilayah_id');
    }
}
