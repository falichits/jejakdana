<?php

declare(strict_types=1);

namespace App\Domain\Wilayah\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CoverageRegistry extends Model
{
    protected $table = 'coverage_registry';

    protected $fillable = [
        'wilayah_id',
        'tahun',
        'jenis_data',
        'total_available',
        'total_expected',
        'coverage_pct',
        'status',
        'sumber_url',
        'diambil_pada',
        'catatan_batasan',
    ];

    protected function casts(): array
    {
        return [
            'tahun' => 'integer',
            'total_available' => 'integer',
            'total_expected' => 'integer',
            'coverage_pct' => 'decimal:2',
            'diambil_pada' => 'datetime',
        ];
    }

    public function wilayah(): BelongsTo
    {
        return $this->belongsTo(Wilayah::class);
    }
}
