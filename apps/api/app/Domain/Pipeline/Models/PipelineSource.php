<?php

declare(strict_types=1);

namespace App\Domain\Pipeline\Models;

use App\Domain\Shared\Enums\StatusSumberPipeline;
use App\Domain\Wilayah\Models\Wilayah;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PipelineSource extends Model
{
    protected $table = 'pipeline_sources';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'kode',
        'nama',
        'base_url',
        'wilayah_id',
        'robots_allowed',
        'robots_checked_at',
        'status',
        'consecutive_failures',
        'circuit_open_until',
        'last_success_at',
        'catatan_batasan',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'robots_allowed' => 'boolean',
            'robots_checked_at' => 'immutable_datetime',
            'status' => StatusSumberPipeline::class,
            'consecutive_failures' => 'integer',
            'circuit_open_until' => 'immutable_datetime',
            'last_success_at' => 'immutable_datetime',
        ];
    }

    public function wilayah(): BelongsTo
    {
        return $this->belongsTo(Wilayah::class, 'wilayah_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(PipelineRun::class, 'source_id');
    }
}
