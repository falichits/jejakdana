<?php

declare(strict_types=1);

namespace App\Domain\Temuan\Services;

use App\Domain\Pengadaan\Models\Paket;
use App\Domain\Temuan\Contracts\TemuanRuleInterface;
use App\Domain\Temuan\DTOs\TemuanResult;
use App\Domain\Temuan\Models\Temuan;
use App\Domain\Temuan\Rules\AddendumPerpanjanganRule;
use App\Domain\Temuan\Rules\BelanjaTanpaPaketRule;
use App\Domain\Temuan\Rules\DokumenTidakTersediaRule;
use App\Domain\Temuan\Rules\HargaDiAtasAcuanRule;
use App\Domain\Temuan\Rules\KontrakMendekatiPaguRule;
use App\Domain\Temuan\Rules\PaguNaikPascaPengumumanRule;
use App\Domain\Temuan\Rules\PenunjukanLangsungTinggiRule;
use App\Domain\Temuan\Rules\PenyediaBaruMenangBesarRule;
use App\Domain\Temuan\Rules\PenyediaBerulangRule;
use App\Domain\Temuan\Rules\TenggatTerlampauiRule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class TemuanEngine
{
    /**
     * @var list<TemuanRuleInterface>
     */
    private array $rules;

    /**
     * @param  iterable<TemuanRuleInterface>|null  $rules
     */
    public function __construct(?iterable $rules = null)
    {
        if ($rules === null) {
            $this->rules = [
                new TenggatTerlampauiRule,
                new KontrakMendekatiPaguRule,
                new HargaDiAtasAcuanRule,
                new PenyediaBerulangRule,
                new PenunjukanLangsungTinggiRule,
                new AddendumPerpanjanganRule,
                new PaguNaikPascaPengumumanRule,
                new DokumenTidakTersediaRule,
                new BelanjaTanpaPaketRule,
                new PenyediaBaruMenangBesarRule,
            ];

            return;
        }

        $validated = [];
        foreach ($rules as $rule) {
            if (! $rule instanceof TemuanRuleInterface) {
                throw new InvalidArgumentException('Every findings rule must implement TemuanRuleInterface.');
            }
            $validated[] = $rule;
        }

        $this->rules = $validated;
    }

    /**
     * Evaluate all registered deterministic rules for a single package idempotently.
     *
     * @return list<Temuan>
     */
    public function evaluatePaket(Paket $paket): array
    {
        return $this->evaluatePaketInternal($paket)['active'];
    }

    /**
     * Evaluate all packages (optionally filtered by BPS wilayah prefix) in deterministic ID order.
     *
     * @return array{
     *     versi_algoritma: string,
     *     paket_evaluated: int,
     *     findings_active: int,
     *     findings_deactivated: int,
     *     by_jenis: array<string, int>
     * }
     */
    public function evaluateAll(?string $lpsePrefix = null, ?string $wilayahPrefix = null): array
    {
        $version = $this->findingsVersion();
        $paketEvaluated = 0;
        $findingsActive = 0;
        $findingsDeactivated = 0;
        $byJenis = [];

        $query = Paket::query()->select('paket.*');
        if ($lpsePrefix !== null && $lpsePrefix !== '') {
            $query->where('paket.lpse_kode', 'like', $lpsePrefix.'%');
        }
        if ($wilayahPrefix !== null && $wilayahPrefix !== '') {
            $query->join('wilayah as w_filter', 'w_filter.id', '=', 'paket.wilayah_id')
                ->where('w_filter.kode_bps', 'like', $wilayahPrefix.'%');
        }

        $query
            ->chunkById(200, function ($pakets) use (&$paketEvaluated, &$findingsActive, &$findingsDeactivated, &$byJenis): void {
                foreach ($pakets as $paket) {
                    $paketEvaluated++;
                    $outcome = $this->evaluatePaketInternal($paket);
                    $findingsDeactivated += $outcome['deactivated'];

                    foreach ($outcome['active'] as $temuan) {
                        $findingsActive++;
                        $jenisKey = $temuan->jenis->value;
                        $byJenis[$jenisKey] = ($byJenis[$jenisKey] ?? 0) + 1;
                    }
                }
            }, 'paket.id', 'id');

        ksort($byJenis);

        return [
            'versi_algoritma' => $version,
            'paket_evaluated' => $paketEvaluated,
            'findings_active' => $findingsActive,
            'findings_deactivated' => $findingsDeactivated,
            'by_jenis' => $byJenis,
        ];
    }

    /**
     * @return array{active: list<Temuan>, deactivated: int}
     */
    private function evaluatePaketInternal(Paket $paket): array
    {
        $version = $this->findingsVersion();
        $now = CarbonImmutable::now('UTC');

        /** @var list<string> $evaluatedJenisValues */
        $evaluatedJenisValues = [];
        /** @var list<TemuanResult> $results */
        $results = [];
        foreach ($this->rules as $rule) {
            $evaluatedJenisValues[] = $rule->jenis()->value;
            $result = $rule->evaluate($paket);
            if ($result !== null) {
                $results[] = $result;
            }
        }
        $evaluatedJenisValues = array_values(array_unique($evaluatedJenisValues));

        return DB::transaction(static function () use ($paket, $version, $now, $evaluatedJenisValues, $results): array {
            $persisted = [];
            $triggeredJenisValues = [];

            foreach ($results as $result) {
                $jenisValue = $result->jenis->value;
                $triggeredJenisValues[] = $jenisValue;

                $persisted[] = Temuan::query()->updateOrCreate(
                    [
                        'paket_id' => $paket->id,
                        'jenis' => $jenisValue,
                        'versi_algoritma' => $version,
                    ],
                    [
                        'tingkat' => $result->tingkat->value,
                        'judul_netral' => $result->judulNetral,
                        'detail' => $result->detail,
                        'is_active' => true,
                        'dihitung_pada' => $now,
                    ]
                );
            }

            $deactivatedCount = 0;
            if ($evaluatedJenisValues !== []) {
                $deactivateQuery = Temuan::query()
                    ->where('paket_id', $paket->id)
                    ->where('versi_algoritma', $version)
                    ->where('is_active', true)
                    ->whereIn('jenis', $evaluatedJenisValues);

                if ($triggeredJenisValues !== []) {
                    $deactivateQuery->whereNotIn('jenis', $triggeredJenisValues);
                }

                $deactivatedCount = $deactivateQuery->update([
                    'is_active' => false,
                    'dihitung_pada' => $now,
                ]);
            }

            return [
                'active' => $persisted,
                'deactivated' => $deactivatedCount,
            ];
        });
    }

    private function findingsVersion(): string
    {
        return trim((string) config('jejakdana.findings_version')) ?: 'v1.0';
    }
}
