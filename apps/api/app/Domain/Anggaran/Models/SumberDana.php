<?php

declare(strict_types=1);

namespace App\Domain\Anggaran\Models;

use App\Domain\Pengadaan\Models\Paket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SumberDana extends Model
{
    protected $table = 'sumber_dana';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'kode',
        'nama',
        'tipe',
    ];

    public function programs(): HasMany
    {
        return $this->hasMany(Program::class, 'sumber_dana_id');
    }

    public function paket(): HasMany
    {
        return $this->hasMany(Paket::class, 'sumber_dana_id');
    }
}
