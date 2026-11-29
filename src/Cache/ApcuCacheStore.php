<?php

declare(strict_types=1);

namespace Nebrix\Cache;

/**
 * APCu: shared memory of the PHP-FPM/Apache processes of one server (each
 * server of a cluster has its own copy – the catalog validates every entry
 * against the database, so copies never disagree with the data).
 */
final class ApcuCacheStore implements CacheStore
{
    public function __construct(private readonly string $prefix = 'nebrix:')
    {
    }

    public static function available(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled();
    }

    public function get(string $key): ?array
    {
        $value = apcu_fetch($this->prefix . $key, $success);

        return $success && is_array($value) ? $value : null;
    }

    public function put(string $key, array $value, int $ttlSeconds): void
    {
        apcu_store($this->prefix . $key, $value, max(1, $ttlSeconds));
    }

    public function forget(string $key): void
    {
        apcu_delete($this->prefix . $key);
    }

    public function driver(): string
    {
        return 'apcu';
    }
}
