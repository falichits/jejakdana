<?php

declare(strict_types=1);

namespace App\Domain\Pipeline\Services;

use App\Domain\Pipeline\Contracts\DnsResolverInterface;
use App\Domain\Pipeline\Exceptions\UnsafeUrlException;
use Illuminate\Support\Facades\Http;

class SafeHttpClient
{
    private const MAX_REDIRECTS = 3;

    private const REQUEST_TIMEOUT_SECONDS = 20;

    private const CONNECT_TIMEOUT_SECONDS = 10;

    public function __construct(
        private readonly DnsResolverInterface $dnsResolver,
        private readonly HostRateLimiter $rateLimiter,
    ) {}

    /**
     * Validate scheme, allowlisted domain suffix, and resolved public IP addresses.
     *
     * @throws UnsafeUrlException
     */
    public function validateUrl(string $url, ?callable $dnsResolver = null): void
    {
        $this->resolveAndValidateUrl($url, $dnsResolver);
    }

    /**
     * Perform an SSRF-guarded HTTP GET request with manual redirect validation and polite rate limiting.
     *
     * @return array{status: int, body: string, content_type: string, final_url: string, cf_mitigated: string}
     *
     * @throws UnsafeUrlException
     */
    public function get(
        string $url,
        string $sourceKode,
        bool $bypassRateLimit = false,
        ?callable $dnsResolver = null,
    ): array {
        $currentUrl = $url;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $validated = $this->resolveAndValidateUrl($currentUrl, $dnsResolver);

            if (! $bypassRateLimit) {
                $this->rateLimiter->throttle($validated['host']);
            }

            $response = Http::withoutRedirecting()
                ->timeout(self::REQUEST_TIMEOUT_SECONDS)
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->withHeaders([
                    'User-Agent' => (string) config(
                        'jejakdana.user_agent',
                        'JejakDana/1.0 (+https://jejakdana.id/bot; kontak@jejakdana.id)'
                    ),
                    'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,text/plain;q=0.8,*/*;q=0.5',
                    'Accept-Language' => 'id-ID,id;q=0.9,en-US;q=0.8,en;q=0.5',
                    'X-JejakDana-Source' => $sourceKode,
                ])
                ->withOptions([
                    'curl' => $this->buildCurlOptions($validated['host'], $validated['port'], $validated['ips']),
                ])
                ->get($currentUrl);

            $status = $response->status();
            if ($this->isRedirectStatus($status)) {
                $location = trim((string) $response->header('Location'));
                if ($location !== '') {
                    if ($hop >= self::MAX_REDIRECTS) {
                        throw new UnsafeUrlException(sprintf(
                            'Exceeded maximum redirect hops (%d) starting from %s',
                            self::MAX_REDIRECTS,
                            $url
                        ));
                    }

                    $currentUrl = $this->resolveRedirectUrl($currentUrl, $location);

                    continue;
                }
            }

            return [
                'status' => $status,
                'body' => $response->body(),
                'content_type' => (string) $response->header('Content-Type'),
                'final_url' => $currentUrl,
                'cf_mitigated' => trim((string) $response->header('cf-mitigated')),
            ];
        }

        throw new UnsafeUrlException("Failed to complete HTTP request for {$url}");
    }

    /**
     * Validate URL components and resolve/verify all DNS IP addresses.
     *
     * @return array{host: string, port: int, ips: list<string>}
     *
     * @throws UnsafeUrlException
     */
    private function resolveAndValidateUrl(string $url, ?callable $dnsResolver = null): array
    {
        if ($url === '' || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            throw new UnsafeUrlException('URL is empty or contains invalid control, backslash, or whitespace characters.');
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            throw new UnsafeUrlException("Malformed URL: {$url}");
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new UnsafeUrlException('URLs containing embedded userinfo credentials are not permitted.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new UnsafeUrlException("Disallowed URL scheme [{$scheme}] in {$url}");
        }

        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        if ($host === '' || str_contains($host, '..') || str_starts_with($host, '.')) {
            throw new UnsafeUrlException("Invalid or missing hostname in URL: {$url}");
        }

        $unbracketedHost = trim($host, '[]');
        if (filter_var($unbracketedHost, FILTER_VALIDATE_IP) !== false) {
            throw new UnsafeUrlException("Direct IP literal host [{$host}] is not permitted.");
        }

        if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/', $host) !== 1) {
            throw new UnsafeUrlException("Invalid hostname syntax [{$host}] in URL: {$url}");
        }

        if (! $this->isAllowedDomain($host)) {
            throw new UnsafeUrlException("Host [{$host}] does not match allowlisted crawl domain suffixes.");
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            throw new UnsafeUrlException("Invalid port [{$port}] in URL: {$url}");
        }

        $resolved = $dnsResolver !== null
            ? $dnsResolver($host)
            : $this->dnsResolver->resolve($host);

        if (! is_array($resolved) || $resolved === []) {
            throw new UnsafeUrlException("DNS resolution returned no IP addresses for host [{$host}].");
        }

        $validatedIps = [];
        foreach ($resolved as $ip) {
            if (! is_string($ip) || $ip === '' || ! $this->isPublicIp($ip)) {
                $displayIp = is_string($ip) ? $ip : gettype($ip);
                throw new UnsafeUrlException("Resolved unsafe or invalid IP [{$displayIp}] for host [{$host}].");
            }
            $validatedIps[] = $ip;
        }

        return [
            'host' => $host,
            'port' => $port,
            'ips' => array_values(array_unique($validatedIps)),
        ];
    }

    private function isAllowedDomain(string $host): bool
    {
        $allowedSuffixes = (array) config('jejakdana.allowed_crawl_domains', ['.go.id']);

        foreach ($allowedSuffixes as $rawSuffix) {
            $suffix = strtolower(trim((string) $rawSuffix));
            if ($suffix === '') {
                continue;
            }

            if (str_starts_with($suffix, '.')) {
                if (str_ends_with($host, $suffix) && strlen($host) > strlen($suffix)) {
                    return true;
                }
            } elseif ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                return true;
            }
        }

        return false;
    }

    private function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $packed = @inet_pton($ip);
        if ($packed === false) {
            return false;
        }

        // Also block RFC 6598 Carrier-Grade NAT (100.64.0.0/10) which PHP NO_RES_RANGE allows.
        if (strlen($packed) === 4) {
            $long = ip2long($ip);

            return $long !== false && ($long & 0xFFC00000) !== 0x64400000;
        }

        if (strlen($packed) === 16) {
            // Unwrap IPv4-mapped (::ffff:0:0/96) and IPv4-compatible (::/96) addresses to validate the embedded IPv4.
            if (
                str_starts_with($packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff")
                || str_starts_with($packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00")
            ) {
                $embeddedIpv4 = inet_ntop(substr($packed, 12, 4));

                return $embeddedIpv4 !== false && $this->isPublicIp($embeddedIpv4);
            }

            // Reject IPv6 multicast (ff00::/8).
            if ($packed[0] === "\xff") {
                return false;
            }

            // Reject NAT64 well-known (64:ff9b::/96), NAT64 local-use (64:ff9b:1::/48), and 6to4 (2002::/16).
            if (
                str_starts_with($packed, "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00")
                || str_starts_with($packed, "\x00\x64\xff\x9b\x00\x01")
                || str_starts_with($packed, "\x20\x02")
            ) {
                return false;
            }

            return true;
        }

        return false;
    }

    /**
     * Pin validated IPs via CURLOPT_RESOLVE to mitigate DNS rebinding (TOCTOU) and restrict cURL protocols.
     *
     * @param  list<string>  $ips
     * @return array<int, mixed>
     */
    private function buildCurlOptions(string $host, int $port, array $ips): array
    {
        $formattedIps = array_map(
            static fn (string $ip): string => str_contains($ip, ':') ? "[{$ip}]" : $ip,
            $ips
        );

        $options = [
            CURLOPT_RESOLVE => [
                sprintf('%s:%d:%s', $host, $port, implode(',', $formattedIps)),
            ],
        ];

        if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        if (defined('CURLOPT_REDIR_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }

        return $options;
    }

    private function isRedirectStatus(int $status): bool
    {
        return in_array($status, [301, 302, 303, 307, 308], true);
    }

    private function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $location) === 1) {
            throw new UnsafeUrlException('Redirect Location header contains control characters.');
        }

        if (preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $location) === 1) {
            return $location;
        }

        $base = parse_url($baseUrl);
        if (! is_array($base) || ! isset($base['scheme'], $base['host'])) {
            throw new UnsafeUrlException("Unable to resolve relative redirect against invalid base URL: {$baseUrl}");
        }

        $scheme = strtolower($base['scheme']);
        $authority = $base['host'].(isset($base['port']) ? ':'.$base['port'] : '');
        $origin = "{$scheme}://{$authority}";

        if (str_starts_with($location, '//')) {
            return "{$scheme}:{$location}";
        }

        $locationNoFragment = explode('#', $location, 2)[0];

        if (str_starts_with($locationNoFragment, '/')) {
            return $origin.$this->normalizeRelativePathAndQuery($locationNoFragment);
        }

        $basePath = $base['path'] ?? '/';
        if ($basePath === '') {
            $basePath = '/';
        }

        if (str_starts_with($locationNoFragment, '?')) {
            return $origin.$basePath.$locationNoFragment;
        }

        if ($locationNoFragment === '') {
            $baseQuery = isset($base['query']) && $base['query'] !== '' ? '?'.$base['query'] : '';

            return $origin.$basePath.$baseQuery;
        }

        $baseDir = preg_replace('#/[^/]*$#', '/', $basePath) ?? '/';

        return $origin.$this->normalizeRelativePathAndQuery($baseDir.$locationNoFragment);
    }

    private function normalizeRelativePathAndQuery(string $pathAndQuery): string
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
