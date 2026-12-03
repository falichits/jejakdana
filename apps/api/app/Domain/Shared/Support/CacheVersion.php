<?php

declare(strict_types=1);

namespace App\Domain\Shared\Support;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

final class CacheVersion
{
    private const KEY_PREFIX = 'cache_version';

    /**
     * Return the active integer version for a cache namespace, defaulting to 1.
     */
    public static function current(string $namespace): int
    {
        $versionKey = self::versionKey($namespace);
        $stored = Cache::get($versionKey);

        if (is_numeric($stored) && (int) $stored >= 1) {
            return (int) $stored;
        }

        Cache::add($versionKey, 1);
        $confirmed = Cache::get($versionKey);

        return is_numeric($confirmed) && (int) $confirmed >= 1 ? (int) $confirmed : 1;
    }

    /**
     * Build a versioned cache key scoped by namespace and suffix.
     */
    public static function key(string $namespace, string $suffix): string
    {
        $normalizedNamespace = self::normalizeNamespace($namespace);
        $normalizedSuffix = ltrim(trim($suffix), ':');

        if ($normalizedSuffix === '') {
            throw new InvalidArgumentException('Cache key suffix must not be empty.');
        }

        return sprintf('%s:v%d:%s', $normalizedNamespace, self::current($normalizedNamespace), $normalizedSuffix);
    }

    /**
     * Atomically advance a namespace version so cached responses invalidate without flushing Redis.
     */
    public static function bump(string $namespace): int
    {
        $versionKey = self::versionKey($namespace);
        $previous = self::current($namespace);

        $incremented = Cache::increment($versionKey);
        if (is_int($incremented) && $incremented > $previous) {
            return $incremented;
        }

        $next = $previous + 1;
        Cache::forever($versionKey, $next);

        return $next;
    }

    private static function versionKey(string $namespace): string
    {
        return self::KEY_PREFIX.':'.self::normalizeNamespace($namespace);
    }

    private static function normalizeNamespace(string $namespace): string
    {
        $trimmed = trim($namespace);
        if (preg_match('/^[a-z0-9][a-z0-9._:-]*$/i', $trimmed) !== 1) {
            throw new InvalidArgumentException("Invalid cache namespace: {$namespace}");
        }

        return $trimmed;
    }
}
