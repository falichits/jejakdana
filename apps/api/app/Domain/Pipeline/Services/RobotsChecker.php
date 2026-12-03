<?php

declare(strict_types=1);

namespace App\Domain\Pipeline\Services;

use App\Domain\Pipeline\Exceptions\UnsafeUrlException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Throwable;

class RobotsChecker
{
    private const CACHE_TTL_HOURS = 6;

    /**
     * @var list<string>
     */
    private const WAF_CHALLENGE_MARKERS = [
        'cf-browser-verification',
        'cf-challenge',
        'cf-chl',
        'cf-mitigated',
        'just a moment',
        'attention required',
        'captcha',
        'turnstile',
        'access denied',
        'cloudflare',
        'incapsula',
        'ddos-guard',
        'mod_security',
    ];

    public function __construct(
        private readonly SafeHttpClient $httpClient,
    ) {}

    /**
     * Check whether JejakDana is permitted to fetch the given URL per robots.txt (cached 6 hours per host).
     *
     * @throws UnsafeUrlException
     */
    public function isAllowed(string $url, ?string $robotsTxtOverride = null): bool
    {
        return $this->check($url, $robotsTxtOverride)['allowed'];
    }

    /**
     * Check robots.txt permission while distinguishing genuine disallow rules from transient fetch errors/bot blocks.
     *
     * @return array{allowed: bool, reason: 'allowed'|'disallowed'|'blocked_or_error'}
     *
     * @throws UnsafeUrlException
     */
    public function check(string $url, ?string $robotsTxtOverride = null): array
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return ['allowed' => false, 'reason' => 'disallowed'];
        }

        $targetPath = ($parts['path'] ?? '/') === '' ? '/' : $parts['path'];
        if (isset($parts['query']) && $parts['query'] !== '') {
            $targetPath .= '?'.$parts['query'];
        }

        if ($robotsTxtOverride !== null) {
            $allowed = $this->evaluateRobotsTxt($robotsTxtOverride, $targetPath);

            return [
                'allowed' => $allowed,
                'reason' => $allowed ? 'allowed' : 'disallowed',
            ];
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $authority = $host.(isset($parts['port']) ? ':'.$parts['port'] : '');
        $robotsUrl = "{$scheme}://{$authority}/robots.txt";

        // Always enforce SSRF validation even when robots.txt is cached.
        $this->httpClient->validateUrl($robotsUrl);

        $cacheKey = "jejakdana:robots:{$scheme}:{$authority}";
        $cached = Cache::get($cacheKey);
        if (is_string($cached)) {
            $allowed = $this->evaluateRobotsTxt($cached, $targetPath);

            return [
                'allowed' => $allowed,
                'reason' => $allowed ? 'allowed' : 'disallowed',
            ];
        }

        try {
            $response = $this->httpClient->get($robotsUrl, 'robots_'.$host);
        } catch (UnsafeUrlException $e) {
            throw $e;
        } catch (ConnectionException|Throwable) {
            // Per RFC 9309, assume temporary disallow on network error without caching for 6h.
            return ['allowed' => false, 'reason' => 'blocked_or_error'];
        }

        $status = $response['status'];
        if (trim((string) ($response['cf_mitigated'] ?? '')) !== '') {
            return ['allowed' => false, 'reason' => 'blocked_or_error'];
        }

        if ($status >= 200 && $status < 300) {
            $body = $response['body'];
            $contentType = (string) ($response['content_type'] ?? '');

            if ($this->isHtmlResponse($contentType, $body)) {
                if ($this->containsWafChallengeMarker($body)) {
                    // Fail closed without caching WAF/CAPTCHA challenge pages masquerading as 200 /robots.txt.
                    return ['allowed' => false, 'reason' => 'blocked_or_error'];
                }

                // Ignore non-WAF HTML error pages masquerading as 200 /robots.txt.
                $body = '';
            }

            Cache::put($cacheKey, $body, now()->addHours(self::CACHE_TTL_HOURS));

            $allowed = $this->evaluateRobotsTxt($body, $targetPath);

            return [
                'allowed' => $allowed,
                'reason' => $allowed ? 'allowed' : 'disallowed',
            ];
        }

        if (in_array($status, [404, 410], true)) {
            // Per RFC 9309, genuine 404/410 means no crawl restrictions.
            Cache::put($cacheKey, '', now()->addHours(self::CACHE_TTL_HOURS));

            return ['allowed' => true, 'reason' => 'allowed'];
        }

        // 401, 403, 429, 5xx, or other non-404/410 error responses: fail closed without poisoning the 6h cache.
        return ['allowed' => false, 'reason' => 'blocked_or_error'];
    }

    private function isHtmlResponse(string $contentType, string $body): bool
    {
        $normalizedContentType = strtolower($contentType);
        if (str_contains($normalizedContentType, 'text/html') || str_contains($normalizedContentType, 'application/xhtml+xml')) {
            return true;
        }

        return preg_match('/<!doctype\s+html\b|<html\b/i', $body) === 1;
    }

    private function containsWafChallengeMarker(string $body): bool
    {
        $normalizedBody = strtolower($body);

        foreach (self::WAF_CHALLENGE_MARKERS as $marker) {
            if (str_contains($normalizedBody, $marker)) {
                return true;
            }
        }

        return false;
    }

    private function evaluateRobotsTxt(string $robotsTxt, string $targetPath): bool
    {
        $rules = $this->extractApplicableRules($robotsTxt);
        if ($rules === []) {
            return true;
        }

        $bestLength = -1;
        $bestAction = 'allow';

        foreach ($rules as $rule) {
            $pattern = $rule['pattern'];
            if (! $this->matchesPattern($pattern, $targetPath)) {
                continue;
            }

            $length = strlen($pattern);
            if ($length > $bestLength || ($length === $bestLength && $rule['type'] === 'allow')) {
                $bestLength = $length;
                $bestAction = $rule['type'];
            }
        }

        return $bestAction === 'allow';
    }

    /**
     * Parse RFC 9309 user-agent groups and select JejakDana rules over wildcard (*) rules.
     *
     * @return list<array{type: 'allow'|'disallow', pattern: string}>
     */
    private function extractApplicableRules(string $robotsTxt): array
    {
        if (str_starts_with($robotsTxt, "\xEF\xBB\xBF")) {
            $robotsTxt = substr($robotsTxt, 3);
        }

        $lines = preg_split('/\r\n|\r|\n/', $robotsTxt) ?: [];

        /** @var list<array{agents: list<string>, rules: list<array{type: 'allow'|'disallow', pattern: string}>}> $groups */
        $groups = [];
        $currentGroupIndex = null;
        $seenRuleInCurrentGroup = false;

        foreach ($lines as $rawLine) {
            $line = trim((string) preg_replace('/#.*$/', '', $rawLine));
            if ($line === '' || ! str_contains($line, ':')) {
                continue;
            }

            [$field, $value] = array_map('trim', explode(':', $line, 2));
            $directive = strtolower($field);

            if ($directive === 'user-agent') {
                $agent = strtolower($value);
                if ($agent === '') {
                    continue;
                }

                if ($currentGroupIndex === null || $seenRuleInCurrentGroup) {
                    $groups[] = ['agents' => [$agent], 'rules' => []];
                    $currentGroupIndex = count($groups) - 1;
                    $seenRuleInCurrentGroup = false;
                } else {
                    $groups[$currentGroupIndex]['agents'][] = $agent;
                }

                continue;
            }

            if ($currentGroupIndex === null) {
                continue;
            }

            if ($directive === 'allow' || $directive === 'disallow') {
                $seenRuleInCurrentGroup = true;
                if ($value === '') {
                    continue;
                }

                $groups[$currentGroupIndex]['rules'][] = [
                    'type' => $directive,
                    'pattern' => $value,
                ];
            }
        }

        $specificRules = [];
        $hasSpecificGroup = false;
        $wildcardRules = [];

        foreach ($groups as $group) {
            foreach ($group['agents'] as $agent) {
                if ($agent === 'jejakdana' || str_starts_with($agent, 'jejakdana/')) {
                    $hasSpecificGroup = true;
                    array_push($specificRules, ...$group['rules']);
                } elseif ($agent === '*') {
                    array_push($wildcardRules, ...$group['rules']);
                }
            }
        }

        return $hasSpecificGroup ? $specificRules : $wildcardRules;
    }

    private function matchesPattern(string $pattern, string $targetPath): bool
    {
        $anchoredEnd = str_ends_with($pattern, '$');
        $corePattern = $anchoredEnd ? substr($pattern, 0, -1) : $pattern;

        $parts = explode('*', $corePattern);
        $quotedParts = array_map(
            static fn (string $part): string => preg_quote($part, '#'),
            $parts
        );

        $regex = '#^'.implode('.*', $quotedParts).($anchoredEnd ? '$' : '').'#';

        return preg_match($regex, $targetPath) === 1;
    }
}
