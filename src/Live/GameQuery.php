<?php

declare(strict_types=1);

namespace Nebrix\Live;

use Nebrix\Cache\SecureCache;
use Nebrix\Live\Query\MinecraftPing;
use Nebrix\Live\Query\QueryException;
use Nebrix\Live\Query\SourceQuery;
use Nebrix\Security\UnsafeUrlException;
use Nebrix\Security\UrlGuard;
use Psr\Log\LoggerInterface;

/**
 * Player count and version of a game server, asked by the panel itself:
 * Minecraft Server List Ping (TCP) or Steam A2S_INFO (UDP).
 *
 * The target is always the service's own allocation as recorded from
 * Pterodactyl (never an address from the request): the IP – or, for
 * 0.0.0.0 allocations, the alias – passes the URL guard (no metadata,
 * link-local or multicast ranges; loopback only with
 * INTEGRATIONS_ALLOW_LOOPBACK), the port is the game port plus the game's
 * offset. Each query has a hard timeout of 1.5 s; results (also failures)
 * are cached for 30 s, so page views do not multiply queries.
 */
class GameQuery
{
    public const PROTOCOLS = ['minecraft' => 'Minecraft (Server List Ping)', 'source' => 'Steam / Source (A2S_INFO)'];
    public const CACHE_SECONDS = 30;

    private float $timeout = 1.5;

    public function __construct(
        private readonly UrlGuard $guard,
        private readonly SecureCache $cache,
        private readonly LoggerInterface $logger,
        private readonly MinecraftPing $minecraft,
        private readonly SourceQuery $source,
    ) {
    }

    /** A copy with a shorter timeout (tests). */
    public function withTimeout(float $seconds): self
    {
        $copy = clone $this;
        $copy->timeout = max(0.05, min(1.5, $seconds));

        return $copy;
    }

    /**
     * The cached result, without querying (initial page render).
     *
     * @param array{ip: string, alias: string|null, port: int} $address
     * @return array<string, mixed>|null
     */
    public function cached(int $serviceId, array $address, string $protocol, int $offset): ?array
    {
        $value = $this->cache->get($this->key($serviceId, $address, $protocol, $offset));
        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array{ip: string, alias: string|null, port: int} $address
     * @return array<string, mixed> reachable, players, max_players, version, motd, latency_ms
     */
    public function status(int $serviceId, array $address, string $protocol, int $offset): array
    {
        $cached = $this->cached($serviceId, $address, $protocol, $offset);
        if ($cached !== null) {
            return $cached;
        }

        $result = ['reachable' => false];
        $port = $address['port'] + $offset;
        $ip = $this->target($serviceId, $address);
        if ($ip !== null && $port >= 1 && $port <= 65535 && isset(self::PROTOCOLS[$protocol])) {
            try {
                $answer = $protocol === 'minecraft'
                    ? $this->minecraft->query($ip, $port, $this->timeout)
                    : $this->source->query($ip, $port, $this->timeout);
                $result = ['reachable' => true] + $answer;
            } catch (QueryException $exception) {
                $this->logger->debug('Game server query failed', ['service' => $serviceId, 'protocol' => $protocol, 'message' => $exception->getMessage()]);
            }
        }
        $this->cache->put($this->key($serviceId, $address, $protocol, $offset), json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), self::CACHE_SECONDS);

        return $result;
    }

    /**
     * @param array{ip: string, alias: string|null, port: int} $address
     */
    private function target(int $serviceId, array $address): ?string
    {
        try {
            if (filter_var($address['ip'], FILTER_VALIDATE_IP) !== false && !in_array($address['ip'], ['0.0.0.0', '::'], true)) {
                $this->guard->assertAllowedIp($address['ip']);

                return $address['ip'];
            }
            if (is_string($address['alias']) && $address['alias'] !== '') {
                return $this->guard->validateHost($address['alias']);
            }
        } catch (UnsafeUrlException $exception) {
            $this->logger->notice('Game server query target refused', ['service' => $serviceId, 'message' => $exception->getMessage()]);
        }

        return null;
    }

    /**
     * @param array{ip: string, alias: string|null, port: int} $address
     */
    private function key(int $serviceId, array $address, string $protocol, int $offset): string
    {
        return 'game-query:' . $serviceId . ':' . $protocol . ':' . $address['ip'] . ':' . ($address['port'] + $offset);
    }
}
