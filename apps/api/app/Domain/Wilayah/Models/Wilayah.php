<?php

declare(strict_types=1);

namespace App\Domain\Wilayah\Models;

use App\Domain\Anggaran\Models\Program;
use App\Domain\Pengadaan\Models\Paket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Wilayah extends Model
{
    protected $table = 'wilayah';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'kode_bps',
        'nama',
        'tipe',
        'parent_id',
        'populasi',
        'kemiskinan_pct',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'populasi' => 'integer',
            'kemiskinan_pct' => 'decimal:2',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function paket(): HasMany
    {
        return $this->hasMany(Paket::class, 'wilayah_id');
    }

    public function instansi(): HasMany
    {
        return $this->hasMany(Instansi::class, 'wilayah_id');
    }

    public function programs(): HasMany
    {
        return $this->hasMany(Program::class, 'wilayah_id');
    }
}
