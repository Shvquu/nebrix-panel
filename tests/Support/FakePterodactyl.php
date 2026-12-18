<?php

declare(strict_types=1);

namespace Nebrix\Tests\Support;

use GuzzleHttp\Psr7\Response;

/**
 * Fake Pterodactyl Application API on top of FakeHttp (no network): egg
 * listings of a 1.x panel (nests) or a 2.x panel (eggs without nests),
 * egg details with variables, users, servers (create, startup change,
 * reinstall) – every request is recorded by FakeHttp for assertions.
 * Tested against this mock only; real panels are never contacted.
 */
final class FakePterodactyl
{
    /** UUID of the finished backup the Client API lists. */
    public const BACKUP = '0b0d1e2f-259b-452e-8b4e-cecc464142ca';

    /** @var array<int, array{id: int, nest: int, name: string, description: string, images: array<string, string>, startup: string, variables: array<string, string>}> */
    public array $eggs = [];

    /** @var array<string, array<string, mixed>> servers by external ID */
    public array $servers = [];

    /** HTTP status of failing egg listings (0 = they work). */
    public int $failEggs = 0;

    /** HTTP status of a failing startup change (0 = it works). */
    public int $failStartup = 0;

    /** HTTP status of a failing reinstall (0 = it works). */
    public int $failReinstall = 0;

    /** Panel-side state of the servers ("installing" after a reinstall, null when ready). */
    public ?string $serverStatus = null;

    /** @var array<string, string> current startup variables of the servers (Application API "container.environment") */
    public array $environment = [];

    /** @var list<string> egg variables the server owner may not edit */
    public array $locked = [];

    /** @var array<int, string> locations: ID => short name */
    public array $locations = [2 => 'fsn'];

    /** @var array<int, array{location_id: int, maintenance_mode: bool}>|null nodes by ID; null = one usable node per location */
    public ?array $nodes = null;

    /** HTTP status of a failing location listing (0 = it works). */
    public int $failLocations = 0;

    public function __construct(
        public readonly FakeHttp $http,
        public readonly int $version,
    ) {
        $notFound = static fn (): Response => new Response(404, ['Content-Type' => 'application/json'], '{"errors":[{"code":"NotFoundHttpException","status":"404","detail":"Not found."}]}');
        if ($version === 1) {
            // 1.x has no top-level egg route.
            $http->on('GET', '/api/application/eggs', $notFound)
                ->on('GET', '/api/application/nests', fn (): Response => $this->json(['object' => 'list', 'data' => array_map(
                    static fn (int $nest): array => ['object' => 'nest', 'attributes' => ['id' => $nest, 'name' => 'Nest ' . $nest]],
                    array_values(array_unique(array_merge([1], array_column($this->eggs, 'nest')))),
                ), 'meta' => ['pagination' => ['total_pages' => 1]]]))
                ->on('GET', '/api/application/nests/(?<nest>\d+)/eggs', fn ($r, array $m): Response => $this->failEggs > 0 ? $this->failure() : $this->json(['object' => 'list', 'data' => array_values(array_map(
                    fn (array $egg): array => ['object' => 'egg', 'attributes' => $this->attributes($egg)],
                    array_filter($this->eggs, static fn (array $egg): bool => $egg['nest'] === (int) $m['nest']),
                )), 'meta' => ['pagination' => ['total_pages' => 1]]]))
                ->on('GET', '/api/application/nests/(?<nest>\d+)/eggs/(?<egg>\d+)', fn ($r, array $m): Response => isset($this->eggs[(int) $m['egg']])
                    ? $this->json(['object' => 'egg', 'attributes' => $this->attributes($this->eggs[(int) $m['egg']])]) : $notFound());
        } else {
            $http->on('GET', '/api/application/eggs', fn (): Response => $this->failEggs > 0 ? $this->failure() : $this->json(['object' => 'list', 'data' => array_values(array_map(
                fn (array $egg): array => ['object' => 'egg', 'attributes' => $this->attributes($egg)],
                $this->eggs,
            )), 'meta' => ['pagination' => ['total_pages' => 1]]]))
                ->on('GET', '/api/application/eggs/(?<egg>\d+)', fn ($r, array $m): Response => isset($this->eggs[(int) $m['egg']])
                    ? $this->json(['object' => 'egg', 'attributes' => $this->attributes($this->eggs[(int) $m['egg']])]) : $notFound());
        }
        $http->on('GET', '/api/application/locations', fn (): Response => $this->failLocations > 0 ? $this->failure($this->failLocations) : $this->json(['object' => 'list', 'data' => array_map(
            static fn (int $id, string $name): array => ['object' => 'location', 'attributes' => ['id' => $id, 'short' => $name, 'long' => 'Location ' . $name]],
            array_keys($this->locations),
            $this->locations,
        ), 'meta' => ['pagination' => ['total_pages' => 1]]]))
            ->on('GET', '/api/application/nodes', fn (): Response => $this->json(['object' => 'list', 'data' => array_map(
                static fn (int $id, array $node): array => ['object' => 'node', 'attributes' => ['id' => $id, 'name' => 'node' . $id] + $node],
                array_keys($nodes = $this->nodes ?? array_combine(array_keys($this->locations), array_map(static fn (int $location): array => ['location_id' => $location, 'maintenance_mode' => false], array_keys($this->locations)))),
                $nodes,
            ), 'meta' => ['pagination' => ['total_pages' => 1]]]))
            ->on('GET', '/api/application/users/external/(?<ext>[^/]+)', $notFound)
            ->on('POST', '/api/application/users', ['attributes' => ['id' => 77, 'username' => 'nx1', 'email' => 'x@example.test']], 201)
            ->on('GET', '/api/application/servers/external/(?<ext>[^/]+)', fn ($r, array $m): Response => isset($this->servers[$m['ext']])
                ? $this->json(['attributes' => $this->servers[$m['ext']]]) : $notFound())
            ->on('POST', '/api/application/servers', function ($request): Response {
                $data = FakeHttp::json($request);
                $this->servers[(string) $data['external_id']] = ['id' => 900 + count($this->servers), 'identifier' => 'abcd1234', 'uuid' => 'abcd1234-0000-0000-0000-000000000000', 'egg' => $data['egg']];

                return $this->json(['attributes' => $this->servers[(string) $data['external_id']]], 201);
            })
            ->on('GET', '/api/application/servers/(?<id>\d+)', fn ($r, array $m): Response => $this->json(['attributes' => [
                'id' => (int) $m['id'], 'identifier' => 'abcd1234', 'status' => $this->serverStatus, 'allocation' => 1,
                'container' => ['startup_command' => 'java -jar server.jar', 'image' => 'ghcr.io/pterodactyl/yolks:java_21', 'installed' => true, 'environment' => $this->environment],
            ]]))
            // Client API: backups (one finished backup), restore, create and power signals.
            ->on('GET', '/api/client/servers/(?<server>[a-f0-9-]+)/backups', fn (): Response => $this->json(['object' => 'list', 'data' => [['object' => 'backup', 'attributes' => [
                'uuid' => self::BACKUP, 'name' => 'Nightly', 'bytes' => 1048576, 'created_at' => '2026-11-30T03:00:00+00:00', 'completed_at' => '2026-11-30T03:01:00+00:00', 'is_successful' => true, 'is_locked' => false,
            ]]]]))
            ->on('POST', '/api/client/servers/(?<server>[a-f0-9-]+)/backups', fn (): Response => $this->json(['object' => 'backup', 'attributes' => ['uuid' => self::BACKUP]]))
            ->on('POST', '/api/client/servers/(?<server>[a-f0-9-]+)/backups/(?<uuid>[a-f0-9-]{36})/restore', static fn (): Response => new Response(204))
            ->on('POST', '/api/client/servers/(?<server>[a-f0-9-]+)/power', static fn (): Response => new Response(204))
            ->on('PATCH', '/api/application/servers/(?<id>\d+)/build', fn (): Response => $this->json(['attributes' => ['id' => 900]]))
            ->on('PATCH', '/api/application/servers/(?<id>\d+)/startup', fn (): Response => $this->failStartup > 0
                ? new Response($this->failStartup, ['Content-Type' => 'application/json'], '{"errors":[{"code":"ValidationException","detail":"The selected egg is invalid."}]}')
                : $this->json(['attributes' => ['id' => 900]]))
            ->on('POST', '/api/application/servers/(?<id>\d+)/reinstall', function (): Response {
                if ($this->failReinstall > 0) {
                    return new Response($this->failReinstall, ['Content-Type' => 'application/json'], '{"errors":[{"code":"HttpException","detail":"daemon down"}]}');
                }
                $this->serverStatus = 'installing';

                return new Response(204);
            });
    }

    /**
     * Adds an egg to the panel.
     *
     * @param array<string, string> $images label => image
     * @param array<string, string> $variables env name => default value
     */
    public function egg(int $id, string $name, array $images = [], array $variables = [], int $nest = 1, string $description = ''): self
    {
        $this->eggs[$id] = [
            'id' => $id, 'nest' => $nest, 'name' => $name, 'description' => $description !== '' ? $description : $name . ' server',
            'images' => $images !== [] ? $images : ['Java 21' => 'ghcr.io/pterodactyl/yolks:java_21'], 'startup' => 'java -jar {{SERVER_JARFILE}}', 'variables' => $variables,
        ];

        return $this;
    }

    /**
     * @param array{id: int, nest: int, name: string, description: string, images: array<string, string>, startup: string, variables: array<string, string>} $egg
     * @return array<string, mixed>
     */
    private function attributes(array $egg): array
    {
        return [
            'id' => $egg['id'], 'nest' => $egg['nest'], 'name' => $egg['name'], 'description' => $egg['description'],
            'docker_image' => (string) reset($egg['images']), 'docker_images' => $egg['images'], 'startup' => $egg['startup'],
            'relationships' => ['variables' => ['object' => 'list', 'data' => array_map(
                fn (string $env, string $value): array => ['object' => 'egg_variable', 'attributes' => ['env_variable' => $env, 'name' => ucfirst(strtolower($env)), 'default_value' => $value, 'user_editable' => !in_array($env, $this->locked, true)]],
                array_keys($egg['variables']),
                $egg['variables'],
            )]],
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function failure(?int $status = null): Response
    {
        return new Response($status ?? $this->failEggs, ['Content-Type' => 'application/json'], '{"errors":[{"code":"HttpException","detail":"Server error <secret-detail>"}]}');
    }
}
