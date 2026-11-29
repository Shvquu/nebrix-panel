<?php

declare(strict_types=1);

namespace Nebrix\Cache;

use Nebrix\Redis\RedisConnection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Redis driver (CACHE_DRIVER=redis, REDIS_URL): shared by all servers.
 * Same encoding as the database driver (serialized arrays, compressed).
 */
final class RedisCacheStore implements CacheStore
{
    public function __construct(
        private readonly RedisConnection $redis,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function get(string $key): ?array
    {
        try {
            $payload = $this->redis->client()->get($this->redis->key('cache:' . $key));
        } catch (Throwable $exception) {
            $this->logger->warning('Public cache read failed', ['message' => $exception->getMessage()]);

            return null;
        }

        return is_string($payload) ? DatabaseCacheStore::decode($payload) : null;
    }

    public function put(string $key, array $value, int $ttlSeconds): void
    {
        try {
            $this->redis->client()->setex($this->redis->key('cache:' . $key), max(1, $ttlSeconds), DatabaseCacheStore::encode($value));
        } catch (Throwable $exception) {
            $this->logger->warning('Public cache write failed', ['message' => $exception->getMessage()]);
        }
    }

    public function forget(string $key): void
    {
        try {
            $this->redis->client()->del([$this->redis->key('cache:' . $key)]);
        } catch (Throwable $exception) {
            $this->logger->warning('Public cache delete failed', ['message' => $exception->getMessage()]);
        }
    }

    public function driver(): string
    {
        return 'redis';
    }
}
