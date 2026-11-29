<?php

declare(strict_types=1);

namespace Nebrix\Cache;

/**
 * Fast cache for PUBLIC, recomputable data (the website catalog): values
 * are stored unencrypted, so never put secrets or personal data in here –
 * those belong in SecureCache.
 *
 * Values are arrays of scalars (no objects). A cache must never break its
 * callers: storage errors are logged and the value counts as missing.
 * Drivers (CACHE_DRIVER): apcu (per server), redis (shared), database
 * (nx_public_cache, shared) or none; "auto" picks APCu when the extension
 * is enabled, otherwise the database.
 */
interface CacheStore
{
    /**
     * @return array<mixed>|null null when missing, expired or unreadable
     */
    public function get(string $key): ?array;

    /**
     * @param array<mixed> $value
     */
    public function put(string $key, array $value, int $ttlSeconds): void;

    public function forget(string $key): void;

    /** Name of the driver (shown in Admin → Performance). */
    public function driver(): string;
}
