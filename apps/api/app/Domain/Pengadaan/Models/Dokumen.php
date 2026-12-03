<?php

declare(strict_types=1);

namespace App\Domain\Pengadaan\Models;

use App\Domain\Shared\Enums\ProvenanceLabel;
use App\Domain\Shared\Enums\StatusAksesDokumen;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Dokumen extends Model
{
    protected $table = 'dokumen';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'paket_id',
        'tipe',
        'judul',
        'url_asli',
        'object_key',
        'mime_type',
        'hash_sha256',
        'ukuran_bytes',
        'status_akses',
        'provenance_label',
        'diambil_pada',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ukuran_bytes' => 'integer',
            'status_akses' => StatusAksesDokumen::class,
            'provenance_label' => ProvenanceLabel::class,
            'diambil_pada' => 'immutable_datetime',
        ];
    }

    public function paket(): BelongsTo
    {
        return $this->belongsTo(Paket::class, 'paket_id');
    }
}
