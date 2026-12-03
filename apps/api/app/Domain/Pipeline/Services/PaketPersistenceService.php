<?php

declare(strict_types=1);

namespace App\Domain\Pipeline\Services;

use App\Domain\Pengadaan\Models\Kontrak;
use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Pengadaan\Models\Peserta;
use App\Domain\Penyedia\Models\Penyedia;
use App\Domain\Pipeline\Models\PipelineSource;
use App\Domain\Pipeline\Models\Snapshot;
use App\Domain\Wilayah\Models\Instansi;
use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PaketPersistenceService
{
    /**
     * Raw PII field names that must never be persisted inside snapshot.payload.
     *
     * @var list<string>
     */
    private const FORBIDDEN_PII_PAYLOAD_KEYS = [
        'ppk',
        'ppk_nama',
        'penyedia_npwp',
        'npwp',
    ];

    /**
     * Tracked fields compared for structured snapshot diffs when hash_konten changes.
     *
     * @var list<string>
     */
    private const TRACKED_DIFF_FIELDS = [
        'pagu',
        'hps',
        'nilai_kontrak',
        'status',
        'jadwal_mulai',
        'jadwal_selesai',
        'metode',
        'nama',
        'penyedia_nama',
    ];

    /**
     * Persist a normalized procurement record idempotently and append a snapshot only on creation or content change.
     *
     * @param  array<string, mixed>  $normalized
     * @return array{paket: Paket, created: bool, snapshot_created: bool, diff: ?array<string, array{old: mixed, new: mixed}>}
     */
    public function upsertWithSnapshot(array $normalized, string $rawArchiveKey): array
    {
        return DB::transaction(function () use ($normalized, $rawArchiveKey): array {
            $now = CarbonImmutable::now('UTC');

            $instansi = $this->upsertInstansi($normalized);
            $penyedia = $this->upsertPenyedia($normalized);

            $existing = Paket::query()
                ->where('lpse_kode', $normalized['lpse_kode'])
                ->where('tahun', $normalized['tahun'])
                ->where('kode_paket', $normalized['kode_paket'])
                ->lockForUpdate()
                ->first();

            $paketAttributes = [
                'lpse_kode' => $normalized['lpse_kode'],
                'kode_paket' => $normalized['kode_paket'],
                'tahun' => $normalized['tahun'],
                'nama' => $normalized['nama'],
                'jenis' => $normalized['jenis'],
                'metode' => $normalized['metode'],
                'pagu' => $normalized['pagu'],
                'hps' => $normalized['hps'],
                'nilai_kontrak' => $normalized['nilai_kontrak'],
                'status' => $normalized['status'],
                'instansi_id' => $instansi->id,
                'sumber_dana_id' => $normalized['sumber_dana_id'],
                'satker' => $normalized['satker'],
                'ppk_inisial' => $normalized['ppk_inisial'],
                'lokasi_text' => $normalized['lokasi_text'],
                'wilayah_id' => $normalized['wilayah_id'],
                'presisi_lokasi' => $normalized['presisi_lokasi'],
                'jadwal_mulai' => $normalized['jadwal_mulai'],
                'jadwal_selesai' => $normalized['jadwal_selesai'],
                'provenance_label' => $normalized['provenance_label'],
                'sumber_url' => $normalized['sumber_url'],
                'terakhir_dilihat' => $now,
                'hash_konten' => $normalized['hash_konten'],
            ];

            $rawPayload = is_array($normalized['payload'] ?? null) ? $normalized['payload'] : $normalized;
            $snapshotPayload = $this->sanitizeSnapshotPayload($rawPayload);

            if ($existing === null) {
                $paket = Paket::create(array_merge($paketAttributes, [
                    'pertama_dilihat' => $now,
                ]));

                Snapshot::create([
                    'paket_id' => $paket->id,
                    'raw_archive_key' => $rawArchiveKey,
                    'hash_konten' => $normalized['hash_konten'],
                    'payload' => $snapshotPayload,
                    'diff' => null,
                    'changed_fields' => null,
                    'diambil_pada' => $now,
                ]);

                $this->syncWinnerAndInitialKontrak($paket, $penyedia, $normalized);

                return [
                    'paket' => $paket->fresh(),
                    'created' => true,
                    'snapshot_created' => true,
                    'diff' => null,
                ];
            }

            if ($existing->hash_konten === $normalized['hash_konten']) {
                $existing->terakhir_dilihat = $now;
                $existing->save();

                return [
                    'paket' => $existing->fresh(),
                    'created' => false,
                    'snapshot_created' => false,
                    'diff' => null,
                ];
            }

            [$diff, $changedFields] = $this->computeDiff($existing, $normalized);

            $existing->fill($paketAttributes);
            $existing->save();

            Snapshot::create([
                'paket_id' => $existing->id,
                'raw_archive_key' => $rawArchiveKey,
                'hash_konten' => $normalized['hash_konten'],
                'payload' => $snapshotPayload,
                'diff' => $diff !== [] ? $diff : null,
                'changed_fields' => $changedFields !== [] ? $changedFields : null,
                'diambil_pada' => $now,
            ]);

            $this->syncWinnerAndInitialKontrak($existing, $penyedia, $normalized);

            return [
                'paket' => $existing->fresh(),
                'created' => false,
                'snapshot_created' => true,
                'diff' => $diff !== [] ? $diff : null,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    private function upsertInstansi(array $normalized): Instansi
    {
        $existing = Instansi::query()
            ->where('nama_normalized', $normalized['instansi_nama_normalized'])
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $sourceWilayahId = PipelineSource::query()
            ->where('kode', $normalized['lpse_kode'])
            ->value('wilayah_id');

        return Instansi::create([
            'nama' => $normalized['instansi_nama'],
            'nama_normalized' => $normalized['instansi_nama_normalized'],
            'tipe' => $normalized['instansi_tipe'] ?? 'opd_kabkota',
            'wilayah_id' => $sourceWilayahId ?? $normalized['wilayah_id'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    private function upsertPenyedia(array $normalized): ?Penyedia
    {
        $nama = $normalized['penyedia_nama'] ?? null;
        $namaNormalized = $normalized['penyedia_nama_normalized'] ?? null;
        $npwpHmac = $normalized['penyedia_npwp_hmac'] ?? null;

        if (! is_string($nama) || $nama === '' || ! is_string($namaNormalized) || $namaNormalized === '') {
            return null;
        }

        if (is_string($npwpHmac) && $npwpHmac !== '') {
            $byHmac = Penyedia::query()->where('npwp_hmac', $npwpHmac)->first();
            if ($byHmac !== null) {
                return $byHmac;
            }

            try {
                $updated = DB::transaction(static function () use ($namaNormalized, $npwpHmac): ?Penyedia {
                    $withoutHmac = Penyedia::query()
                        ->where('nama_normalized', $namaNormalized)
                        ->whereNull('npwp_hmac')
                        ->lockForUpdate()
                        ->first();

                    if ($withoutHmac === null) {
                        return null;
                    }

                    $withoutHmac->npwp_hmac = $npwpHmac;
                    $withoutHmac->save();

                    return $withoutHmac;
                });

                if ($updated !== null) {
                    return $updated;
                }
            } catch (UniqueConstraintViolationException) {
                return Penyedia::query()->where('npwp_hmac', $npwpHmac)->firstOrFail();
            }

            $now = CarbonImmutable::now('UTC');
            DB::statement(
                'INSERT INTO penyedia (public_id, nama, nama_normalized, npwp_hmac, wilayah_id, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (npwp_hmac) DO NOTHING',
                [
                    (string) Str::uuid(),
                    $nama,
                    $namaNormalized,
                    $npwpHmac,
                    $normalized['wilayah_id'] ?? null,
                    $now,
                    $now,
                ]
            );

            return Penyedia::query()->where('npwp_hmac', $npwpHmac)->firstOrFail();
        }

        $byName = Penyedia::query()->where('nama_normalized', $namaNormalized)->first();
        if ($byName !== null) {
            return $byName;
        }

        return Penyedia::create([
            'nama' => $nama,
            'nama_normalized' => $namaNormalized,
            'npwp_hmac' => null,
            'wilayah_id' => $normalized['wilayah_id'] ?? null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    private function syncWinnerAndInitialKontrak(Paket $paket, ?Penyedia $penyedia, array $normalized): void
    {
        if ($penyedia === null) {
            Peserta::query()
                ->where('paket_id', $paket->id)
                ->where('menang', true)
                ->update(['menang' => false]);

            return;
        }

        Peserta::query()
            ->where('paket_id', $paket->id)
            ->where('penyedia_id', '!=', $penyedia->id)
            ->where('menang', true)
            ->update(['menang' => false]);

        Peserta::query()->updateOrCreate(
            [
                'paket_id' => $paket->id,
                'penyedia_id' => $penyedia->id,
            ],
            [
                'menang' => true,
            ]
        );

        $nilaiKontrak = $normalized['nilai_kontrak'] ?? null;
        if ($nilaiKontrak === null) {
            return;
        }

        $initialKontrak = Kontrak::query()
            ->where('paket_id', $paket->id)
            ->whereNull('addendum_dari')
            ->first();

        $kontrakValues = [
            'penyedia_id' => $penyedia->id,
            'nilai' => $nilaiKontrak,
            'tanggal_mulai' => $normalized['jadwal_mulai'] ?? null,
            'tanggal_selesai' => $normalized['jadwal_selesai'] ?? null,
            'provenance_label' => $normalized['provenance_label'],
        ];

        if ($initialKontrak === null) {
            Kontrak::create(array_merge($kontrakValues, [
                'paket_id' => $paket->id,
            ]));

            return;
        }

        $initialKontrak->fill($kontrakValues);
        $initialKontrak->save();
    }

    /**
     * @param  array<string, mixed>  $normalized
     * @return array{0: array<string, array{old: mixed, new: mixed}>, 1: list<string>}
     */
    private function computeDiff(Paket $existing, array $normalized): array
    {
        $latestSnapshot = Snapshot::query()
            ->where('paket_id', $existing->id)
            ->orderByDesc('id')
            ->first();

        if (is_array($latestSnapshot?->payload) && array_key_exists('penyedia_nama', $latestSnapshot->payload)) {
            $oldPenyediaNama = $latestSnapshot->payload['penyedia_nama'];
        } else {
            $oldPenyediaNama = Peserta::query()
                ->where('paket_id', $existing->id)
                ->where('menang', true)
                ->with('penyedia')
                ->first()
                ?->penyedia
                ?->nama;
        }

        $oldValues = [
            'pagu' => $existing->pagu !== null ? (string) $existing->pagu : null,
            'hps' => $existing->hps !== null ? (string) $existing->hps : null,
            'nilai_kontrak' => $existing->nilai_kontrak !== null ? (string) $existing->nilai_kontrak : null,
            'status' => $existing->status instanceof BackedEnum ? $existing->status->value : $existing->status,
            'jadwal_mulai' => $existing->jadwal_mulai?->format('Y-m-d'),
            'jadwal_selesai' => $existing->jadwal_selesai?->format('Y-m-d'),
            'metode' => $existing->metode instanceof BackedEnum ? $existing->metode->value : $existing->metode,
            'nama' => $existing->nama,
            'penyedia_nama' => $oldPenyediaNama,
        ];

        $diff = [];
        $changedFields = [];

        foreach (self::TRACKED_DIFF_FIELDS as $field) {
            $oldVal = $oldValues[$field] ?? null;
            $newVal = $normalized[$field] ?? null;

            if ($oldVal !== $newVal) {
                $diff[$field] = [
                    'old' => $oldVal,
                    'new' => $newVal,
                ];
                $changedFields[] = $field;
            }
        }

        return [$diff, $changedFields];
    }

    /**
     * Strip any raw PII keys from snapshot payloads as defense-in-depth before persistence.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function sanitizeSnapshotPayload(array $payload): array
    {
        $sanitized = [];

        foreach ($payload as $key => $value) {
            if (is_string($key) && in_array(mb_strtolower($key), self::FORBIDDEN_PII_PAYLOAD_KEYS, true)) {
                continue;
            }

            $sanitized[$key] = is_array($value) ? $this->sanitizeSnapshotPayload($value) : $value;
        }

        return $sanitized;
    }
}
