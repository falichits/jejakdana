<?php

declare(strict_types=1);

namespace App\Domain\Pipeline\Services;

class BotBlockDetector
{
    /**
     * Specific WAF / interstitial challenge markers safe to evaluate on HTTP 200 responses.
     *
     * @var list<string>
     */
    private const SPECIFIC_INTERSTITIAL_MARKERS = [
        'cf-browser-verification',
        'cf-challenge',
        'cf-chl',
        'just a moment',
        'attention required! | cloudflare',
        'checking your browser',
        'enable javascript and cookies',
        'ddos-guard',
        'incapsula incident',
    ];

    /**
     * Captcha challenge widget markers evaluated with challenge/non-SPSE context on HTTP 200.
     *
     * @var list<string>
     */
    private const CAPTCHA_INTERSTITIAL_MARKERS = [
        'cf-turnstile',
        'g-recaptcha',
    ];

    /**
     * Broader WAF/block indicators enforced only on non-200 error responses (e.g. 503).
     *
     * @var list<string>
     */
    private const NON_200_BLOCK_MARKERS = [
        'cloudflare',
        'captcha',
        'access denied',
        'attention required',
        'hcaptcha',
        'turnstile',
        'incapsula',
        'mod_security',
    ];

    public static function detect(int $status, string $body, string $cfMitigatedHeader = ''): ?string
    {
        if (in_array($status, [403, 429], true)) {
            return "HTTP {$status}";
        }

        if (trim($cfMitigatedHeader) !== '') {
            return "header 'cf-mitigated' (HTTP {$status})";
        }

        $lower = strtolower($body);

        foreach (self::SPECIFIC_INTERSTITIAL_MARKERS as $marker) {
            if (str_contains($lower, $marker)) {
                return "marker '{$marker}' (HTTP {$status})";
            }
        }

        foreach (self::CAPTCHA_INTERSTITIAL_MARKERS as $marker) {
            if (str_contains($lower, $marker)) {
                if ($status !== 200 || ! self::looksLikeSpseContent($lower) || self::hasInterstitialCues($lower)) {
                    return "marker '{$marker}' (HTTP {$status})";
                }
            }
        }

        if ($status !== 200) {
            foreach (self::NON_200_BLOCK_MARKERS as $marker) {
                if (str_contains($lower, $marker)) {
                    return "marker '{$marker}' (HTTP {$status})";
                }
            }
        }

        return null;
    }

    private static function looksLikeSpseContent(string $lowerBody): bool
    {
        return str_contains($lowerBody, '/eproc4/')
            || str_contains($lowerBody, 'kode tender')
            || str_contains($lowerBody, 'nama tender')
            || str_contains($lowerBody, 'informasi tender');
    }

    private static function hasInterstitialCues(string $lowerBody): bool
    {
        foreach (['challenge', 'verify you are human', 'security check', 'ray id', 'cf_chl', 'interstitial'] as $cue) {
            if (str_contains($lowerBody, $cue)) {
                return true;
            }
        }

        return false;
    }
}
