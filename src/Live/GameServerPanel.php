<?php

declare(strict_types=1);

namespace Nebrix\Live;

use Nebrix\Auth\User;
use Nebrix\Cache\SecureCache;
use Nebrix\Game\GameRepository;
use Nebrix\Integration\IntegrationException;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;
use Psr\Log\LoggerInterface;

/**
 * Data of the game server section on the customer service page
 * (customer/services/_game_server.twig): "Play now" (connection address,
 * game, status query) and the links to the console and the mod installer.
 *
 * The connection address is the primary allocation of the Pterodactyl
 * server. It is read once through the Application API and kept in the
 * service's remote state (allocation_ip, allocation_alias,
 * allocation_port); a failed lookup is retried after 5 minutes at most.
 */
class GameServerPanel
{
    public function __construct(
        private readonly GameConsole $console,
        private readonly ServiceAccess $access,
        private readonly GameRepository $games,
        private readonly GameQuery $query,
        private readonly IntegrationManager $integrations,
        private readonly ServiceRepository $services,
        private readonly SecureCache $cache,
        private readonly LoggerInterface $logger,
        private readonly Mods\ModInstaller $mods,
        private readonly \Nebrix\Game\SoftwareChangeService $software,
    ) {
    }

    /**
     * @return array<string, mixed>|null null for other services
     */
    public function forPage(Service $service, User $user): ?array
    {
        if ($service->category !== 'minecraft') {
            return null;
        }
        $game = $this->game($service);
        $address = $service->isActive() ? $this->address($service) : null;
        $queryable = $address !== null && $game !== null && $game['query'] !== null;
        $canManage = $this->access->mayManage($user, $service);

        return [
            'console' => $this->console->supports($service),
            'can_command' => $canManage,
            // Mod/plugin installer: managers only.
            'mods' => $canManage && $this->mods->settingsFor($service) !== null,
            // "Change software" (games area): managers only.
            'software_change' => $canManage && $this->software->supports($service),
            'game' => $game,
            'address' => $address,
            'query' => $queryable ? $this->query->cached($service->id, $address, (string) $game['query'], (int) $game['offset']) : null,
            'query_url' => $queryable ? '/services/' . $service->id . '/play-status' : null,
        ];
    }

    /**
     * Status query of the service's own game server (cached 30 s).
     *
     * @return array<string, mixed>|null null when the game has no query or the address is unknown
     */
    public function status(Service $service): ?array
    {
        $game = $this->game($service);
        $address = $service->isActive() ? $this->address($service) : null;
        if ($game === null || $game['query'] === null || $address === null) {
            return null;
        }

        return $this->query->status($service->id, $address, (string) $game['query'], (int) $game['offset']);
    }

    /**
     * The game of the service: name as ordered, cover while the game is active, query settings.
     *
     * @return array{name: string, image: string|null, query: string|null, offset: int}|null
     */
    public function game(Service $service): ?array
    {
        $gameId = (int) ($service->attributes['game_id'] ?? 0);
        $row = $gameId > 0 ? $this->games->find($gameId) : null;
        $name = (string) ($service->attributes['game_name'] ?? ($row['name'] ?? ''));
        if ($row === null && $name === '') {
            return null;
        }
        $protocol = is_string($row['query_protocol'] ?? null) && isset(GameQuery::PROTOCOLS[$row['query_protocol']]) ? $row['query_protocol'] : null;

        return [
            'name' => $name,
            'image' => $row !== null && (int) $row['is_active'] === 1 && is_string($row['image'] ?? null) && $row['image'] !== '' ? (string) $row['image'] : null,
            'query' => $protocol,
            'offset' => (int) ($row['query_port_offset'] ?? 0),
        ];
    }

    /**
     * Primary allocation of the server: address for players and query target.
     *
     * @return array{ip: string, alias: string|null, port: int, display: string}|null
     */
    public function address(Service $service): ?array
    {
        $remote = $service->remote;
        if (!isset($remote['allocation_ip'], $remote['allocation_port'])) {
            $remote = $this->lookup($service);
            if ($remote === null) {
                return null;
            }
        }
        $ip = (string) $remote['allocation_ip'];
        $alias = is_string($remote['allocation_alias'] ?? null) && preg_match('/^[A-Za-z0-9.:-]{1,253}$/', $remote['allocation_alias']) === 1 ? $remote['allocation_alias'] : null;
        $port = (int) $remote['allocation_port'];
        if (filter_var($ip, FILTER_VALIDATE_IP) === false || $port < 1 || $port > 65535) {
            return null;
        }
        $host = $alias ?? (in_array($ip, ['0.0.0.0', '::'], true) ? null : $ip);
        if ($host === null) {
            return null;
        }

        return [
            'ip' => $ip,
            'alias' => $alias,
            'port' => $port,
            'display' => (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $port,
        ];
    }

    /**
     * Reads the primary allocation from Pterodactyl and keeps it with the service.
     *
     * @return array<string, mixed>|null the updated remote state
     */
    private function lookup(Service $service): ?array
    {
        $serverId = (int) $service->remote('server_id', 0);
        $missKey = 'game-address-miss:' . $service->id;
        if ($serverId < 1 || $service->integrationId === null || $this->cache->get($missKey) !== null) {
            return null;
        }
        try {
            $server = $this->integrations->pterodactyl($this->integrations->get($service->integrationId))->server($serverId);
        } catch (IntegrationException $exception) {
            $this->logger->notice('Game server address could not be read', ['service' => $service->id, 'message' => $exception->getMessage()]);
            $this->cache->put($missKey, '1', 300);

            return null;
        }
        $primary = (int) ($server['allocation'] ?? 0);
        $chosen = null;
        foreach ($server['relationships']['allocations']['data'] ?? [] as $item) {
            $allocation = is_array($item) ? ($item['attributes'] ?? null) : null;
            if (is_array($allocation) && ($chosen === null || (int) ($allocation['id'] ?? 0) === $primary)) {
                $chosen = $allocation;
            }
        }
        if ($chosen === null || filter_var($chosen['ip'] ?? null, FILTER_VALIDATE_IP) === false || (int) ($chosen['port'] ?? 0) < 1) {
            $this->cache->put($missKey, '1', 300);

            return null;
        }
        $values = [
            'allocation_ip' => (string) $chosen['ip'],
            'allocation_alias' => is_string($chosen['ip_alias'] ?? null) && $chosen['ip_alias'] !== '' ? mb_substr($chosen['ip_alias'], 0, 253) : null,
            'allocation_port' => (int) $chosen['port'],
        ];
        $this->services->mergeRemote($service->id, $values);

        return $values + $service->remote;
    }
}
