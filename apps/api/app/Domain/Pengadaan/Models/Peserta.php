<?php

declare(strict_types=1);

namespace App\Domain\Pengadaan\Models;

use App\Domain\Penyedia\Models\Penyedia;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Peserta extends Model
{
    protected $table = 'peserta';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'paket_id',
        'penyedia_id',
        'harga_penawaran',
        'harga_terkoreksi',
        'hasil_kualifikasi',
        'menang',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'harga_penawaran' => 'decimal:2',
            'harga_terkoreksi' => 'decimal:2',
            'menang' => 'boolean',
        ];
    }

    public function paket(): BelongsTo
    {
        return $this->belongsTo(Paket::class, 'paket_id');
    }

    public function penyedia(): BelongsTo
    {
        return $this->belongsTo(Penyedia::class, 'penyedia_id');
    }
}
