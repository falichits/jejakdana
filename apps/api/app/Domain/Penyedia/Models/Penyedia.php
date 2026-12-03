<?php

declare(strict_types=1);

namespace App\Domain\Penyedia\Models;

use App\Domain\Pengadaan\Models\Kontrak;
use App\Domain\Pengadaan\Models\Peserta;
use App\Domain\Shared\Traits\HasPublicId;
use App\Domain\Wilayah\Models\Wilayah;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Penyedia extends Model
{
    use HasPublicId;

    protected $table = 'penyedia';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'nama',
        'nama_normalized',
        'npwp_hmac',
        'bentuk_usaha',
        'alamat',
        'wilayah_id',
        'tanggal_berdiri',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tanggal_berdiri' => 'date',
        ];
    }

    public function wilayah(): BelongsTo
    {
        return $this->belongsTo(Wilayah::class, 'wilayah_id');
    }

    public function peserta(): HasMany
    {
        return $this->hasMany(Peserta::class, 'penyedia_id');
    }

    public function kontrak(): HasMany
    {
        return $this->hasMany(Kontrak::class, 'penyedia_id');
    }
}
