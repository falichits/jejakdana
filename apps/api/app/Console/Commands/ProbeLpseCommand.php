<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Pipeline\Contracts\DnsResolverInterface;
use App\Domain\Pipeline\Models\PipelineSource;
use App\Domain\Pipeline\Services\RobotsChecker;
use App\Domain\Pipeline\Services\SafeHttpClient;
use App\Domain\Shared\Enums\StatusSumberPipeline;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

class ProbeLpseCommand extends Command
{
    protected $signature = 'jejakdana:probe-lpse {--output= : Override output Markdown path (defaults to base_path(\'../../docs/DATA-SOURCES.md\'))}';

    protected $description = 'Probe seeded LPSE portals for robots.txt and public accessibility and write DATA-SOURCES.md';

    /**
     * @var list<string>
     */
    private const BOT_BLOCK_PATTERNS = [
        'cloudflare',
        'cf-chl',
        'cf-mitigated',
        'just a moment',
        'attention required',
        'g-recaptcha',
        'hcaptcha',
        'turnstile',
        'captcha',
        'incapsula',
        'ddos-guard',
        'mod_security',
        'access denied',
    ];

    public function handle(
        SafeHttpClient $httpClient,
        RobotsChecker $robotsChecker,
        DnsResolverInterface $dnsResolver,
    ): int {
        $sources = PipelineSource::query()
            ->orderBy('id')
            ->get();

        if ($sources->isEmpty()) {
            $this->error('No pipeline_sources found. Run php artisan db:seed --class=PipelineSourceSeeder first.');

            return self::FAILURE;
        }

        $probedAt = CarbonImmutable::now('Asia/Jakarta');
        $results = [];

        foreach ($sources as $source) {
            $this->line(sprintf('Probing [%s] %s ...', $source->kode, $source->base_url));
            $results[] = $this->probeSource($source, $httpClient, $robotsChecker, $dnsResolver, $probedAt);
        }

        $outputOption = $this->option('output');
        $outputPath = is_string($outputOption) && trim($outputOption) !== ''
            ? trim($outputOption)
            : base_path('../../docs/DATA-SOURCES.md');

        $markdown = $this->renderMarkdown($results, $probedAt);

        File::ensureDirectoryExists(dirname($outputPath));
        File::put($outputPath, $markdown);

        $this->info(sprintf('[OK] Probed %d LPSE sources and wrote %s', count($results), $outputPath));

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function probeSource(
        PipelineSource $source,
        SafeHttpClient $httpClient,
        RobotsChecker $robotsChecker,
        DnsResolverInterface $dnsResolver,
        CarbonImmutable $probedAt,
    ): array {
        $baseUrl = rtrim($source->base_url, '/');
        $host = strtolower((string) (parse_url($baseUrl, PHP_URL_HOST) ?? ''));
        $resolvedIps = $host !== '' ? $dnsResolver->resolve($host) : [];
        $robotsUrl = "{$baseUrl}/robots.txt";
        $lelangUrl = "{$baseUrl}/eproc4/lelang";

        $robotsHttpStatus = null;
        $robotsSummary = 'Not checked';
        $robotsBody = '';
        $robotsExcerpt = null;
        $robotsAllowed = false;
        $robotsNetworkError = null;
        $botSignal = null;

        try {
            $robotsResp = $httpClient->get($robotsUrl, $source->kode);
            $robotsHttpStatus = $robotsResp['status'];
            $fetchedBody = $robotsResp['body'];
            $botSignal = $this->detectBotProtection($robotsHttpStatus, $fetchedBody);

            if ($robotsHttpStatus >= 200 && $robotsHttpStatus < 300) {
                if ($this->looksLikeHtml($fetchedBody)) {
                    $robotsSummary = "HTTP {$robotsHttpStatus} (HTML response instead of robots.txt)";
                    $robotsAllowed = $botSignal === null;
                } else {
                    $robotsBody = $fetchedBody;
                    $robotsAllowed = $robotsChecker->isAllowed($lelangUrl, $robotsBody);
                    $robotsSummary = $robotsAllowed
                        ? "HTTP {$robotsHttpStatus} (Allowed for /eproc4/lelang)"
                        : "HTTP {$robotsHttpStatus} (Disallowed for /eproc4/lelang)";
                    $robotsExcerpt = $this->summarizeRobotsBody($robotsBody);
                }
            } elseif (in_array($robotsHttpStatus, [404, 410], true)) {
                $robotsAllowed = true;
                $robotsSummary = "HTTP {$robotsHttpStatus} (No robots.txt; crawl permitted per RFC 9309)";
            } elseif (in_array($robotsHttpStatus, [403, 429], true)) {
                $robotsAllowed = false;
                $robotsSummary = "HTTP {$robotsHttpStatus} (Blocked / rate-limited on /robots.txt)";
                $botSignal ??= "HTTP {$robotsHttpStatus} on /robots.txt";
            } else {
                $robotsAllowed = false;
                $robotsSummary = "HTTP {$robotsHttpStatus} (Server error on /robots.txt; assume disallow per RFC 9309)";
            }
        } catch (Throwable $e) {
            $robotsNetworkError = $this->truncate($e->getMessage(), 220);
            $robotsSummary = 'Connection/Request error: '.$robotsNetworkError;
            $robotsAllowed = false;
        }

        $pageProbeUrl = $lelangUrl;
        $pageHttpStatus = null;
        $pageFinalUrl = null;
        $pageContentType = null;
        $pageBytes = null;
        $pageError = null;
        $spseDetected = false;

        if ($robotsAllowed && $botSignal === null) {
            $candidates = [$lelangUrl, "{$baseUrl}/eproc4", "{$baseUrl}/"];

            foreach ($candidates as $candidateUrl) {
                if ($candidateUrl !== $lelangUrl && ! $robotsChecker->isAllowed($candidateUrl, $robotsBody)) {
                    continue;
                }

                $pageProbeUrl = $candidateUrl;
                try {
                    $pageResp = $httpClient->get($candidateUrl, $source->kode);
                    $pageHttpStatus = $pageResp['status'];
                    $pageFinalUrl = $pageResp['final_url'];
                    $pageContentType = $pageResp['content_type'];
                    $pageBytes = strlen($pageResp['body']);
                    $botSignal ??= $this->detectBotProtection($pageHttpStatus, $pageResp['body']);
                    $spseDetected = $this->detectSpseContent($pageResp['body']);

                    if ($pageHttpStatus === 404 && $candidateUrl !== "{$baseUrl}/") {
                        continue;
                    }

                    break;
                } catch (Throwable $e) {
                    $pageError = $this->truncate($e->getMessage(), 220);
                    break;
                }
            }
        }

        [$status, $recommendation, $catatan] = $this->classifyOutcome(
            $robotsAllowed,
            $robotsHttpStatus,
            $robotsNetworkError,
            $pageProbeUrl,
            $pageHttpStatus,
            $pageError,
            $botSignal,
            $spseDetected,
        );

        $source->robots_allowed = $robotsAllowed;
        $source->robots_checked_at = $probedAt;
        $source->status = $status;
        $source->catatan_batasan = $catatan;
        if ($status === StatusSumberPipeline::Aktif) {
            $source->consecutive_failures = 0;
            $source->circuit_open_until = null;
            $source->last_success_at = $probedAt;
        }
        $source->save();

        return [
            'kode' => $source->kode,
            'nama' => $source->nama,
            'base_url' => $baseUrl,
            'resolved_ips' => $resolvedIps,
            'robots_url' => $robotsUrl,
            'robots_http_status' => $robotsHttpStatus,
            'robots_summary' => $robotsSummary,
            'robots_excerpt' => $robotsExcerpt,
            'robots_allowed' => $robotsAllowed,
            'page_probe_url' => $pageProbeUrl,
            'page_http_status' => $pageHttpStatus,
            'page_final_url' => $pageFinalUrl,
            'page_content_type' => $pageContentType,
            'page_bytes' => $pageBytes,
            'page_error' => $pageError,
            'bot_signal' => $botSignal,
            'spse_detected' => $spseDetected,
            'status' => $status,
            'recommendation' => $recommendation,
            'catatan_batasan' => $catatan,
        ];
    }

    /**
     * @return array{0: StatusSumberPipeline, 1: string, 2: string}
     */
    private function classifyOutcome(
        bool $robotsAllowed,
        ?int $robotsHttpStatus,
        ?string $robotsNetworkError,
        string $pageProbeUrl,
        ?int $pageHttpStatus,
        ?string $pageError,
        ?string $botSignal,
        bool $spseDetected,
    ): array {
        if ($botSignal !== null) {
            return [
                StatusSumberPipeline::DiblokirBot,
                'Use backup city or manual_csv fallback (do NOT bypass bot/CAPTCHA protection)',
                sprintf('Bot/WAF/CAPTCHA signal detected (%s). Ethical crawler halted; use manual_csv fallback.', $botSignal),
            ];
        }

        if ($robotsNetworkError !== null || $pageError !== null) {
            $reason = $robotsNetworkError ?? $pageError ?? 'unknown network error';

            return [
                StatusSumberPipeline::ErrorSementara,
                'Retry later or use manual_csv fallback for offline/unreachable portal',
                sprintf('Network/DNS/TLS error probing portal: %s', $reason),
            ];
        }

        if (! $robotsAllowed) {
            if ($robotsHttpStatus !== null && $robotsHttpStatus >= 500) {
                return [
                    StatusSumberPipeline::ErrorSementara,
                    'Retry after server recovery or use manual_csv fallback',
                    sprintf('/robots.txt returned HTTP %d; temporary disallow assumed per RFC 9309.', $robotsHttpStatus),
                ];
            }

            return [
                StatusSumberPipeline::RobotsDisallow,
                'Respect robots.txt disallow; use manual_csv or official LKPP open data',
                'Target path /eproc4/lelang is disallowed by portal robots.txt.',
            ];
        }

        if ($pageHttpStatus !== null && $pageHttpStatus >= 200 && $pageHttpStatus < 300) {
            $spseNote = $spseDetected ? 'SPSE HTML markers detected.' : 'HTTP 200 received (non-standard/custom landing HTML).';

            return [
                StatusSumberPipeline::Aktif,
                $spseDetected ? 'Eligible for polite crawling (2-3s ±40% jitter)' : 'Verify HTML selectors before crawling; manual_csv supported',
                sprintf('Public endpoint %s returned HTTP %d. %s', $pageProbeUrl, $pageHttpStatus, $spseNote),
            ];
        }

        $statusStr = $pageHttpStatus !== null ? "HTTP {$pageHttpStatus}" : 'no HTTP response';

        return [
            StatusSumberPipeline::ErrorSementara,
            'Use backup city or manual_csv fallback',
            sprintf('Public endpoint %s returned %s without crawlable SPSE HTML.', $pageProbeUrl, $statusStr),
        ];
    }

    private function detectBotProtection(int $status, string $body): ?string
    {
        if (in_array($status, [403, 429], true)) {
            return "HTTP {$status}";
        }

        $lower = strtolower($body);
        foreach (self::BOT_BLOCK_PATTERNS as $pattern) {
            if (str_contains($lower, $pattern)) {
                return "marker '{$pattern}' (HTTP {$status})";
            }
        }

        return null;
    }

    private function detectSpseContent(string $body): bool
    {
        $lower = strtolower($body);

        return str_contains($lower, 'eproc4')
            || str_contains($lower, 'spse')
            || str_contains($lower, 'lelang')
            || str_contains($lower, 'tender');
    }

    private function looksLikeHtml(string $body): bool
    {
        return preg_match('/^\s*(?:<!doctype\s+html|<html\b)/i', $body) === 1;
    }

    private function summarizeRobotsBody(string $body): string
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($body)) ?: [];
        $filtered = array_values(array_filter(
            array_map('trim', $lines),
            static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#')
        ));

        $slice = array_slice($filtered, 0, 12);
        if ($slice === []) {
            return '(empty robots.txt)';
        }

        $text = implode("\n", $slice);
        if (count($filtered) > 12) {
            $text .= "\n# ... (".(count($filtered) - 12).' more lines)';
        }

        return $text;
    }

    private function truncate(string $value, int $maxLength): string
    {
        if (strlen($value) <= $maxLength) {
            return $value;
        }

        return substr($value, 0, $maxLength - 3).'...';
    }

    /**
     * @param  list<array<string, mixed>>  $results
     */
    private function renderMarkdown(array $results, CarbonImmutable $probedAt): string
    {
        $userAgent = (string) config('jejakdana.user_agent');
        $minMs = (int) config('jejakdana.rate_limit_min_ms', 2000);
        $maxMs = (int) config('jejakdana.rate_limit_max_ms', 3000);
        $jitterPct = (int) config('jejakdana.rate_limit_jitter_pct', 40);

        $lines = [
            '# JejakDana Data Sources & LPSE Probe Report',
            '',
            '- **Probed at:** '.$probedAt->toIso8601String().' (`Asia/Jakarta`)',
            '- **User-Agent:** `'.$userAgent.'`',
            '- **Rate Limit Policy:** `'.$minMs.'–'.$maxMs.' ms` ±'.$jitterPct.'% jitter per host',
            '- **SSRF Guard:** `.go.id` domain allowlist + DNS public IP validation + max 3 validated redirect hops',
            '- **Ethical Policy:** Strictly honors `robots.txt`; never logs in, never bypasses CAPTCHA or WAF blocks.',
            '',
            '## Summary Matrix',
            '',
            '| Kode | Nama | Base URL | `robots.txt` | `robots_allowed` | Public Probe | DB Status | Rekomendasi |',
            '| --- | --- | --- | --- | --- | --- | --- | --- |',
        ];

        foreach ($results as $r) {
            $publicProbe = $r['page_http_status'] !== null
                ? sprintf('HTTP %d (`%s`)', $r['page_http_status'], $r['page_probe_url'])
                : ($r['page_error'] !== null ? 'Error' : 'Skipped');

            $lines[] = sprintf(
                '| `%s` | %s | `%s` | %s | `%s` | %s | `%s` | %s |',
                $r['kode'],
                $r['nama'],
                $r['base_url'],
                $this->escapePipe((string) $r['robots_summary']),
                $r['robots_allowed'] ? 'true' : 'false',
                $this->escapePipe($publicProbe),
                $r['status']->value,
                $this->escapePipe((string) $r['recommendation'])
            );
        }

        $lines[] = '';
        $lines[] = '## Detailed Observations';
        $lines[] = '';

        foreach ($results as $r) {
            $ipsDisplay = $r['resolved_ips'] !== [] ? implode(', ', $r['resolved_ips']) : 'none (NXDOMAIN / empty)';

            $lines[] = sprintf('### `%s` — %s', $r['kode'], $r['nama']);
            $lines[] = '';
            $lines[] = '- **Base URL:** `'.$r['base_url'].'`';
            $lines[] = '- **Resolved DNS IPs:** `'.$ipsDisplay.'`';
            $lines[] = '- **Recorded DB Status:** `'.$r['status']->value.'` (`robots_allowed = '.($r['robots_allowed'] ? 'true' : 'false').'`)';
            $lines[] = '- **`/robots.txt` URL:** `'.$r['robots_url'].'` → '.$r['robots_summary'];

            if ($r['robots_excerpt'] !== null) {
                $lines[] = '';
                $lines[] = '```text';
                $lines[] = $r['robots_excerpt'];
                $lines[] = '```';
                $lines[] = '';
            }

            if ($r['page_http_status'] !== null) {
                $lines[] = sprintf(
                    '- **Public Endpoint Probe:** `%s` → HTTP `%d` (final URL: `%s`, Content-Type: `%s`, %d bytes, SPSE markers: `%s`)',
                    $r['page_probe_url'],
                    $r['page_http_status'],
                    $r['page_final_url'] ?? $r['page_probe_url'],
                    $r['page_content_type'] ?: 'n/a',
                    $r['page_bytes'] ?? 0,
                    $r['spse_detected'] ? 'yes' : 'no',
                );
            } elseif ($r['page_error'] !== null) {
                $lines[] = sprintf('- **Public Endpoint Probe:** `%s` → Error: `%s`', $r['page_probe_url'], $r['page_error']);
            } else {
                $lines[] = '- **Public Endpoint Probe:** Skipped because `robots_allowed = false` or WAF/bot block encountered on `/robots.txt`.';
            }

            if ($r['bot_signal'] !== null) {
                $lines[] = '- **Bot/WAF Signal:** `'.$r['bot_signal'].'`';
            }

            $lines[] = '- **Catatan Batasan:** '.$r['catatan_batasan'];
            $lines[] = '- **Rekomendasi:** '.$r['recommendation'];
            $lines[] = '';
        }

        $activeSources = array_values(array_filter(
            $results,
            static fn (array $r): bool => $r['status'] === StatusSumberPipeline::Aktif
        ));
        $surabaya = null;
        foreach ($results as $r) {
            if ($r['kode'] === 'lpse_surabaya') {
                $surabaya = $r;
                break;
            }
        }

        $lines[] = '## Sprint 1 Gate Decision';
        $lines[] = '';
        if ($surabaya !== null && $surabaya['status'] === StatusSumberPipeline::Aktif) {
            $lines[] = '- Primary portal `lpse_surabaya` is reachable (`aktif`) with polite crawling; backup portals and `jejakdana:import-csv` remain available as resilient fallback.';
        } else {
            $activeCodes = array_map(static fn (array $r): string => '`'.$r['kode'].'`', $activeSources);
            $backupText = $activeCodes !== []
                ? 'Active fallback portal(s): '.implode(', ', $activeCodes).'.'
                : 'No live LPSE portal returned crawlable SPSE HTML cleanly; rely on `jejakdana:import-csv` (`manual_csv` mode) for deterministic Sprint 1 ingestion.';
            $lines[] = '- Primary portal `lpse_surabaya` is NOT directly crawlable (`'.($surabaya['status']->value ?? 'unknown').'`). '.$backupText;
        }
        $lines[] = '';

        return implode("\n", $lines);
    }

    private function escapePipe(string $value): string
    {
        return str_replace('|', '\\|', $value);
    }
}
