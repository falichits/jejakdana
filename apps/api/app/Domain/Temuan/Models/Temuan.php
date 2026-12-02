<?php

declare(strict_types=1);

namespace App\Domain\Temuan\Models;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Shared\Enums\JenisTemuan;
use App\Domain\Shared\Enums\TingkatTemuan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Temuan extends Model
{
    protected $table = 'temuan';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'paket_id',
        'jenis',
        'tingkat',
        'judul_netral',
        'detail',
        'versi_algoritma',
        'is_active',
        'dihitung_pada',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'jenis' => JenisTemuan::class,
            'tingkat' => TingkatTemuan::class,
            'detail' => 'array',
            'is_active' => 'boolean',
            'dihitung_pada' => 'immutable_datetime',
        ];
    }

    public function paket(): BelongsTo
    {
        return $this->belongsTo(Paket::class, 'paket_id');
    }
}
