<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Dashboard;

use DateTimeImmutable;
use GuzzleHttp\ClientInterface;
use Nebrix\Core\Config;
use Nebrix\Integration\IntegrationLogger;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\IntegrationRepository;
use Nebrix\Security\RateLimiter;
use Nebrix\Security\UrlGuard;
use Nebrix\Service\ServiceRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\FakeHttp;
use Nebrix\Tests\Support\FakeProxmox;

/**
 * Mini graphs of the service cards: summary of the Proxmox graph data,
 * samples of game servers, authorization like the resource graphs, rate
 * limit, caching and the game server address.
 */
final class SparklineTest extends FeatureTestCase
{
    use DashboardHelpers;

    private FakeHttp $http;

    private FakeProxmox $pve;

    private int $proxmoxId;

    private int $pteroId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-12-01 12:00:00'));
        $this->http = new FakeHttp();
        $this->pve = new FakeProxmox();
        $this->pve->register($this->http);
        $container = $this->app->container();
        $container->set(ClientInterface::class, fn (): ClientInterface => $this->http->client());
        $container->set(IntegrationManager::class, fn ($c): IntegrationManager => new IntegrationManager($c->get(IntegrationRepository::class), $c->get(ClientInterface::class), $c->get(UrlGuard::class), $c->get(IntegrationLogger::class), $c->get(Config::class)));
        $integrations = $container->get(IntegrationRepository::class);
        $this->proxmoxId = $integrations->create('proxmox', 'Cluster', true, ['base_url' => 'https://203.0.113.10:8006', 'token_id' => 'nebrix@pve!panel', 'verify_tls' => true], ['token_secret' => '0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0']);
        $this->pteroId = $integrations->create('pterodactyl', 'Games', true, ['base_url' => 'https://203.0.113.20', 'verify_tls' => true], ['application_api_key' => 'ptla_' . str_repeat('a', 40), 'client_api_key' => 'ptlc_' . str_repeat('b', 40)]);
        $this->http
            ->on('GET', '/api/client/servers/1a7ce997/resources', ['attributes' => ['current_state' => 'running', 'resources' => ['memory_bytes' => 2147483648, 'cpu_absolute' => 150.0, 'disk_bytes' => 2048, 'uptime' => 60000]]])
            ->on('GET', '/api/application/servers/7', ['attributes' => ['id' => 7, 'identifier' => '1a7ce997', 'allocation' => 12, 'relationships' => ['allocations' => ['object' => 'list', 'data' => [
                ['object' => 'allocation', 'attributes' => ['id' => 11, 'ip' => '203.0.113.60', 'alias' => null, 'port' => 25566]],
                ['object' => 'allocation', 'attributes' => ['id' => 12, 'ip' => '203.0.113.60', 'alias' => 'play.example.com', 'port' => 25565]],
            ]]]]])
            ->on('GET', '/api/application/servers/8', ['attributes' => ['id' => 8, 'identifier' => 'ffffffff', 'allocation' => 1, 'relationships' => ['allocations' => ['data' => [['attributes' => ['id' => 1, 'ip' => '198.51.100.1', 'port' => 1]]]]]]]);
    }

    private function vps(\Nebrix\Auth\User $owner, string $category = 'vps'): int
    {
        $type = $category === 'lxc' ? 'lxc' : 'qemu';
        $id = $this->service($owner, ['category' => $category, 'integration_id' => $this->proxmoxId, 'config' => ['node' => 'pve1']]);
        $this->app->container()->get(ServiceRepository::class)->mergeRemote($id, ['node' => 'pve1', 'vmid' => 20000 + $id, 'type' => $type, 'step' => 'done']);
        $this->pve->addGuest(20000 + $id, $type, $id);
        // One point per minute during the last 70 minutes: CPU rises 0 → 69 %, memory 1 of 4 GiB.
        $points = [];
        for ($i = 0; $i < 70; $i++) {
            $points[] = ['time' => 1764590400 - (69 - $i) * 60, 'cpu' => $i / 100, 'mem' => 1073741824, 'maxmem' => 4294967296, 'netin' => 1, 'netout' => 1, 'diskread' => 0, 'diskwrite' => 0];
        }
        $this->pve->rrd[20000 + $id] = $points;

        return $id;
    }

    private function gameServer(\Nebrix\Auth\User $owner, int $serverId = 7): int
    {
        return $this->service($owner, ['category' => 'minecraft', 'name' => 'Minecraft', 'integration_id' => $this->pteroId, 'config' => ['memory_mb' => 4096, 'cpu_percent' => 200]], ['server_id' => $serverId, 'identifier' => '1a7ce997']);
    }

    private function rrdRequests(): int
    {
        return count(array_filter($this->http->history, static fn (array $entry): bool => str_ends_with($entry['request']->getUri()->getPath(), '/rrddata')));
    }

    public function testServerSummaryOfTheLastHour(): void
    {
        $owner = $this->createUser();
        $id = $this->vps($owner);
        $this->actingAs($owner);

        self::assertStringContainsString('data-sparkline="/services/' . $id . '/sparkline.json"', $this->get('/services')->body());
        self::assertStringContainsString('data-sparkline="/services/' . $id . '/sparkline.json"', $this->get('/dashboard')->body());

        $response = $this->get('/services/' . $id . '/sparkline.json');
        self::assertSame(200, $response->status());
        self::assertStringStartsWith('application/json', (string) $response->header('Content-Type'));
        $data = json_decode($response->body(), true);
        self::assertSame(20, $data['points']);
        self::assertCount(20, $data['cpu']);
        self::assertEqualsWithDelta(68.0, $data['cpu'][19], 1.0, 'Average of the last three minutes.');
        self::assertEqualsWithDelta(12.0, $data['cpu'][0], 1.0, 'Points older than one hour are left out.');
        self::assertEquals(25.0, $data['mem'][10], 'Memory as a share of the maximum.');
        self::assertEqualsWithDelta(68.0, $data['cpu_now'], 1.0);
        self::assertNull($data['address']);

        $before = $this->rrdRequests();
        $this->get('/services/' . $id . '/sparkline.json');
        self::assertSame($before, $this->rrdRequests(), 'Cached: no second request to Proxmox.');
    }

    public function testAccessFollowsTheResourceGraphRules(): void
    {
        $owner = $this->createUser();
        $id = $this->vps($owner);
        $other = $this->vps($owner, 'lxc');
        $domain = $this->service($owner, ['category' => 'domain', 'name' => 'example.de']);

        $this->actingAs($this->createUser());
        self::assertSame(404, $this->get('/services/' . $id . '/sparkline.json')->status(), 'Other customers.');
        self::assertSame(404, $this->get('/services/999999/sparkline.json')->status());

        $member = $this->createUser();
        $this->member($owner, $member, ['services.view'], [$id]);
        $this->actingAs($member);
        self::assertSame(200, $this->get('/services/' . $id . '/sparkline.json')->status(), 'Team member with the view permission.');
        self::assertSame(404, $this->get('/services/' . $other . '/sparkline.json')->status(), 'Service not shared with the member.');

        $this->actingAs($owner);
        self::assertSame(404, $this->get('/services/' . $domain . '/sparkline.json')->status(), 'Services without graphs.');
        $this->app->container()->get(ServiceRepository::class)->update($other, ['status' => 'suspended']);
        self::assertSame(404, $this->get('/services/' . $other . '/sparkline.json')->status(), 'Only active servers.');

        $this->app->container()->get(SettingsRepository::class)->set('dashboard.sparklines', false);
        self::assertSame(404, $this->get('/services/' . $id . '/sparkline.json')->status(), 'Switched off by the administrator.');
        self::assertStringNotContainsString('data-sparkline=', $this->get('/services')->body());
    }

    public function testRateLimitAndUnavailableRemoteSystem(): void
    {
        $owner = $this->createUser();
        $id = $this->vps($owner);
        $this->actingAs($owner);

        $this->http->on('GET', '/api2/json/nodes/pve1/qemu/(?<vmid>\d+)/rrddata', ['errors' => 'boom'], 500);
        self::assertSame(502, $this->get('/services/' . $id . '/sparkline.json')->status());
        self::assertStringContainsString('"error":"unavailable"', $this->get('/services/' . $id . '/sparkline.json')->body());

        $limiter = $this->app->container()->get(RateLimiter::class);
        for ($i = $limiter->attempts('dash-sparkline:' . $owner->id); $i < 240; $i++) {
            $limiter->hit('dash-sparkline:' . $owner->id, 300);
        }
        self::assertSame(429, $this->get('/services/' . $id . '/sparkline.json')->status());
    }

    public function testGameServersAreSampledAndTheirAddressIsStored(): void
    {
        $owner = $this->createUser();
        $id = $this->gameServer($owner);
        $this->actingAs($owner);

        $card = $this->get('/services')->body();
        self::assertStringContainsString('data-address-slot', $card, 'Address filled once known.');

        $data = json_decode($this->get('/services/' . $id . '/sparkline.json')->body(), true);
        self::assertSame(1, $data['points']);
        self::assertEquals(75.0, $data['cpu_now'], '150 % of a 200 % limit.');
        self::assertEquals(50.0, $data['mem_now'], '2 of 4 GiB.');
        self::assertSame('play.example.com:25565', $data['address'], 'Primary allocation with its alias.');
        $service = $this->app->container()->get(ServiceRepository::class)->find($id);
        self::assertSame('play.example.com:25565', $service?->remote['address'] ?? null);
        self::assertStringContainsString('data-copy-text="play.example.com:25565"', $this->get('/services')->body());

        // A new sample at most every three minutes (the summary itself is cached for a minute).
        $resources = fn (): int => count($this->http->requests('GET', '/api/client/servers/1a7ce997/resources'));
        $this->clock()->freeze(new DateTimeImmutable('2026-12-01 12:02:00'));
        $this->get('/services/' . $id . '/sparkline.json');
        self::assertSame(1, $resources());
        $this->clock()->freeze(new DateTimeImmutable('2026-12-01 12:03:30'));
        $data = json_decode($this->get('/services/' . $id . '/sparkline.json')->body(), true);
        self::assertSame(2, $resources());
        self::assertSame(2, $data['points']);
        self::assertCount(1, $this->http->requests('GET', '/api/application/servers/7'), 'The address is read once a day.');
    }

    public function testAnAddressOfAnotherServerIsNotStored(): void
    {
        $owner = $this->createUser();
        $id = $this->gameServer($owner, 8);
        $this->actingAs($owner);

        $data = json_decode($this->get('/services/' . $id . '/sparkline.json')->body(), true);
        self::assertNull($data['address'], 'The identifier does not match the service.');
        self::assertArrayNotHasKey('address', $this->app->container()->get(ServiceRepository::class)->find($id)->remote ?? []);
    }
}
