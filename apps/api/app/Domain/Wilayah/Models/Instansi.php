<?php

declare(strict_types=1);

namespace App\Domain\Wilayah\Models;

use App\Domain\Anggaran\Models\Program;
use App\Domain\Pengadaan\Models\Paket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Instansi extends Model
{
    protected $table = 'instansi';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'nama',
        'nama_normalized',
        'tipe',
        'wilayah_id',
        'kode_satker',
        'domain_email',
        'ppid_email',
        'ppid_url',
    ];

    public function wilayah(): BelongsTo
    {
        return $this->belongsTo(Wilayah::class, 'wilayah_id');
    }

    public function paket(): HasMany
    {
        return $this->hasMany(Paket::class, 'instansi_id');
    }

    public function programs(): HasMany
    {
        return $this->hasMany(Program::class, 'instansi_id');
    }
}
