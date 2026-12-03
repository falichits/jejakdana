<?php

declare(strict_types=1);

namespace App\Domain\Pengadaan\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JadwalTahap extends Model
{
    protected $table = 'jadwal_tahap';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'paket_id',
        'urutan',
        'tahap',
        'mulai',
        'selesai',
        'perubahan_count',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'urutan' => 'integer',
            'mulai' => 'immutable_datetime',
            'selesai' => 'immutable_datetime',
            'perubahan_count' => 'integer',
        ];
    }

    public function paket(): BelongsTo
    {
        return $this->belongsTo(Paket::class, 'paket_id');
    }
}
