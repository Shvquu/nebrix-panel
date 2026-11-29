<?php

declare(strict_types=1);

namespace Nebrix\Cache;

/** CACHE_DRIVER=none: nothing is cached. */
final class NullCacheStore implements CacheStore
{
    public function get(string $key): ?array
    {
        return null;
    }

    public function put(string $key, array $value, int $ttlSeconds): void
    {
    }

    public function forget(string $key): void
    {
    }

    public function driver(): string
    {
        return 'none';
    }
}
