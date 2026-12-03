<?php

declare(strict_types=1);

namespace App\Domain\Anggaran\Models;

use App\Domain\Shared\Enums\LevelPembelanjaan;
use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Wilayah\Models\Instansi;
use App\Domain\Wilayah\Models\Wilayah;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Program extends Model
{
    protected $table = 'program';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'instansi_id',
        'wilayah_id',
        'tahun',
        'kode',
        'nama',
        'pagu',
        'realisasi',
        'sumber_dana_id',
        'level_pembelanjaan',
        'transfer_id',
        'is_transfer',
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
            'tahun' => 'integer',
            'pagu' => 'decimal:2',
            'realisasi' => 'decimal:2',
            'level_pembelanjaan' => LevelPembelanjaan::class,
            'is_transfer' => 'boolean',
            'provenance_label' => ProvenanceLabel::class,
            'diambil_pada' => 'immutable_datetime',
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

    public function transferSource(): BelongsTo
    {
        return $this->belongsTo(self::class, 'transfer_id');
    }

    public function kegiatan(): HasMany
    {
        return $this->hasMany(Kegiatan::class, 'program_id');
    }
}
