<?php

declare(strict_types=1);

namespace App\Domain\Audit\Models;

use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    protected $table = 'audit_log';

    public $timestamps = false;

    /**
     * Include explicit timezone offset so Postgres timestamptz(0) writes and reads round-trip unambiguously.
     */
    protected $dateFormat = 'Y-m-d H:i:sP';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'aktor_tipe',
        'aktor_id',
        'aksi',
        'objek_tipe',
        'objek_id',
        'metadata',
        'waktu',
        'hash_prev',
        'hash_self',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'waktu' => 'immutable_datetime',
        ];
    }
}
