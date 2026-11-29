<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use DateTimeImmutable;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use Nebrix\Auth\Role;
use Nebrix\Auth\User;
use Nebrix\Core\Config;
use Nebrix\Game\GameRepository;
use Nebrix\Integration\IntegrationLogger;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\IntegrationRepository;
use Nebrix\Security\UrlGuard;
use Nebrix\Service\ServiceRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\FakeHttp;

/**
 * "Play now" on game server pages: address from the Pterodactyl
 * allocation, status query of the service's own address only (cached,
 * SSRF-safe), game catalog settings, access.
 */
final class GamePlayNowTest extends FeatureTestCase
{
    private FakeHttp $http;

    private User $owner;

    private int $game;

    private int $service;

    /** @var resource|null */
    private $process = null;

    private string $portFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-11-30 12:00:00'));
        $this->http = new FakeHttp();
        $container = $this->app->container();
        // Loopback is allowed for the local fake game servers only.
        $container->set(UrlGuard::class, static fn (): UrlGuard => new UrlGuard(false, true));
        $container->set(ClientInterface::class, fn (): ClientInterface => $this->http->client());
        $container->set(IntegrationManager::class, fn ($c): IntegrationManager => new IntegrationManager($c->get(IntegrationRepository::class), $c->get(ClientInterface::class), $c->get(UrlGuard::class), $c->get(IntegrationLogger::class), $c->get(Config::class)));

        $integration = $container->get(IntegrationRepository::class)->create('pterodactyl', 'Games', true, ['base_url' => 'https://203.0.113.20', 'verify_tls' => true], ['application_api_key' => 'ptla_' . str_repeat('a', 40)]);
        $this->game = $container->get(GameRepository::class)->save(null, ['slug' => 'minecraft', 'name' => 'Minecraft', 'is_active' => 1, 'sort_order' => 0, 'query_protocol' => 'minecraft', 'query_port_offset' => 0]);
        $this->owner = $this->createUser();
        $this->service = $container->get(ServiceRepository::class)->create([
            'user_id' => $this->owner->id, 'integration_id' => $integration, 'category' => 'minecraft', 'name' => 'Survival', 'status' => 'active',
            'billing_cycle' => 'monthly', 'recurring_amount' => 500, 'tax_rate_bp' => 1900, 'currency' => 'EUR', 'next_due_at' => '2026-12-30 00:00:00', 'config' => [],
            'game_id' => $this->game, 'game_name' => 'Minecraft',
        ]);
        $container->get(ServiceRepository::class)->mergeRemote($this->service, ['server_id' => 5, 'identifier' => '1a7ce997']);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        if ($this->portFile !== '' && is_file($this->portFile)) {
            unlink($this->portFile);
        }
        parent::tearDown();
    }

    private function fakeMinecraft(): int
    {
        $this->portFile = (string) tempnam(sys_get_temp_dir(), 'nxgq');
        file_put_contents($this->portFile, '');
        $this->process = proc_open([PHP_BINARY, __DIR__ . '/../Support/game_query_server.php', $this->portFile, 'minecraft', 'ok'], [], $pipes);
        for ($i = 0; $i < 100 && trim((string) file_get_contents($this->portFile)) === ''; $i++) {
            usleep(20_000);
        }

        return (int) trim((string) file_get_contents($this->portFile));
    }

    private function allocation(string $ip, ?string $alias, int $port): void
    {
        $this->http->on('GET', '/api/application/servers/5', ['object' => 'server', 'attributes' => ['id' => 5, 'identifier' => '1a7ce997', 'allocation' => 3, 'relationships' => ['allocations' => ['object' => 'list', 'data' => [
            ['object' => 'allocation', 'attributes' => ['id' => 2, 'ip' => '198.51.100.99', 'ip_alias' => null, 'port' => 25599, 'assigned' => true]],
            ['object' => 'allocation', 'attributes' => ['id' => 3, 'ip' => $ip, 'ip_alias' => $alias, 'port' => $port, 'assigned' => true]],
        ]]]]]);
    }

    private function playStatus(): \Nebrix\Http\Response
    {
        $this->serverOverrides['HTTP_ACCEPT'] = 'application/json';
        $response = $this->get('/services/' . $this->service . '/play-status');
        unset($this->serverOverrides['HTTP_ACCEPT']);

        return $response;
    }

    public function testAddressFromTheAllocationAndPlayersFromTheServer(): void
    {
        $port = $this->fakeMinecraft();
        $this->allocation('127.0.0.1', 'play.example.test', $port);
        $this->actingAs($this->owner);

        $page = $this->get('/services/' . $this->service)->body();
        self::assertStringContainsString('Play now', $page);
        self::assertStringContainsString('<code class="game-address-value" id="game-address-' . $this->service . '">play.example.test:' . $port . '</code>', $page, 'The primary allocation with its alias.');
        self::assertStringContainsString('data-copy="#game-address-' . $this->service . '"', $page);
        self::assertStringContainsString('data-play-status="/services/' . $this->service . '/play-status"', $page);
        $remote = json_decode((string) $this->db->fetchValue('SELECT remote FROM nx_services WHERE id = ?', [$this->service]), true);
        self::assertSame(['127.0.0.1', 'play.example.test', $port], [$remote['allocation_ip'], $remote['allocation_alias'], $remote['allocation_port']], 'Kept with the service.');

        $requests = count($this->http->requests('GET', '/api/application/servers/5'));
        $status = json_decode($this->playStatus()->body(), true);
        self::assertTrue($status['reachable']);
        self::assertSame([3, 20, 'Paper 1.21.1'], [$status['players'], $status['max_players'], $status['version']]);
        self::assertSame('Welcome to <b>Survival</b>!', $status['motd']);

        // Loopback targets need INTEGRATIONS_ALLOW_LOOPBACK (the fake server above runs on 127.0.0.1).
        $c = $this->app->container();
        $strict = new \Nebrix\Live\GameQuery(new UrlGuard(false, false), $c->get(\Nebrix\Cache\SecureCache::class), new \Psr\Log\NullLogger(), new \Nebrix\Live\Query\MinecraftPing(), new \Nebrix\Live\Query\SourceQuery());
        self::assertSame(['reachable' => false], $strict->status(999001, ['ip' => '127.0.0.1', 'alias' => null, 'port' => $port], 'minecraft', 0));

        // Cached for 30 seconds: the fake server has finished, the answer stays.
        proc_terminate($this->process);
        self::assertSame(3, json_decode($this->playStatus()->body(), true)['players']);
        $again = $this->get('/services/' . $this->service)->body();
        self::assertStringContainsString('3 / 20', $again, 'The page renders the cached result.');
        self::assertStringContainsString('Welcome to &lt;b&gt;Survival&lt;/b&gt;!', $again, 'Escaped.');
        self::assertCount($requests + 1, $this->http->requests('GET', '/api/application/servers/5'), 'The address is kept; only the live status of the second page view asked Pterodactyl.');
    }

    public function testQueriesGoOnlyToAllowedAddresses(): void
    {
        $this->allocation('169.254.169.254', null, 25565);
        $this->actingAs($this->owner);
        $started = microtime(true);
        self::assertFalse(json_decode($this->playStatus()->body(), true)['reachable'], 'Metadata ranges are never queried.');
        self::assertLessThan(1.0, microtime(true) - $started);

        // A failed address lookup is not repeated on every page view.
        $this->db->run("UPDATE nx_services SET remote = JSON_REMOVE(remote, '$.allocation_ip', '$.allocation_port') WHERE id = ?", [$this->service]);
        $this->http->on('GET', '/api/application/servers/5', [], 500);
        self::assertSame(404, $this->playStatus()->status(), 'No address, no query.');
        self::assertSame(404, $this->playStatus()->status());
        self::assertCount(2, $this->http->requests('GET', '/api/application/servers/5'), 'One failed lookup (plus the first successful one), not one per request.');
    }

    public function testAccessAndGamesWithoutQuery(): void
    {
        $this->allocation('203.0.113.77', null, 27015);
        $stranger = $this->createUser();
        $this->actingAs($stranger);
        self::assertSame(404, $this->playStatus()->status());

        $this->db->insert('nx_account_members', [
            'owner_id' => $this->owner->id, 'member_id' => $stranger->id, 'email' => $stranger->email, 'permissions' => 'services.view',
            'all_services' => 1, 'status' => 'active', 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00',
        ]);
        $this->app->container()->get(\Nebrix\Cache\SecureCache::class)->put('game-query:' . $this->service . ':minecraft:203.0.113.77:27015', '{"reachable":false}', 30);
        self::assertSame(['reachable' => false], json_decode($this->playStatus()->body(), true), 'Shared with view permission.');

        // A game without a query: the address only.
        $this->db->update('nx_games', ['query_protocol' => null], ['id' => $this->game]);
        $page = $this->get('/services/' . $this->service)->body();
        self::assertStringContainsString('203.0.113.77:27015', $page);
        self::assertStringNotContainsString('data-play-status', $page);
        self::assertSame(404, $this->playStatus()->status());
    }

    public function testGameFormStoresTheQuerySettings(): void
    {
        $this->actingAs($this->createUser(Role::ADMIN));
        $form = ['name' => 'Valheim', 'slug' => 'valheim', 'is_active' => '1', 'query_protocol' => 'source', 'query_port_offset' => '1'];
        $this->post('/admin/games', $form);
        $row = $this->db->fetchOne("SELECT query_protocol, query_port_offset FROM nx_games WHERE slug = 'valheim'");
        self::assertSame(['query_protocol' => 'source', 'query_port_offset' => 1], ['query_protocol' => $row['query_protocol'], 'query_port_offset' => (int) $row['query_port_offset']]);
        self::assertStringContainsString('Status query', $this->get('/admin/games/' . $this->game)->body());

        $this->post('/admin/games', ['name' => 'Bad', 'slug' => 'bad', 'query_protocol' => 'gopher']);
        self::assertNull($this->db->fetchValue("SELECT id FROM nx_games WHERE slug = 'bad'"), 'Only known protocols.');
    }
}
