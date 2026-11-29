<?php

declare(strict_types=1);

namespace Nebrix\Cache;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Database driver (nx_public_cache): shared by all servers, no extra
 * service needed. Values are serialized arrays (no objects are ever
 * restored), compressed.
 */
final class DatabaseCacheStore implements CacheStore
{
    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function get(string $key): ?array
    {
        try {
            $payload = $this->db->fetchValue('SELECT `payload` FROM `nx_public_cache` WHERE `cache_key` = ? AND `expires_at` > ?', [self::hash($key), $this->clock->nowString()]);
        } catch (Throwable $exception) {
            $this->logger->warning('Public cache read failed', ['message' => $exception->getMessage()]);

            return null;
        }

        return is_string($payload) ? self::decode($payload) : null;
    }

    public function put(string $key, array $value, int $ttlSeconds): void
    {
        try {
            $this->db->run(
                'INSERT INTO `nx_public_cache` (`cache_key`, `payload`, `expires_at`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `payload` = VALUES(`payload`), `expires_at` = VALUES(`expires_at`)',
                [self::hash($key), self::encode($value), $this->clock->now()->modify('+' . max(1, $ttlSeconds) . ' seconds')->format('Y-m-d H:i:s')],
            );
        } catch (Throwable $exception) {
            $this->logger->warning('Public cache write failed', ['message' => $exception->getMessage()]);
        }
    }

    public function forget(string $key): void
    {
        try {
            $this->db->run('DELETE FROM `nx_public_cache` WHERE `cache_key` = ?', [self::hash($key)]);
        } catch (Throwable $exception) {
            $this->logger->warning('Public cache delete failed', ['message' => $exception->getMessage()]);
        }
    }

    /** Removes expired entries (scheduler); returns their number. */
    public function prune(): int
    {
        return $this->db->run('DELETE FROM `nx_public_cache` WHERE `expires_at` <= ?', [$this->clock->nowString()])->rowCount();
    }

    public function driver(): string
    {
        return 'database';
    }

    private static function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    /**
     * @param array<mixed> $value
     */
    public static function encode(array $value): string
    {
        return (string) gzcompress(serialize($value), 1);
    }

    /**
     * @return array<mixed>|null
     */
    public static function decode(string $payload): ?array
    {
        $raw = @gzuncompress($payload);
        if (!is_string($raw)) {
            return null;
        }
        $value = @unserialize($raw, ['allowed_classes' => false, 'max_depth' => 64]);

        return is_array($value) ? $value : null;
    }
}
