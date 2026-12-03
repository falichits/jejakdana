<?php

declare(strict_types=1);

namespace App\Domain\Audit\Services;

use App\Domain\Audit\Models\AuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AuditLogger
{
    private const ADVISORY_LOCK_KEY = 982451653;

    /**
     * Append a tamper-evident entry to the audit_log hash chain under a transaction-scoped advisory lock.
     *
     * @param  array<string, mixed>|list<mixed>  $metadata
     */
    public function record(
        string $aktorTipe,
        string $aktorId,
        string $aksi,
        string $objekTipe,
        string $objekId,
        array $metadata = []
    ): AuditLog {
        return DB::transaction(function () use ($aktorTipe, $aktorId, $aksi, $objekTipe, $objekId, $metadata): AuditLog {
            DB::selectOne('SELECT pg_advisory_xact_lock('.self::ADVISORY_LOCK_KEY.')');

            $latestHash = AuditLog::query()
                ->orderByDesc('id')
                ->value('hash_self');

            $hashPrev = $latestHash !== null ? (string) $latestHash : $this->genesisHash();

            // Postgres stores audit_log.waktu as timestamptz(0), so truncate subseconds before hashing.
            $waktu = CarbonImmutable::now('UTC')->startOfSecond();
            $canonicalMetadata = $this->canonicalizeValue($metadata);
            $hashSelf = $this->computeHash(
                $hashPrev,
                $aktorTipe,
                $aktorId,
                $aksi,
                $objekTipe,
                $objekId,
                $canonicalMetadata,
                $waktu,
            );

            return AuditLog::create([
                'aktor_tipe' => $aktorTipe,
                'aktor_id' => $aktorId,
                'aksi' => $aksi,
                'objek_tipe' => $objekTipe,
                'objek_id' => $objekId,
                'metadata' => $canonicalMetadata,
                'waktu' => $waktu,
                'hash_prev' => $hashPrev,
                'hash_self' => $hashSelf,
            ]);
        });
    }

    /**
     * Walk the entire audit_log table in ascending ID order and verify every link and content hash.
     *
     * @return array{valid: bool, checked: int, broken_id: ?int, reason: ?string}
     */
    public function verifyChain(): array
    {
        $expectedPrev = $this->genesisHash();
        $checked = 0;

        foreach (AuditLog::query()->lazyById(500) as $row) {
            if (! hash_equals($expectedPrev, (string) $row->hash_prev)) {
                return [
                    'valid' => false,
                    'checked' => $checked,
                    'broken_id' => (int) $row->id,
                    'reason' => 'hash_prev mismatch',
                ];
            }

            if (! $row->waktu instanceof CarbonImmutable) {
                return [
                    'valid' => false,
                    'checked' => $checked,
                    'broken_id' => (int) $row->id,
                    'reason' => 'invalid waktu timestamp',
                ];
            }

            $recomputedSelf = $this->computeHash(
                (string) $row->hash_prev,
                (string) $row->aktor_tipe,
                (string) $row->aktor_id,
                (string) $row->aksi,
                (string) $row->objek_tipe,
                (string) $row->objek_id,
                $row->metadata,
                $row->waktu,
            );

            if (! hash_equals($recomputedSelf, (string) $row->hash_self)) {
                return [
                    'valid' => false,
                    'checked' => $checked,
                    'broken_id' => (int) $row->id,
                    'reason' => 'hash_self mismatch',
                ];
            }

            $expectedPrev = (string) $row->hash_self;
            $checked++;
        }

        return [
            'valid' => true,
            'checked' => $checked,
            'broken_id' => null,
            'reason' => null,
        ];
    }

    private function genesisHash(): string
    {
        return str_repeat('0', 64);
    }

    private function computeHash(
        string $hashPrev,
        string $aktorTipe,
        string $aktorId,
        string $aksi,
        string $objekTipe,
        string $objekId,
        mixed $metadata,
        CarbonImmutable $waktu,
    ): string {
        $canonicalJson = $this->canonicalJson($metadata);
        $waktuUtc = $waktu->setTimezone('UTC')->format('Y-m-d\TH:i:s.u\Z');

        $payload = implode('|', [
            $hashPrev,
            $aktorTipe,
            $aktorId,
            $aksi,
            $objekTipe,
            $objekId,
            $canonicalJson,
            $waktuUtc,
        ]);

        return hash('sha256', $payload);
    }

    private function canonicalJson(mixed $metadata): string
    {
        return json_encode(
            $this->canonicalizeValue($metadata),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Recursively sort associative array keys so Postgres jsonb key reordering never alters hashes.
     */
    private function canonicalizeValue(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if ($value === [] || array_is_list($value)) {
            return array_map($this->canonicalizeValue(...), $value);
        }

        $sorted = [];
        foreach ($value as $key => $item) {
            $sorted[$key] = $this->canonicalizeValue($item);
        }
        ksort($sorted, SORT_STRING);

        return $sorted;
    }
}
