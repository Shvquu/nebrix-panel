<?php

declare(strict_types=1);

namespace Nebrix\Integration\Pterodactyl;

use Nebrix\Integration\HealthResult;
use Nebrix\Integration\Http\ApiClient;
use Nebrix\Integration\IntegrationException;

/**
 * Pterodactyl Application API (/api/application) and, when a root-admin
 * client key is configured, the Client API (/api/client) for live
 * resources, power signals and backups.
 *
 * External IDs (users: "nebrix-user-<id>", servers: "nebrix-service-<id>")
 * make provisioning idempotent: before creating anything the client looks
 * the object up by its external ID.
 *
 * Works with Pterodactyl 1.x and 2.0. 2.0 removed the nest endpoints of the
 * Application API (eggs are grouped by tags and read through
 * /api/application/eggs); servers, users, nodes and the Client API keep
 * their paths. The generation is detected once per client (GET
 * /api/application/eggs exists only on 2.0) unless it is set in the
 * integration.
 */
class PterodactylClient
{
    private const POWER_SIGNALS = ['start', 'stop', 'restart', 'kill'];

    public const VERSION_AUTO = 'auto';

    private ?int $generation = null;

    public function __construct(
        private readonly ApiClient $application,
        private readonly ?ApiClient $client,
        private readonly string $version = self::VERSION_AUTO,
    ) {
    }

    /**
     * Major version of the panel's Application API: 1 or 2.
     *
     * @throws IntegrationException when the panel cannot be reached
     */
    public function generation(): int
    {
        if (in_array($this->version, ['1', '2'], true)) {
            return (int) $this->version;
        }
        if ($this->generation !== null) {
            return $this->generation;
        }
        try {
            $this->application->request('GET', '/api/application/eggs', ['query' => ['per_page' => 1], 'action' => 'eggs.probe']);
            $this->generation = 2;
        } catch (IntegrationException $exception) {
            // 1.x has no top-level egg route: 404 (or 405) means the nest-based API.
            if (!in_array($exception->httpStatus(), [404, 405], true)) {
                throw $exception;
            }
            $this->generation = 1;
        }

        return $this->generation;
    }

    public function hasClientApi(): bool
    {
        return $this->client !== null;
    }

    public function healthCheck(): HealthResult
    {
        try {
            $nodes = $this->nodes();
        } catch (IntegrationException $exception) {
            return HealthResult::down($exception->getMessage());
        }

        try {
            $generation = $this->generation();
        } catch (IntegrationException $exception) {
            return HealthResult::degraded('Nodes are reachable, but the egg API is not: ' . $exception->getMessage());
        }
        $message = sprintf('Pterodactyl %s · %d node(s) available%s', $generation === 2 ? '2.x' : '1.x', count($nodes), $this->client === null ? ' (client API key not configured)' : '');

        return $nodes === [] ? HealthResult::degraded($message) : HealthResult::healthy($message, ['nodes' => $nodes]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function nodes(): array
    {
        return $this->list('/api/application/nodes', 'nodes.list');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function locations(): array
    {
        return $this->list('/api/application/locations', 'locations.list');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function nests(): array
    {
        return $this->list('/api/application/nests', 'nests.list');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function eggs(int $nestId): array
    {
        return $this->list('/api/application/nests/' . $this->id($nestId) . '/eggs', 'eggs.list');
    }

    /**
     * Eggs with their details for the game catalog (Admin → Games → server
     * software): 1.x lists the eggs of one nest, 2.0 every egg of the panel.
     * Texts are cut to a safe length, Docker images that are not plain
     * image references are dropped.
     *
     * @return list<array{id: int, nest_id: int|null, name: string, description: string, docker_images: array<string, string>, startup: string, variables: list<array{env: string, name: string, default: string}>}>
     */
    public function eggCatalog(?int $nestId): array
    {
        if ($this->generation() === 2) {
            $path = '/api/application/eggs';
        } elseif ($nestId === null || $nestId < 1) {
            throw new IntegrationException('Pterodactyl 1.x needs the nest of the eggs.');
        } else {
            $path = '/api/application/nests/' . $this->id($nestId) . '/eggs';
        }
        $eggs = [];
        foreach ($this->list($path, 'eggs.catalog', ['include' => 'variables']) as $attributes) {
            $id = (int) ($attributes['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $images = [];
            if (is_array($attributes['docker_images'] ?? null)) {
                foreach ($attributes['docker_images'] as $label => $image) {
                    if (is_string($image) && self::isImage($image)) {
                        $images[is_string($label) && $label !== '' ? self::text($label, 100) : $image] = $image;
                    }
                }
            }
            $single = $attributes['docker_image'] ?? null;
            if ($images === [] && is_string($single) && self::isImage($single)) {
                $images[$single] = $single;
            }
            $variables = [];
            foreach ($attributes['relationships']['variables']['data'] ?? [] as $variable) {
                $variable = is_array($variable) ? ($variable['attributes'] ?? null) : null;
                if (is_array($variable) && is_string($variable['env_variable'] ?? null) && preg_match('/^[A-Za-z0-9_]{1,191}$/', $variable['env_variable']) === 1) {
                    $variables[] = [
                        'env' => $variable['env_variable'],
                        'name' => self::text((string) ($variable['name'] ?? ''), 191),
                        'default' => self::text((string) ($variable['default_value'] ?? ''), 191),
                    ];
                }
            }
            $eggs[] = [
                'id' => $id,
                'nest_id' => $this->generation() === 2 ? null : (int) ($attributes['nest'] ?? $nestId),
                'name' => self::text((string) ($attributes['name'] ?? ''), 191),
                'description' => self::text((string) ($attributes['description'] ?? ''), 1000),
                'docker_images' => $images,
                'startup' => self::text((string) ($attributes['startup'] ?? ''), 2000),
                'variables' => $variables,
            ];
        }

        return $eggs;
    }

    /** A Docker image reference (registry/name:tag or @digest), nothing else. */
    public static function isImage(string $image): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._\/:@-]{0,254}$/', $image) === 1;
    }

    /** Text from the panel without control characters, cut to a length. */
    private static function text(string $text, int $length): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', $text)), 0, $length);
    }

    /**
     * Changes the egg, startup command, image and variables of a server
     * (Application API). Without skip_scripts the egg's install script runs
     * at the next reinstall.
     *
     * @param array<string, string> $environment
     */
    public function updateStartup(int $id, int $eggId, string $startup, string $image, array $environment): void
    {
        if (!self::isImage($image)) {
            throw new IntegrationException('Invalid Docker image.');
        }
        $this->application->request('PATCH', '/api/application/servers/' . $this->id($id) . '/startup', [
            'json' => ['egg' => $this->id($eggId), 'startup' => $startup, 'image' => $image, 'environment' => $environment === [] ? new \stdClass() : $environment, 'skip_scripts' => false],
            'action' => 'servers.startup',
        ]);
    }

    /** Reinstalls a server (runs the egg's install script again). */
    public function reinstallServer(int $id): void
    {
        $this->application->request('POST', '/api/application/servers/' . $this->id($id) . '/reinstall', ['action' => 'servers.reinstall']);
    }

    /**
     * Docker image, startup command and variable defaults of an egg. 1.x
     * needs the egg's nest; 2.0 addresses eggs directly.
     *
     * @return array{docker_image: string, startup: string, variables: array<string, string>, editable: list<string>}
     */
    public function egg(?int $nestId, int $eggId): array
    {
        if ($this->generation() === 2) {
            $path = '/api/application/eggs/' . $this->id($eggId);
        } elseif ($nestId === null || $nestId < 1) {
            throw new IntegrationException('Pterodactyl 1.x needs the nest ID of the egg (product setting "Nest ID").');
        } else {
            $path = '/api/application/nests/' . $this->id($nestId) . '/eggs/' . $this->id($eggId);
        }
        $response = $this->application->request('GET', $path, ['query' => ['include' => 'variables'], 'action' => 'eggs.show']);
        $attributes = $this->attributes($response['json']);

        $variables = [];
        $editable = [];
        foreach ($attributes['relationships']['variables']['data'] ?? [] as $variable) {
            $variableAttributes = $variable['attributes'] ?? [];
            if (isset($variableAttributes['env_variable'])) {
                $variables[(string) $variableAttributes['env_variable']] = (string) ($variableAttributes['default_value'] ?? '');
                // Variables the server owner may change in the panel.
                if (($variableAttributes['user_editable'] ?? false) === true || ($variableAttributes['user_editable'] ?? null) === 1) {
                    $editable[] = (string) $variableAttributes['env_variable'];
                }
            }
        }

        // A single image ("docker_image") or, on newer panels, a map of images ("docker_images"): the first one is the default.
        $image = (string) ($attributes['docker_image'] ?? '');
        if ($image === '' && is_array($attributes['docker_images'] ?? null) && $attributes['docker_images'] !== []) {
            $image = (string) reset($attributes['docker_images']);
        }

        return [
            'docker_image' => $image,
            'startup' => (string) ($attributes['startup'] ?? ''),
            'variables' => $variables,
            'editable' => $editable,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findUserByExternalId(string $externalId): ?array
    {
        return $this->findByExternalId('/api/application/users/external/', $externalId, 'users.find');
    }

    /**
     * @param array{email: string, username: string, first_name: string, last_name: string, external_id: string, password: string} $data
     * @return array<string, mixed>
     */
    public function createUser(array $data): array
    {
        return $this->attributes($this->application->request('POST', '/api/application/users', ['json' => $data, 'action' => 'users.create'])['json']);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findServerByExternalId(string $externalId): ?array
    {
        return $this->findByExternalId('/api/application/servers/external/', $externalId, 'servers.find');
    }

    /**
     * @return array<string, mixed>
     */
    public function server(int $id): array
    {
        return $this->attributes($this->application->request('GET', '/api/application/servers/' . $this->id($id), ['query' => ['include' => 'allocations'], 'action' => 'servers.show'])['json']);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createServer(array $data): array
    {
        return $this->attributes($this->application->request('POST', '/api/application/servers', ['json' => $data, 'action' => 'servers.create'])['json']);
    }

    public function suspendServer(int $id): void
    {
        $this->application->request('POST', '/api/application/servers/' . $this->id($id) . '/suspend', ['action' => 'servers.suspend']);
    }

    public function unsuspendServer(int $id): void
    {
        $this->application->request('POST', '/api/application/servers/' . $this->id($id) . '/unsuspend', ['action' => 'servers.unsuspend']);
    }

    public function deleteServer(int $id): void
    {
        $this->application->request('DELETE', '/api/application/servers/' . $this->id($id), ['action' => 'servers.delete']);
    }

    /**
     * @param array<string, mixed> $data allocation, memory, swap, disk, io, cpu, feature_limits
     */
    public function updateBuild(int $id, array $data): void
    {
        $this->application->request('PATCH', '/api/application/servers/' . $this->id($id) . '/build', ['json' => $data, 'action' => 'servers.build']);
    }

    /**
     * Live resources via the Client API.
     *
     * @return array<string, mixed>
     */
    public function resources(string $identifier): array
    {
        if ($this->client === null) {
            throw new IntegrationException('The client API key is not configured.');
        }

        return $this->attributes($this->client->request('GET', '/api/client/servers/' . $this->identifier($identifier) . '/resources', ['action' => 'client.resources'])['json']);
    }

    /**
     * Panel-side state of a server (Client API): null when it is ready,
     * otherwise e.g. "installing", "install_failed", "reinstall_failed",
     * "suspended" or "restoring_backup" (see taskOutcome()).
     */
    public function serverStatus(string $identifier): ?string
    {
        $attributes = $this->attributes($this->clientApi()->request('GET', '/api/client/servers/' . $this->identifier($identifier), ['action' => 'client.servers.show'])['json']);
        $status = $attributes['status'] ?? null;
        if (!is_string($status) && ($attributes['is_installing'] ?? false) === true) {
            $status = 'installing';
        }

        return is_string($status) && $status !== '' ? mb_substr($status, 0, 40) : null;
    }

    /**
     * Outcome of a task that runs on the panel (install, reinstall, backup
     * restore), read from the server status of Pterodactyl's server model:
     * no status = done; "installing" or "restoring_backup" = still running;
     * "install_failed" or "reinstall_failed" = failed; anything else (e.g.
     * "suspended", values of newer panels) = not done – callers keep
     * waiting until their own expiry.
     *
     * @return bool|null true = done, false = failed, null = not done yet
     */
    public static function taskOutcome(?string $status): ?bool
    {
        return match ($status) {
            null, '' => true,
            'install_failed', 'reinstall_failed' => false,
            default => null,
        };
    }

    /**
     * Console WebSocket of a server (Client API): the Wings socket URL and
     * a short-lived token (JWT, about 10 minutes) for its "auth" message.
     * Only the console proxy uses them; they never reach the browser.
     *
     * @return array{socket: string, token: string}
     */
    public function websocket(string $identifier): array
    {
        $json = $this->clientApi()->request('GET', '/api/client/servers/' . $this->identifier($identifier) . '/websocket', ['action' => 'client.websocket'])['json'];
        $data = is_array($json) && is_array($json['data'] ?? null) ? $json['data'] : [];
        $socket = is_string($data['socket'] ?? null) ? $data['socket'] : '';
        $token = is_string($data['token'] ?? null) ? $data['token'] : '';
        if (preg_match('#^wss?://[^\s/?\#@]+/api/servers/[a-f0-9-]{36}/ws$#i', $socket) !== 1 || preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*$/', $token) !== 1) {
            throw new IntegrationException('Pterodactyl did not return valid console credentials.');
        }

        return ['socket' => $socket, 'token' => $token];
    }

    /**
     * Startup variables of a server (Client API): env name => current value.
     *
     * @return array<string, string>
     */
    public function startupVariables(string $identifier): array
    {
        $json = $this->clientApi()->request('GET', '/api/client/servers/' . $this->identifier($identifier) . '/startup', ['action' => 'client.startup'])['json'];
        $variables = [];
        foreach (is_array($json) && is_array($json['data'] ?? null) ? $json['data'] : [] as $item) {
            $attributes = is_array($item) ? ($item['attributes'] ?? null) : null;
            if (is_array($attributes) && is_string($attributes['env_variable'] ?? null)) {
                $value = $attributes['server_value'] ?? $attributes['default_value'] ?? '';
                $variables[$attributes['env_variable']] = is_scalar($value) ? mb_substr((string) $value, 0, 191) : '';
            }
        }

        return $variables;
    }

    /**
     * Lets Wings download a file into a directory of the server (Client API
     * "pull"; refused when the node disallows remote downloads).
     */
    public function pullFile(string $identifier, string $url, string $directory, string $filename): void
    {
        $this->clientApi()->request('POST', '/api/client/servers/' . $this->identifier($identifier) . '/files/pull', [
            'json' => ['url' => $url, 'directory' => $this->filePath($directory), 'filename' => $this->fileName($filename), 'use_header' => false, 'foreground' => true],
            'action' => 'client.files.pull',
        ]);
    }

    /** Writes a file of the server (Client API, raw body). */
    public function writeFile(string $identifier, string $directory, string $filename, string $contents): void
    {
        $this->clientApi()->request('POST', '/api/client/servers/' . $this->identifier($identifier) . '/files/write', [
            'query' => ['file' => $this->filePath($directory) . '/' . $this->fileName($filename)],
            'body' => $contents,
            'headers' => ['Content-Type' => 'application/octet-stream'],
            'action' => 'client.files.write',
        ]);
    }

    /** Deletes files in one directory of the server (Client API). */
    public function deleteFile(string $identifier, string $directory, string $filename): void
    {
        $this->clientApi()->request('POST', '/api/client/servers/' . $this->identifier($identifier) . '/files/delete', [
            'json' => ['root' => $this->filePath($directory), 'files' => [$this->fileName($filename)]],
            'action' => 'client.files.delete',
        ]);
    }

    /** A fixed top-level directory such as "/plugins" (no traversal). */
    private function filePath(string $directory): string
    {
        if (preg_match('#^/[a-z]{1,20}$#', $directory) !== 1) {
            throw new IntegrationException('Invalid directory.');
        }

        return $directory;
    }

    private function fileName(string $filename): string
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,127}$/', $filename) !== 1 || str_contains($filename, '..')) {
            throw new IntegrationException('Invalid file name.');
        }

        return $filename;
    }

    public function power(string $identifier, string $signal): void
    {
        if ($this->client === null) {
            throw new IntegrationException('The client API key is not configured.');
        }
        if (!in_array($signal, self::POWER_SIGNALS, true)) {
            throw new IntegrationException('Unsupported power signal.');
        }

        $this->client->request('POST', '/api/client/servers/' . $this->identifier($identifier) . '/power', ['json' => ['signal' => $signal], 'action' => 'client.power.' . $signal]);
    }

    /**
     * Backups of a server (Client API).
     *
     * @return list<array{uuid: string, name: string, bytes: int, created_at: string, completed: bool, successful: bool, locked: bool}>
     */
    public function backups(string $identifier): array
    {
        $json = $this->clientApi()->request('GET', '/api/client/servers/' . $this->identifier($identifier) . '/backups', ['query' => ['per_page' => 100], 'action' => 'client.backups.list'])['json'];
        $backups = [];
        foreach (is_array($json) ? ($json['data'] ?? []) : [] as $item) {
            $attributes = is_array($item) ? ($item['attributes'] ?? null) : null;
            if (!is_array($attributes) || !is_string($attributes['uuid'] ?? null) || !self::isUuid($attributes['uuid'])) {
                continue;
            }
            $backups[] = [
                'uuid' => $attributes['uuid'],
                'name' => mb_substr((string) ($attributes['name'] ?? ''), 0, 191),
                'bytes' => (int) ($attributes['bytes'] ?? 0),
                'created_at' => (string) ($attributes['created_at'] ?? ''),
                'completed' => ($attributes['completed_at'] ?? null) !== null,
                'successful' => (bool) ($attributes['is_successful'] ?? false),
                'locked' => (bool) ($attributes['is_locked'] ?? false),
            ];
        }

        return $backups;
    }

    public function createBackup(string $identifier, string $name): void
    {
        $this->clientApi()->request('POST', '/api/client/servers/' . $this->identifier($identifier) . '/backups', ['json' => ['name' => mb_substr($name, 0, 191)], 'action' => 'client.backups.create']);
    }

    public function deleteBackup(string $identifier, string $uuid): void
    {
        $this->clientApi()->request('DELETE', '/api/client/servers/' . $this->identifier($identifier) . '/backups/' . $this->uuid($uuid), ['action' => 'client.backups.delete']);
    }

    /** Restores a backup; existing files are deleted first (truncate). */
    public function restoreBackup(string $identifier, string $uuid): void
    {
        $this->clientApi()->request('POST', '/api/client/servers/' . $this->identifier($identifier) . '/backups/' . $this->uuid($uuid) . '/restore', ['json' => ['truncate' => true], 'action' => 'client.backups.restore']);
    }

    /** Short-lived signed download URL issued by the node (Wings). */
    public function backupDownloadUrl(string $identifier, string $uuid): string
    {
        $json = $this->clientApi()->request('GET', '/api/client/servers/' . $this->identifier($identifier) . '/backups/' . $this->uuid($uuid) . '/download', ['action' => 'client.backups.download'])['json'];
        $url = (string) $this->attributes($json)['url'];
        if (preg_match('#^https?://[^\s/?\#]+#i', $url) !== 1) {
            throw new IntegrationException('Pterodactyl did not return a valid download URL.');
        }

        return $url;
    }

    private function clientApi(): ApiClient
    {
        return $this->client ?? throw new IntegrationException('The client API key is not configured.');
    }

    private static function isUuid(string $uuid): bool
    {
        return preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/', $uuid) === 1;
    }

    private function uuid(string $uuid): string
    {
        if (!self::isUuid($uuid)) {
            throw new IntegrationException('Invalid backup ID.');
        }

        return $uuid;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findByExternalId(string $prefix, string $externalId, string $action): ?array
    {
        if (preg_match('/^[A-Za-z0-9._-]{1,191}$/', $externalId) !== 1) {
            throw new IntegrationException('Invalid external ID.');
        }

        try {
            return $this->attributes($this->application->request('GET', $prefix . $externalId, ['action' => $action])['json']);
        } catch (IntegrationException $exception) {
            if ($exception->isNotFound()) {
                return null;
            }

            throw $exception;
        }
    }

    /**
     * Fetches all pages of a list endpoint.
     *
     * @param array<string, string> $query further query parameters (e.g. include)
     * @return list<array<string, mixed>>
     */
    private function list(string $path, string $action, array $query = []): array
    {
        $items = [];
        $page = 1;
        do {
            $json = $this->application->request('GET', $path, ['query' => $query + ['page' => $page, 'per_page' => 100], 'action' => $action])['json'];
            foreach (is_array($json) ? ($json['data'] ?? []) : [] as $item) {
                if (is_array($item) && isset($item['attributes']) && is_array($item['attributes'])) {
                    $items[] = $item['attributes'];
                }
            }
            $totalPages = is_array($json) ? (int) ($json['meta']['pagination']['total_pages'] ?? 1) : 1;
            $page++;
        } while ($page <= $totalPages && $page <= 50);

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(mixed $json): array
    {
        if (!is_array($json) || !isset($json['attributes']) || !is_array($json['attributes'])) {
            throw new IntegrationException('Unexpected response from Pterodactyl.');
        }

        return $json['attributes'];
    }

    private function id(int $id): int
    {
        if ($id < 1) {
            throw new IntegrationException('Invalid ID.');
        }

        return $id;
    }

    private function identifier(string $identifier): string
    {
        if (preg_match('/^[a-f0-9]{8}(-[a-f0-9-]{27})?$/', $identifier) !== 1) {
            throw new IntegrationException('Invalid server identifier.');
        }

        return $identifier;
    }
}
