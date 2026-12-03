<?php

declare(strict_types=1);

namespace App\Domain\Pipeline\Services;

use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PiiSanitizer
{
    private const MIN_NPWP_DIGITS = 15;

    private const MAX_INITIALS_LENGTH = 20;

    /**
     * Missing-value markers that resolve to null.
     *
     * @var list<string>
     */
    private const MISSING_MARKERS = [
        '',
        '-',
        '--',
        'n/a',
        'na',
        'tidak ada',
        'belum ada',
        'nihil',
        'null',
        'none',
    ];

    /**
     * Bare (un-dotted) Indonesian academic/professional suffix tokens stripped when trailing without comma.
     *
     * @var list<string>
     */
    private const BARE_SUFFIX_TOKENS = [
        'st',
        'mt',
        'mm',
        'se',
        'sh',
        'mh',
        'msi',
        'skom',
        'mkom',
        'spd',
        'mpd',
        'ssos',
        'sip',
        'sap',
        'map',
        'spi',
        'amd',
        'phd',
        'msc',
        'meng',
        'mba',
        'drs',
        'dra',
        'prof',
        'ipm',
        'ipu',
        'cpa',
        'mkn',
        'mkes',
        'mak',
    ];

    /**
     * Known multi-word or single-word degree segments allowed after a comma.
     *
     * @var list<string>
     */
    private const DEGREE_KEYWORDS = [
        'st',
        'mt',
        'mm',
        'se',
        'sh',
        'mh',
        'ma',
        'msi',
        'skom',
        'mkom',
        'spd',
        'mpd',
        'ssos',
        'sip',
        'sap',
        'map',
        'spi',
        'spt',
        'ssi',
        'sag',
        'mag',
        'skep',
        'mkes',
        'sfarm',
        'mfarm',
        'spsi',
        'mpsi',
        'sars',
        'mars',
        'spwk',
        'stp',
        'sstr',
        'strt',
        'strkom',
        'sst',
        'amd',
        'amdkom',
        'ama',
        'msc',
        'meng',
        'mba',
        'phd',
        'dr',
        'drs',
        'dra',
        'prof',
        'ir',
        'h',
        'hj',
        'apt',
        'ns',
        'ak',
        'ca',
        'cpa',
        'ipm',
        'ipu',
        'mkn',
        'mak',
        'llm',
        'llb',
        'spb',
        'dipl',
        'ing',
        'asean',
        'eng',
        'med',
        'mecdev',
        'mhum',
        'shut',
        'sei',
        'ssy',
        'spdi',
        'mpdi',
    ];

    /**
     * Strip Indonesian academic, professional, and religious prefixes/suffixes and return dot-separated initials.
     */
    public static function toInitials(?string $fullName): ?string
    {
        if ($fullName === null) {
            return null;
        }

        $normalized = preg_replace('/[\s\x{00A0}]+/u', ' ', trim($fullName)) ?? trim($fullName);
        if (in_array(mb_strtolower($normalized), self::MISSING_MARKERS, true)) {
            return null;
        }

        // Remove trailing comma-separated degree/title segments (e.g. ", S.T., M.T.")
        $commaParts = array_values(array_filter(
            array_map('trim', explode(',', $normalized)),
            static fn (string $part): bool => $part !== ''
        ));

        if ($commaParts === []) {
            return null;
        }

        while (count($commaParts) > 1 && self::isDegreeSegment($commaParts[count($commaParts) - 1])) {
            array_pop($commaParts);
        }

        $namePart = implode(' ', $commaParts);

        // Strip leading academic/religious prefixes repeatedly, requiring a dot or whitespace boundary.
        $prefixPattern = '/^(?:Prof|Drs?|Dra|Ir|Hj?|K\.?\s*H|Ust(?:adz(?:ah)?)?|Pdt|Tgk|drg|Apt|Ns|Rm|Rd|Bpk|Ibu|Sdr|Sdri)(?:\.\s*|\s+|$)/iu';
        while (preg_match($prefixPattern, $namePart) === 1) {
            $stripped = preg_replace($prefixPattern, '', $namePart, 1);
            if ($stripped === null || $stripped === $namePart) {
                break;
            }
            $namePart = ltrim($stripped);
        }

        $tokens = preg_split('/\s+/u', trim($namePart)) ?: [];
        $tokens = array_values(array_filter($tokens, static fn (string $t): bool => $t !== ''));

        // Also strip trailing degree tokens if written without commas (e.g. "Budi Santoso S.T. M.T." or "Budi Santoso ST")
        while ($tokens !== [] && self::isTrailingDegreeToken($tokens[count($tokens) - 1])) {
            array_pop($tokens);
        }

        $initials = [];
        foreach ($tokens as $token) {
            $letters = preg_replace('/[^\p{L}]/u', '', $token) ?? '';
            if ($letters === '') {
                continue;
            }

            $initials[] = mb_strtoupper(mb_substr($letters, 0, 1, 'UTF-8'), 'UTF-8').'.';
            if (strlen(implode('', $initials)) + 2 > self::MAX_INITIALS_LENGTH) {
                break;
            }
        }

        return $initials === [] ? null : implode('', $initials);
    }

    /**
     * Normalize NPWP digits and compute a keyed HMAC-SHA256 digest without storing raw NPWP.
     */
    public static function hmacNpwp(?string $rawNpwp): ?string
    {
        if ($rawNpwp === null) {
            return null;
        }

        $digits = preg_replace('/\D/', '', $rawNpwp) ?? '';
        if (strlen($digits) < self::MIN_NPWP_DIGITS) {
            return null;
        }

        $pepper = (string) config('jejakdana.npwp_pepper');
        if (trim($pepper) === '' || (! app()->environment(['local', 'testing']) && $pepper === 'dev-pepper-change-in-prod')) {
            throw new RuntimeException('APP_NPWP_PEPPER must be configured with a non-default secret before hashing NPWP values.');
        }

        return hash_hmac('sha256', $digits, $pepper);
    }

    /**
     * Strip SQL/connection diagnostic tails and redact 15-digit and 16-digit NPWP/NIK identifiers before persistence.
     */
    public static function sanitizeErrorMessage(Throwable|string $error, int $maxLength = 200): string
    {
        $message = $error instanceof Throwable ? $error->getMessage() : $error;
        $strippedSql = preg_replace('/\s*\((?:Connection|SQL):.*$/is', '', $message) ?? $message;

        $redacted = preg_replace(
            [
                '/\b(?:\d{16}|\d{4}(?:[.\s-]\d{4}){3})\b/',
                '/\b\d{2}[.\s-]?\d{3}[.\s-]?\d{3}[.\s-]?\d[.\s-]?\d{3}[.\s-]?\d{3}\b/',
            ],
            '[REDACTED_NPWP]',
            $strippedSql
        ) ?? $strippedSql;

        return Str::limit(trim($redacted), $maxLength);
    }

    private static function isDegreeSegment(string $segment): bool
    {
        $words = preg_split('/\s+/u', trim($segment)) ?: [];
        if ($words === []) {
            return false;
        }

        foreach ($words as $word) {
            if (! self::isDegreeWord($word)) {
                return false;
            }
        }

        return true;
    }

    private static function isTrailingDegreeToken(string $token): bool
    {
        if (str_contains($token, '.')) {
            return self::isDegreeWord($token);
        }

        $lower = mb_strtolower(trim($token, '.,;:()[]{}'));

        return in_array($lower, self::BARE_SUFFIX_TOKENS, true);
    }

    private static function isDegreeWord(string $word): bool
    {
        $trimmed = trim($word, " \t\n\r\0\x0B,;()");
        if ($trimmed === '') {
            return false;
        }

        // Dotted academic degrees like S.T., M.T., Ph.D., A.Md.Kom., S.Tr.T., Sp.B.
        if (preg_match('/^(?:[A-Z]\.){2,}[A-Za-z.]*$|^[SMDA]\.[A-Za-z.]+$|^(?:Ph|Sp|Dipl|LL)\.?[A-Za-z.]*$/i', $trimmed) === 1) {
            return true;
        }

        $compact = mb_strtolower((string) preg_replace('/[^a-zA-Z]/', '', $trimmed));

        return $compact !== '' && in_array($compact, self::DEGREE_KEYWORDS, true);
    }
}
