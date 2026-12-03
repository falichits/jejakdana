<?php

declare(strict_types=1);

namespace App\Domain\Pipeline\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PipelineRun extends Model
{
    protected $table = 'pipeline_runs';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'source_id',
        'stage',
        'status',
        'fetched_count',
        'parsed_count',
        'changed_count',
        'error_summary',
        'started_at',
        'finished_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fetched_count' => 'integer',
            'parsed_count' => 'integer',
            'changed_count' => 'integer',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(PipelineSource::class, 'source_id');
    }
}
