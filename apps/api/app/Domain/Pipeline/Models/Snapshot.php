<?php

declare(strict_types=1);

namespace App\Domain\Pipeline\Models;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Casts\PostgresTextArray;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Snapshot extends Model
{
    protected $table = 'snapshot';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'paket_id',
        'raw_archive_key',
        'hash_konten',
        'payload',
        'diff',
        'changed_fields',
        'diambil_pada',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'diff' => 'array',
            'changed_fields' => PostgresTextArray::class,
            'diambil_pada' => 'immutable_datetime',
        ];
    }

    public function paket(): BelongsTo
    {
        return $this->belongsTo(Paket::class, 'paket_id');
    }
}
