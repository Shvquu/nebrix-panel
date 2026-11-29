<?php

declare(strict_types=1);

namespace Nebrix\Dashboard;

use Nebrix\Cache\SecureCache;
use Nebrix\Catalog\ProductCategory;
use Nebrix\Core\Clock;
use Nebrix\Integration\IntegrationException;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Provisioning\ProvisionerRegistry;
use Nebrix\Server\Graphs\ResourceGraphs;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;
use Nebrix\Settings\SettingsRepository;

/**
 * Mini graphs (CPU and memory of the last hour) of the service cards.
 *
 * Servers (VPS/LXC): a summary of the resource graph data of the last hour
 * (ResourceGraphs, itself cached per server), reduced to POINTS averages.
 *
 * Game servers: Pterodactyl keeps no history, so the panel takes one
 * sample of the live values at most every SAMPLE_SECONDS while a card is
 * viewed and keeps the samples of the last hour in the encrypted cache.
 * The first request also stores the game server's primary allocation
 * ("IP:Port") with the service, so the card shows the address from then on.
 *
 * Summaries are cached for CACHE_SECONDS per service.
 */
class Sparklines
{
    public const POINTS = 20;
    private const CACHE_SECONDS = 60;
    private const SAMPLE_SECONDS = 180;
    private const WINDOW_SECONDS = 3600;
    private const ADDRESS_SECONDS = 86400;

    public function __construct(
        private readonly ResourceGraphs $graphs,
        private readonly ProvisionerRegistry $provisioners,
        private readonly IntegrationManager $integrations,
        private readonly ServiceRepository $services,
        private readonly SecureCache $cache,
        private readonly SettingsRepository $settings,
        private readonly Clock $clock,
    ) {
    }

    public function enabled(): bool
    {
        return $this->settings->bool('dashboard.sparklines');
    }

    /** Whether the card of the service has mini graphs (no remote request). */
    public function available(Service $service): bool
    {
        if (!$this->enabled()) {
            return false;
        }
        if ($service->category === ProductCategory::MINECRAFT) {
            return $service->isActive() && $this->provisioners->supportsService($service) && (string) ($service->remote['identifier'] ?? '') !== '';
        }

        return $this->graphs->available($service);
    }

    /**
     * @return array{points: int, cpu: list<float|null>, mem: list<float|null>, cpu_now: float|null, mem_now: float|null, address: string|null}
     *
     * @throws IntegrationException when the remote system cannot be read
     */
    public function summary(Service $service): array
    {
        $key = 'dash-sparkline:' . $service->id;
        $cached = $this->cache->get($key);
        if ($cached !== null) {
            $decoded = json_decode($cached, true);
            if (is_array($decoded) && isset($decoded['cpu'], $decoded['mem'])) {
                /** @var array{points: int, cpu: list<float|null>, mem: list<float|null>, cpu_now: float|null, mem_now: float|null, address: string|null} $decoded */
                return $decoded;
            }
        }

        $summary = $service->category === ProductCategory::MINECRAFT ? $this->gameServer($service) : $this->server($service);
        $this->cache->put($key, json_encode($summary, JSON_THROW_ON_ERROR), self::CACHE_SECONDS);

        return $summary;
    }

    /**
     * @return array{points: int, cpu: list<float|null>, mem: list<float|null>, cpu_now: float|null, mem_now: float|null, address: string|null}
     *
     * @throws IntegrationException
     */
    private function server(Service $service): array
    {
        $points = $this->graphs->data($service, 'hour')['points'];
        if ($points === []) {
            return self::result([], [], null);
        }
        $end = max(array_map(static fn (array $p): int => $p['t'], $points));
        $start = $end - self::WINDOW_SECONDS;
        $width = self::WINDOW_SECONDS / self::POINTS;
        $buckets = array_fill(0, self::POINTS, ['cpu' => [], 'mem' => []]);
        foreach ($points as $point) {
            if ($point['t'] <= $start) {
                continue;
            }
            $index = min(self::POINTS - 1, (int) floor(($point['t'] - $start - 1) / $width));
            if ($point['cpu'] !== null) {
                $buckets[$index]['cpu'][] = $point['cpu'];
            }
            if ($point['mem'] !== null && $point['maxmem'] !== null && $point['maxmem'] > 0) {
                $buckets[$index]['mem'][] = min(100.0, max(0.0, $point['mem'] / $point['maxmem'] * 100));
            }
        }
        $average = static fn (array $values): ?float => $values === [] ? null : round(array_sum($values) / count($values), 1);

        return self::result(
            array_map(static fn (array $b): ?float => $average($b['cpu']), $buckets),
            array_map(static fn (array $b): ?float => $average($b['mem']), $buckets),
            null,
        );
    }

    /**
     * @return array{points: int, cpu: list<float|null>, mem: list<float|null>, cpu_now: float|null, mem_now: float|null, address: string|null}
     *
     * @throws IntegrationException
     */
    private function gameServer(Service $service): array
    {
        $now = $this->clock->now()->getTimestamp();
        $key = 'dash-samples:' . $service->id;
        $samples = json_decode((string) $this->cache->get($key), true);
        $samples = is_array($samples) ? array_values(array_filter($samples, static fn (mixed $s): bool => is_array($s) && isset($s['t']) && (int) $s['t'] > $now - self::WINDOW_SECONDS)) : [];

        $last = $samples === [] ? 0 : (int) $samples[count($samples) - 1]['t'];
        if ($now - $last >= self::SAMPLE_SECONDS) {
            $status = $this->provisioners->for($service->category)->status($service);
            if (!isset($status['cpu_percent'])) {
                throw new IntegrationException('The game panel reports no live values (client API not configured).');
            }
            // Share of the server's CPU limit (Pterodactyl: 100 = one core; 0 = unlimited).
            $limit = (int) $service->config('cpu_percent', 0);
            $cpu = (float) $status['cpu_percent'];
            $cpu = $limit > 0 ? $cpu / $limit * 100 : $cpu;
            $total = (int) ($status['memory_total'] ?? 0);
            $samples[] = [
                't' => $now,
                'cpu' => round(min(100.0, max(0.0, $cpu)), 1),
                'mem' => $total > 0 ? round(min(100.0, max(0.0, (int) ($status['memory_used'] ?? 0) / $total * 100)), 1) : null,
            ];
            $samples = array_slice($samples, -self::POINTS);
            $this->cache->put($key, json_encode($samples, JSON_THROW_ON_ERROR), self::WINDOW_SECONDS + self::SAMPLE_SECONDS);
        }

        return self::result(
            array_map(static fn (array $s): ?float => isset($s['cpu']) ? (float) $s['cpu'] : null, $samples),
            array_map(static fn (array $s): ?float => isset($s['mem']) ? (float) $s['mem'] : null, $samples),
            $this->gameAddress($service),
        );
    }

    /**
     * The primary allocation of a game server ("IP:Port" or "alias:Port"),
     * read from the Application API at most once a day and stored with the
     * service (remote "address"). The server must still be the service's
     * own (same identifier), otherwise nothing is stored.
     */
    private function gameAddress(Service $service): ?string
    {
        $stored = is_string($service->remote['address'] ?? null) ? $service->remote['address'] : null;
        if ($stored !== null && (int) ($service->remote['address_at'] ?? 0) > $this->clock->now()->getTimestamp() - self::ADDRESS_SECONDS) {
            return $stored;
        }
        $serverId = (int) ($service->remote['server_id'] ?? 0);
        if ($serverId <= 0 || $service->integrationId === null) {
            return $stored;
        }
        try {
            $server = $this->integrations->pterodactyl($this->integrations->get($service->integrationId))->server($serverId);
        } catch (IntegrationException) {
            return $stored; // the address is optional; the caller logs failures of the live values
        }
        if ((string) ($server['identifier'] ?? '') !== (string) ($service->remote['identifier'] ?? '')) {
            return $stored;
        }
        $address = null;
        foreach ($server['relationships']['allocations']['data'] ?? [] as $allocation) {
            $attributes = is_array($allocation['attributes'] ?? null) ? $allocation['attributes'] : [];
            if ((int) ($attributes['id'] ?? 0) === (int) ($server['allocation'] ?? -1)) {
                $host = trim((string) (($attributes['alias'] ?? '') !== '' ? $attributes['alias'] : ($attributes['ip'] ?? '')));
                $port = (int) ($attributes['port'] ?? 0);
                if ($host !== '' && $port > 0 && $port < 65536 && preg_match('/^[A-Za-z0-9.:-]{1,120}$/', $host) === 1) {
                    $address = (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $port;
                }
            }
        }
        $this->services->mergeRemote($service->id, ['address' => $address, 'address_at' => $this->clock->now()->getTimestamp()]);

        return $address;
    }

    /**
     * @param list<float|null> $cpu
     * @param list<float|null> $mem
     * @return array{points: int, cpu: list<float|null>, mem: list<float|null>, cpu_now: float|null, mem_now: float|null, address: string|null}
     */
    private static function result(array $cpu, array $mem, ?string $address): array
    {
        $lastValue = static function (array $values): ?float {
            for ($i = count($values) - 1; $i >= 0; $i--) {
                if ($values[$i] !== null) {
                    return $values[$i];
                }
            }

            return null;
        };

        return ['points' => max(count($cpu), count($mem)), 'cpu' => $cpu, 'mem' => $mem, 'cpu_now' => $lastValue($cpu), 'mem_now' => $lastValue($mem), 'address' => $address];
    }
}
