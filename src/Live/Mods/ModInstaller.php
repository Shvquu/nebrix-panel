<?php

declare(strict_types=1);

namespace Nebrix\Live\Mods;

use Nebrix\Audit\AuditLogger;
use Nebrix\Cache\SecureCache;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Game\GameRepository;
use Nebrix\Integration\IntegrationException;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\IntegrationType;
use Nebrix\Integration\Pterodactyl\PterodactylClient;
use Nebrix\Provisioning\ServiceStateException;
use Nebrix\Service\Service;
use Nebrix\Settings\SettingsRepository;
use Psr\Log\LoggerInterface;

/**
 * One-click mod/plugin installer for Minecraft servers.
 *
 * Projects come from the public Modrinth API, filtered by the loader of
 * the server (its server software variant, else the game catalog) and its
 * Minecraft version (game catalog or the server's startup variable). Installing picks the newest release for both
 * and transfers its primary .jar into plugins/ or mods/ through the
 * Pterodactyl Client API:
 *
 * - "upload" (default): the panel downloads the file from the Modrinth CDN,
 *   checks its SHA-512 against Modrinth and writes it to the server;
 * - "pull": Wings downloads the CDN URL itself (no SHA-512 check by the
 *   panel); when the node refuses remote downloads, the panel falls back
 *   to "upload".
 *
 * Installed files are recorded in nx_service_mods; only those can be
 * removed through the panel.
 */
class ModInstaller
{
    /** Loader => compatible Modrinth loaders (Paper runs Spigot and Bukkit plugins, …). */
    public const LOADERS = [
        'paper' => ['paper', 'spigot', 'bukkit'],
        'purpur' => ['purpur', 'paper', 'spigot', 'bukkit'],
        'spigot' => ['spigot', 'bukkit'],
        'bukkit' => ['bukkit'],
        'folia' => ['folia'],
        'fabric' => ['fabric'],
        'quilt' => ['quilt', 'fabric'],
        'forge' => ['forge'],
        'neoforge' => ['neoforge'],
        // Proxies (server software variants): their own plugins.
        'velocity' => ['velocity'],
        'bungeecord' => ['bungeecord'],
        'waterfall' => ['waterfall', 'bungeecord'],
    ];
    public const LOADER_LABELS = [
        'paper' => 'Paper (plugins)', 'purpur' => 'Purpur (plugins)', 'spigot' => 'Spigot (plugins)', 'bukkit' => 'Bukkit (plugins)', 'folia' => 'Folia (plugins)',
        'fabric' => 'Fabric (mods)', 'quilt' => 'Quilt (mods)', 'forge' => 'Forge (mods)', 'neoforge' => 'NeoForge (mods)',
        'velocity' => 'Velocity (proxy plugins)', 'bungeecord' => 'BungeeCord (proxy plugins)', 'waterfall' => 'Waterfall (proxy plugins)',
    ];
    private const PLUGIN_LOADERS = ['paper', 'purpur', 'spigot', 'bukkit', 'folia', 'velocity', 'bungeecord', 'waterfall'];
    private const VERSION_VARIABLES = ['MINECRAFT_VERSION', 'MC_VERSION', 'VERSION', 'GAME_VERSION'];
    private const GAME_VERSION = '/^1\.\d{1,2}(\.\d{1,2})?$/';

    public function __construct(
        private readonly ModrinthClient $modrinth,
        private readonly IntegrationManager $integrations,
        private readonly GameRepository $games,
        private readonly Connection $db,
        private readonly SecureCache $cache,
        private readonly SettingsRepository $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
        private readonly \Nebrix\Game\GameVariantRepository $variants,
        private readonly ?\Nebrix\Game\SoftwareChangeService $software = null,
    ) {
    }

    /** No files are installed or removed while the server software is being changed (reinstall). */
    private function assertNoSoftwareChange(Service $service): void
    {
        if ($this->software?->running($service) === true) {
            throw new ServiceStateException('The server software is being changed. Please wait until it has finished.');
        }
    }

    public static function isGameVersion(string $version): bool
    {
        return preg_match(self::GAME_VERSION, $version) === 1;
    }

    /**
     * Installer settings of a server, or null when it is not offered: an
     * active Minecraft-type game with the installer switched on and a
     * loader, and a Pterodactyl server with the client API key.
     *
     * @return array{loader: string, loaders: list<string>, directory: string, game_version: string|null}|null
     */
    public function settingsFor(Service $service): ?array
    {
        if (!$service->isActive() || $service->category !== 'minecraft' || $service->integrationId === null || (string) $service->remote('identifier', '') === '') {
            return null;
        }
        $game = (int) ($service->attributes['game_id'] ?? 0) > 0 ? $this->games->find((int) $service->attributes['game_id']) : null;
        // The loader of the server software the service runs (a variant without one: no installer), else the game's.
        $variant = (int) ($service->attributes['game_variant_id'] ?? 0) > 0 ? $this->variants->find((int) $service->attributes['game_variant_id']) : null;
        $loader = $variant !== null ? (string) ($variant['mod_loader'] ?? '') : (is_array($game) ? (string) ($game['mod_loader'] ?? '') : '');
        if (!is_array($game) || (int) ($game['mods_enabled'] ?? 0) !== 1 || !isset(self::LOADERS[$loader])) {
            return null;
        }
        try {
            $integration = $this->integrations->get($service->integrationId);
        } catch (IntegrationException) {
            return null;
        }
        if ($integration->type !== IntegrationType::PTERODACTYL || !$integration->enabled || !$integration->hasSecret('client_api_key')) {
            return null;
        }
        $version = trim((string) ($game['mod_game_version'] ?? ''));

        return [
            'loader' => $loader,
            'loaders' => self::LOADERS[$loader],
            'directory' => in_array($loader, self::PLUGIN_LOADERS, true) ? 'plugins' : 'mods',
            'game_version' => self::isGameVersion($version) ? $version : $this->detectedVersion($service),
        ];
    }

    /**
     * @param array{loader: string, loaders: list<string>, directory: string, game_version: string|null} $settings
     * @return array{hits: list<array<string, mixed>>, total: int}
     *
     * @throws IntegrationException
     */
    public function search(array $settings, string $query, int $page): array
    {
        $key = 'modrinth-search:' . hash('sha256', json_encode([$settings['loaders'], $settings['game_version'], mb_strtolower(trim($query)), $page], JSON_THROW_ON_ERROR));
        $cached = $this->cache->get($key);
        $decoded = is_string($cached) ? json_decode($cached, true) : null;
        if (is_array($decoded) && isset($decoded['hits'], $decoded['total'])) {
            return $decoded;
        }
        $result = $this->modrinth->search(trim($query), $settings['loaders'], $settings['game_version'], max(0, $page - 1) * 20);
        $this->cache->put($key, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 600);

        return $result;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function installed(Service $service): array
    {
        return $this->db->fetchAll('SELECT * FROM `nx_service_mods` WHERE `service_id` = ? ORDER BY `title`, `id`', [$service->id]);
    }

    /**
     * Installs the newest release of a project for the server's loader and version.
     *
     * @return array{title: string, version: string, filename: string, verified: bool, dependencies: int}
     *
     * @throws ServiceStateException|IntegrationException
     */
    public function install(Service $service, string $projectId, ?int $actorId, ?string $ip): array
    {
        $settings = $this->settingsFor($service) ?? throw new ServiceStateException('The mod installer is not available for this server.');
        $this->assertNoSoftwareChange($service);
        $project = $this->modrinth->project($projectId);
        if ($project['server_side'] === 'unsupported') {
            throw new ServiceStateException('This project only runs on clients, not on servers.');
        }
        [$version, $file] = $this->pickVersion($this->modrinth->versions($projectId, $settings['loaders'], $settings['game_version']));
        $max = max(1, $this->settings->int('live.mods_max_mb')) * 1048576;
        if ($file['size'] > $max) {
            throw new ServiceStateException('The file is larger than allowed for the installer.');
        }

        $client = $this->client($service);
        $identifier = (string) $service->remote('identifier');
        $directory = '/' . $settings['directory'];

        return $this->db->withLock('nebrix-mods-' . $service->id, 10, function () use ($service, $settings, $project, $version, $file, $max, $client, $identifier, $directory, $actorId, $ip): array {
            $verified = false;
            $pulled = false;
            if ($this->settings->string('live.mods_transfer') === 'pull') {
                try {
                    $client->pullFile($identifier, $file['url'], $directory, $file['filename']);
                    $pulled = true;
                } catch (IntegrationException $exception) {
                    // Nodes can forbid remote downloads: transfer through the panel instead.
                    $status = $exception->httpStatus() ?? 0;
                    if ($status < 400 || $status >= 500) {
                        throw $exception;
                    }
                    $this->logger->info('Wings refused the remote download, uploading through the panel', ['service' => $service->id, 'message' => $exception->getMessage()]);
                }
            }
            if (!$pulled) {
                $client->writeFile($identifier, $directory, $file['filename'], $this->modrinth->download($file['url'], $file['sha512'], $max));
                $verified = true;
            }

            $now = $this->clock->nowString();
            $this->db->run(
                'INSERT INTO `nx_service_mods` (`service_id`, `project_id`, `project_slug`, `title`, `version_id`, `version_number`, `directory`, `filename`, `sha512`, `size`, `verified`, `installed_by`, `created_at`, `updated_at`)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE `project_id` = VALUES(`project_id`), `project_slug` = VALUES(`project_slug`), `title` = VALUES(`title`), `version_id` = VALUES(`version_id`),
                    `version_number` = VALUES(`version_number`), `sha512` = VALUES(`sha512`), `size` = VALUES(`size`), `verified` = VALUES(`verified`), `installed_by` = VALUES(`installed_by`), `updated_at` = VALUES(`updated_at`)',
                [$service->id, $project['project_id'], $project['slug'], $project['title'], $version['id'], $version['version_number'], $settings['directory'], $file['filename'], $file['sha512'], $file['size'], $verified ? 1 : 0, $actorId, $now, $now],
            );
            $this->audit->log($actorId, 'service.mod_installed', 'service', $service->id, [
                'project' => $project['project_id'], 'version' => $version['id'], 'file' => $settings['directory'] . '/' . $file['filename'], 'verified' => $verified,
            ], $ip);

            return ['title' => $project['title'], 'version' => $version['version_number'], 'filename' => $file['filename'], 'verified' => $verified, 'dependencies' => $version['dependencies']];
        });
    }

    /**
     * Removes a file the panel installed on this server.
     *
     * @throws ServiceStateException|IntegrationException
     */
    public function remove(Service $service, int $modId, ?int $actorId, ?string $ip): string
    {
        $row = $this->db->fetchOne('SELECT * FROM `nx_service_mods` WHERE `id` = ? AND `service_id` = ?', [$modId, $service->id])
            ?? throw new ServiceStateException('This file was not installed through the panel.');
        if ($this->settingsFor($service) === null) {
            throw new ServiceStateException('The mod installer is not available for this server.');
        }
        $this->assertNoSoftwareChange($service);
        try {
            $this->client($service)->deleteFile((string) $service->remote('identifier'), '/' . $row['directory'], (string) $row['filename']);
        } catch (IntegrationException $exception) {
            // Already deleted on the server: forget it here as well.
            if (!$exception->isNotFound()) {
                throw $exception;
            }
        }
        $this->db->delete('nx_service_mods', ['id' => (int) $row['id']]);
        $this->audit->log($actorId, 'service.mod_removed', 'service', $service->id, ['project' => $row['project_id'], 'file' => $row['directory'] . '/' . $row['filename']], $ip);

        return (string) $row['title'];
    }

    /**
     * Newest release (else newest version) with a usable primary file.
     *
     * @param list<array<string, mixed>> $versions
     * @return array{0: array{id: string, version_number: string, dependencies: int}, 1: array{url: string, filename: string, sha512: string, size: int}}
     *
     * @throws ServiceStateException
     */
    private function pickVersion(array $versions): array
    {
        usort($versions, static fn (array $a, array $b): int => [($b['version_type'] ?? '') === 'release', (string) ($b['date_published'] ?? '')] <=> [($a['version_type'] ?? '') === 'release', (string) ($a['date_published'] ?? '')]);
        foreach ($versions as $version) {
            $id = $version['id'] ?? null;
            if (!is_string($id) || !ModrinthClient::isId($id)) {
                continue;
            }
            $files = is_array($version['files'] ?? null) ? $version['files'] : [];
            usort($files, static fn (mixed $a, mixed $b): int => (int) (is_array($b) && ($b['primary'] ?? false)) <=> (int) (is_array($a) && ($a['primary'] ?? false)));
            foreach ($files as $file) {
                $sha512 = is_array($file) ? ($file['hashes']['sha512'] ?? null) : null;
                $filename = is_array($file) ? ($file['filename'] ?? null) : null;
                $url = is_array($file) ? ($file['url'] ?? null) : null;
                if (!is_string($sha512) || preg_match('/^[a-f0-9]{128}$/', $sha512) !== 1 || !is_string($filename) || !is_string($url)
                    || preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,123}\.jar$/', $filename) !== 1 || str_contains($filename, '..') || !ModrinthClient::isCdnUrl($url)) {
                    continue;
                }
                $required = 0;
                foreach (is_array($version['dependencies'] ?? null) ? $version['dependencies'] : [] as $dependency) {
                    $required += is_array($dependency) && ($dependency['dependency_type'] ?? '') === 'required' ? 1 : 0;
                }

                return [
                    ['id' => $id, 'version_number' => mb_substr((string) ($version['version_number'] ?? $id), 0, 64), 'dependencies' => $required],
                    ['url' => $url, 'filename' => $filename, 'sha512' => $sha512, 'size' => max(0, (int) ($file['size'] ?? 0))],
                ];
            }
        }

        throw new ServiceStateException('There is no version of this project for the server\'s loader and Minecraft version.');
    }

    /**
     * The server's Minecraft version from its startup variables (cached 10 minutes).
     */
    private function detectedVersion(Service $service): ?string
    {
        $key = 'mod-game-version:' . $service->id;
        $cached = $this->cache->get($key);
        if ($cached !== null) {
            return $cached !== '' ? $cached : null;
        }
        $version = '';
        try {
            $variables = $this->client($service)->startupVariables((string) $service->remote('identifier'));
            foreach (self::VERSION_VARIABLES as $name) {
                if (isset($variables[$name]) && self::isGameVersion(trim($variables[$name]))) {
                    $version = trim($variables[$name]);
                    break;
                }
            }
        } catch (IntegrationException $exception) {
            $this->logger->notice('Startup variables could not be read', ['service' => $service->id, 'message' => $exception->getMessage()]);
        }
        $this->cache->put($key, $version, 600);

        return $version !== '' ? $version : null;
    }

    private function client(Service $service): PterodactylClient
    {
        return $this->integrations->pterodactyl($this->integrations->get((int) $service->integrationId));
    }
}
