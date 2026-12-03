<?php

declare(strict_types=1);

namespace App\Domain\Anggaran\Models;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\JenisKegiatan;
use App\Domain\Shared\Enums\ProvenanceLabel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Kegiatan extends Model
{
    protected $table = 'kegiatan';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'program_id',
        'kode',
        'nama',
        'pagu',
        'realisasi',
        'jenis',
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
            'pagu' => 'decimal:2',
            'realisasi' => 'decimal:2',
            'jenis' => JenisKegiatan::class,
            'provenance_label' => ProvenanceLabel::class,
            'diambil_pada' => 'immutable_datetime',
        ];
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'program_id');
    }

    public function penerimaManfaat(): HasMany
    {
        return $this->hasMany(PenerimaManfaat::class, 'kegiatan_id');
    }

    public function paket(): HasMany
    {
        return $this->hasMany(Paket::class, 'kegiatan_id');
    }
}
