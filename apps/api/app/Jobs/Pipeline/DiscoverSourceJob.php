<?php

declare(strict_types=1);

namespace App\Jobs\Pipeline;

use App\Domain\Pipeline\Exceptions\UnsafeUrlException;
use App\Domain\Pipeline\Models\PipelineSource;
use App\Domain\Pipeline\Services\CircuitBreaker;
use App\Domain\Pipeline\Services\RobotsChecker;
use App\Domain\Pipeline\Services\SafeHttpClient;
use App\Jobs\Pipeline\Concerns\HandlesPipelineSourceExecution;
use DOMElement;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Symfony\Component\DomCrawler\Crawler;
use Throwable;

class DiscoverSourceJob implements ShouldQueue
{
    use HandlesPipelineSourceExecution;
    use Queueable;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300, 900];

    public int $timeout = 120;

    public function __construct(
        public int $pipelineSourceId,
    ) {
        $this->onQueue('pipeline');
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['pipeline', 'discover', 'source:'.$this->pipelineSourceId];
    }

    public function handle(
        CircuitBreaker $circuitBreaker,
        RobotsChecker $robotsChecker,
        SafeHttpClient $httpClient,
    ): void {
        $source = PipelineSource::query()->findOrFail($this->pipelineSourceId);
        $run = $this->startPipelineRun($source, 'discover');
        $listingUrl = rtrim($source->base_url, '/').'/eproc4/lelang';

        $this->guardFetchSource($source, $listingUrl, $run, $circuitBreaker, $robotsChecker);

        try {
            $response = $httpClient->get($listingUrl, $source->kode);
        } catch (UnsafeUrlException $e) {
            $this->failNonRetryably($run, $e);
        } catch (Throwable $e) {
            $this->recordTransientFailure($source, $run, $circuitBreaker, $e);
        }

        $botSignal = $this->detectBotBlockSignal($response['status'], $response['body'], $response['cf_mitigated'] ?? '');
        if ($botSignal !== null) {
            $this->recordTransientFailure(
                $source,
                $run,
                $circuitBreaker,
                new RuntimeException("Bot/WAF signal ({$botSignal}) while fetching listing [{$listingUrl}]."),
                isBotBlock: true
            );
        }

        if ($response['status'] < 200 || $response['status'] >= 300) {
            $this->recordTransientFailure(
                $source,
                $run,
                $circuitBreaker,
                new RuntimeException("Unexpected HTTP {$response['status']} while fetching listing [{$listingUrl}].")
            );
        }

        $effectiveBaseUrl = $response['final_url'] !== '' ? $response['final_url'] : $listingUrl;
        $detailUrls = $this->extractDetailUrls($response['body'], $effectiveBaseUrl);

        foreach ($detailUrls as $detailUrl) {
            FetchArchiveJob::dispatch($source->id, $detailUrl);
        }

        $circuitBreaker->recordSuccess($source);
        $this->completePipelineRun($run, 'success', count($detailUrls), 0, 0);
    }

    /**
     * Extract unique same-host SPSE v4 tender announcement detail URLs from a listing page.
     *
     * @return list<string>
     */
    private function extractDetailUrls(string $html, string $baseUrl): array
    {
        if (trim($html) === '') {
            return [];
        }

        $baseParts = parse_url($baseUrl);
        if (! is_array($baseParts) || ! isset($baseParts['scheme'], $baseParts['host'])) {
            return [];
        }

        $baseScheme = strtolower($baseParts['scheme']);
        $baseHost = strtolower($baseParts['host']);
        $basePort = $baseParts['port'] ?? null;

        /** @var array<string, string> $byPackageCode */
        $byPackageCode = [];
        $previousLibxml = libxml_use_internal_errors(true);

        try {
            $crawler = new Crawler;
            $crawler->addHtmlContent($html, 'UTF-8');

            $crawler->filter('a[href]')->each(function (Crawler $anchor) use ($baseUrl, $baseScheme, $baseHost, $basePort, &$byPackageCode): void {
                $node = $anchor->getNode(0);
                if (! $node instanceof DOMElement) {
                    return;
                }

                $href = trim($node->getAttribute('href'));
                if ($href === '' || str_starts_with($href, '#')) {
                    return;
                }

                $resolved = $this->resolveRelativeUrl($baseUrl, $href);
                if ($resolved === null) {
                    return;
                }

                $parts = parse_url($resolved);
                if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'], $parts['path'])) {
                    return;
                }

                $scheme = strtolower($parts['scheme']);
                $host = strtolower($parts['host']);
                $port = $parts['port'] ?? null;

                if (! in_array($scheme, ['http', 'https'], true) || $scheme !== $baseScheme || $host !== $baseHost || $port !== $basePort) {
                    return;
                }

                if (preg_match('#^/eproc4/lelang/([A-Za-z0-9_-]+)(/pengumumanlelang)?/?$#i', $parts['path'], $matches) !== 1) {
                    return;
                }

                $packageCode = $matches[1];
                $isAnnouncementUrl = isset($matches[2]) && $matches[2] !== '';

                if (! isset($byPackageCode[$packageCode]) || $isAnnouncementUrl) {
                    $byPackageCode[$packageCode] = $resolved;
                }
            });
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousLibxml);
        }

        return array_values($byPackageCode);
    }

    private function resolveRelativeUrl(string $baseUrl, string $href): ?string
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $href) === 1) {
            return null;
        }

        $cleanHref = explode('#', $href, 2)[0];
        if ($cleanHref === '') {
            return null;
        }

        if (preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $cleanHref) === 1) {
            return $cleanHref;
        }

        $base = parse_url($baseUrl);
        if (! is_array($base) || ! isset($base['scheme'], $base['host'])) {
            return null;
        }

        $scheme = strtolower($base['scheme']);
        $authority = $base['host'].(isset($base['port']) ? ':'.$base['port'] : '');
        $origin = "{$scheme}://{$authority}";

        if (str_starts_with($cleanHref, '//')) {
            return "{$scheme}:{$cleanHref}";
        }

        if (str_starts_with($cleanHref, '/')) {
            return $origin.$this->normalizePathAndQuery($cleanHref);
        }

        $basePath = $base['path'] ?? '/';
        if ($basePath === '') {
            $basePath = '/';
        }

        if (str_starts_with($cleanHref, '?')) {
            return $origin.$basePath.$cleanHref;
        }

        $baseDir = preg_replace('#/[^/]*$#', '/', $basePath) ?? '/';

        return $origin.$this->normalizePathAndQuery($baseDir.$cleanHref);
    }

    private function normalizePathAndQuery(string $pathAndQuery): string
    {
        [$path, $query] = array_pad(explode('?', $pathAndQuery, 2), 2, null);

        $segments = explode('/', $path);
        $resolved = [];

        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($resolved);

                continue;
            }
            $resolved[] = $segment;
        }

        $normalizedPath = '/'.implode('/', $resolved);
        if (str_ends_with($path, '/') && $normalizedPath !== '/') {
            $normalizedPath .= '/';
        }

        return $query !== null ? "{$normalizedPath}?{$query}" : $normalizedPath;
    }
}
