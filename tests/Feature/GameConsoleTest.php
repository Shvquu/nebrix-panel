<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use DateTimeImmutable;
use GuzzleHttp\ClientInterface;
use Nebrix\Auth\Role;
use Nebrix\Auth\User;
use Nebrix\Core\Config;
use Nebrix\Integration\IntegrationLogger;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\IntegrationRepository;
use Nebrix\Live\GameConsole;
use Nebrix\RemoteConsole\ConsoleSessions;
use Nebrix\RemoteConsole\WebSocketFrames;
use Nebrix\Security\UrlGuard;
use Nebrix\Service\ServiceRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\FakeHttp;

/**
 * Game server console on the panel side: who may open it (view → log,
 * manage → commands), the single-use session with the Wings target, and
 * that no Pterodactyl credential reaches the browser (fake Pterodactyl).
 */
final class GameConsoleTest extends FeatureTestCase
{
    private const SOCKET = 'wss://203.0.113.30:8080/api/servers/0f8c0a3e-4b1e-4c62-9a43-9d2c7e3b1a55/ws';
    private const JWT = 'eyJhbGciOiJIUzI1NiJ9.eyJzZXJ2ZXJfdXVpZCI6IngifQ.c2lnbmF0dXJl';

    private FakeHttp $http;

    private User $owner;

    private User $member;

    private int $game;

    private string $socket = self::SOCKET;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-11-30 12:00:00'));
        $this->http = new FakeHttp();
        $container = $this->app->container();
        $container->set(ClientInterface::class, fn (): ClientInterface => $this->http->client());
        $container->set(IntegrationManager::class, fn ($c): IntegrationManager => new IntegrationManager($c->get(IntegrationRepository::class), $c->get(ClientInterface::class), $c->get(UrlGuard::class), $c->get(IntegrationLogger::class), $c->get(Config::class)));
        $this->http->on('GET', '/api/client/servers/1a7ce997/websocket', fn () => new \GuzzleHttp\Psr7\Response(200, [], json_encode(['data' => ['token' => self::JWT, 'socket' => $this->socket]], JSON_THROW_ON_ERROR)));

        $integration = $container->get(IntegrationRepository::class)->create('pterodactyl', 'Games', true, ['base_url' => 'https://203.0.113.20', 'verify_tls' => true], ['application_api_key' => 'ptla_' . str_repeat('a', 40), 'client_api_key' => 'ptlc_' . str_repeat('b', 40)]);
        $this->owner = $this->createUser();
        $this->member = $this->createUser();
        $services = $container->get(ServiceRepository::class);
        $this->game = $services->create([
            'user_id' => $this->owner->id, 'integration_id' => $integration, 'category' => 'minecraft', 'name' => 'Survival', 'status' => 'active',
            'billing_cycle' => 'monthly', 'recurring_amount' => 500, 'tax_rate_bp' => 1900, 'currency' => 'EUR', 'next_due_at' => '2026-12-30 00:00:00', 'config' => [],
        ]);
        $services->mergeRemote($this->game, ['server_id' => 5, 'identifier' => '1a7ce997']);
    }

    /**
     * @param list<string> $permissions
     */
    private function share(array $permissions): void
    {
        $this->db->insert('nx_account_members', [
            'owner_id' => $this->owner->id, 'member_id' => $this->member->id, 'email' => $this->member->email, 'permissions' => implode(',', $permissions),
            'all_services' => 1, 'status' => 'active', 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00',
        ]);
    }

    /**
     * Opens a session through the panel and redeems it like the console proxy.
     *
     * @return array<string, mixed>
     */
    private function openAndRedeem(): array
    {
        $response = $this->post('/services/' . $this->game . '/game-console/session');
        self::assertSame(200, $response->status(), $response->body());
        $url = (string) json_decode($response->body(), true)['url'];
        self::assertStringNotContainsString(self::JWT, $response->body(), 'The Wings token never reaches the browser.');
        self::assertStringNotContainsString('ptlc_', $response->body());
        self::assertSame(1, preg_match('/\?token=([a-f0-9]{64})$/', $url, $match));
        $target = $this->app->container()->get(ConsoleSessions::class)->redeem($match[1]);
        self::assertNotNull($target);
        self::assertNull($this->app->container()->get(ConsoleSessions::class)->redeem($match[1]), 'Single use.');

        return $target;
    }

    public function testOwnersGetCommandsAndTheTargetStaysOnTheServer(): void
    {
        $this->actingAs($this->owner);
        $page = $this->get('/services/' . $this->game);
        self::assertStringContainsString('href="/services/' . $this->game . '/game-console">Open server console</a>', $page->body());

        $console = $this->get('/services/' . $this->game . '/game-console');
        self::assertSame(200, $console->status());
        self::assertStringContainsString('data-can-command="1"', $console->body());
        self::assertStringContainsString('data-console-form', $console->body());
        self::assertStringContainsString('connect-src \'self\' ' . $this->app->container()->get(GameConsole::class)->proxyOrigin(), (string) $console->header('Content-Security-Policy'));

        $target = $this->openAndRedeem();
        self::assertSame(['wss', '203.0.113.30', '203.0.113.30', 8080, '/api/servers/0f8c0a3e-4b1e-4c62-9a43-9d2c7e3b1a55/ws'], [$target['scheme'], $target['host'], $target['ip'], $target['port'], $target['path']]);
        self::assertSame(['Origin' => 'https://203.0.113.20'], $target['headers'], 'Wings sees the Origin of its own panel.');
        self::assertSame('pterodactyl', $target['protocol']);
        self::assertSame(['token' => self::JWT, 'can_command' => true], $target['options']);
        self::assertStringNotContainsString(self::JWT, (string) $this->db->fetchValue('SELECT target FROM nx_console_sessions ORDER BY id DESC LIMIT 1'), 'Stored encrypted.');
        self::assertSame('{"commands":true}', $this->db->fetchValue("SELECT details FROM nx_audit_log WHERE action = 'service.game_console_opened' AND target_id = ?", [$this->game]));
        self::assertSame('Bearer ptlc_' . str_repeat('b', 40), $this->http->requests('GET', '/api/client/servers/1a7ce997/websocket')[0]->getHeaderLine('Authorization'), 'Fetched with the client API key.');
    }

    public function testViewPermissionGivesTheLogOnlyAndOthersNothing(): void
    {
        $this->share(['services.view']);
        $this->actingAs($this->member);
        self::assertStringContainsString('Show server log', $this->get('/services/' . $this->game)->body());
        $console = $this->get('/services/' . $this->game . '/game-console')->body();
        self::assertStringContainsString('data-can-command="0"', $console);
        self::assertStringNotContainsString('data-console-form', $console);
        self::assertFalse($this->openAndRedeem()['options']['can_command']);

        // Billing access only, or another customer: nothing.
        $this->db->run("UPDATE nx_account_members SET permissions = 'billing' WHERE member_id = ?", [$this->member->id]);
        self::assertSame(404, $this->get('/services/' . $this->game . '/game-console')->status());
        self::assertSame(404, $this->post('/services/' . $this->game . '/game-console/session')->status());
        $this->actingAs($this->createUser());
        self::assertSame(404, $this->get('/services/' . $this->game . '/game-console')->status());
        self::assertSame(404, $this->post('/services/' . $this->game . '/game-console/session')->status());
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_console_sessions WHERE service_id = ? AND user_id <> ?', [$this->game, $this->member->id]));
    }

    public function testManagePermissionAndCustomerGroupDecideAboutCommands(): void
    {
        $this->share(['services.view', 'services.manage']);
        $this->actingAs($this->member);
        self::assertTrue($this->openAndRedeem()['options']['can_command']);

        // The owner's customer group may not manage services: read-only for everyone.
        $group = $this->db->insert('nx_customer_groups', ['name' => 'Read only', 'discount_bp' => 0, 'can_order' => 1, 'can_manage_services' => 0, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $this->db->update('nx_users', ['customer_group_id' => $group], ['id' => $this->owner->id]);
        self::assertFalse($this->openAndRedeem()['options']['can_command']);
    }

    public function testUnavailableConsolesAndRemoteErrors(): void
    {
        $this->actingAs($this->owner);
        // A socket address in a blocked range is refused (no session is stored).
        $this->socket = 'wss://169.254.169.254/api/servers/0f8c0a3e-4b1e-4c62-9a43-9d2c7e3b1a55/ws';
        self::assertSame(502, $this->post('/services/' . $this->game . '/game-console/session')->status());
        $this->socket = 'https://203.0.113.30/elsewhere';
        self::assertSame(502, $this->post('/services/' . $this->game . '/game-console/session')->status());
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_console_sessions'));

        // Rate limit: 10 sessions per 5 minutes.
        $this->socket = self::SOCKET;
        for ($i = 0; $i < 8; $i++) {
            self::assertSame(200, $this->post('/services/' . $this->game . '/game-console/session')->status());
        }
        self::assertSame(429, $this->post('/services/' . $this->game . '/game-console/session')->status());

        // Without the client API key, or for suspended servers, there is no console.
        $this->db->update('nx_services', ['status' => 'suspended'], ['id' => $this->game]);
        self::assertSame(404, $this->get('/services/' . $this->game . '/game-console')->status());
        $this->db->update('nx_services', ['status' => 'active'], ['id' => $this->game]);
        $plain = $this->app->container()->get(IntegrationRepository::class)->create('pterodactyl', 'No client key', true, ['base_url' => 'https://203.0.113.21', 'verify_tls' => true], ['application_api_key' => 'ptla_' . str_repeat('c', 40)]);
        $this->db->update('nx_services', ['integration_id' => $plain], ['id' => $this->game]);
        self::assertSame(404, $this->get('/services/' . $this->game . '/game-console')->status());
        self::assertStringNotContainsString('game-console', $this->get('/services/' . $this->game)->body());
    }

    public function testStaffConsoleAndTheProxyFilterCallbacks(): void
    {
        $this->actingAs($this->owner);
        self::assertSame(403, $this->get('/admin/services/' . $this->game . '/game-console')->status());

        $staff = $this->createUser(Role::SUPPORT);
        $this->actingAs($staff);
        self::assertStringContainsString('/admin/services/' . $this->game . '/game-console', $this->get('/admin/services/' . $this->game)->body());
        self::assertStringContainsString('data-can-command="1"', $this->get('/admin/services/' . $this->game . '/game-console')->body());
        $response = $this->post('/admin/services/' . $this->game . '/game-console/session');
        self::assertSame(200, $response->status());
        self::assertSame(1, preg_match('/\?token=([a-f0-9]{64})$/', (string) json_decode($response->body(), true)['url'], $match));
        $target = $this->app->container()->get(ConsoleSessions::class)->redeem($match[1]);
        self::assertNotNull($target);

        // The proxy's filter: commands are audit-logged and limited per user and minute.
        $this->app->container()->get(SettingsRepository::class)->set('live.console_commands_per_minute', 2);
        $console = $this->app->container()->get(GameConsole::class);
        self::assertNull($console->filter(['protocol' => 'raw'] + $target));
        $filter = $console->filter($target);
        self::assertNotNull($filter);
        self::assertSame(['event' => 'auth', 'args' => [self::JWT]], $this->decode($filter->start()));
        $command = fn (string $text): array => $filter->fromClient(WebSocketFrames::encode(WebSocketFrames::TEXT, json_encode(['event' => 'send command', 'args' => [$text]], JSON_THROW_ON_ERROR), true));
        self::assertSame(['event' => 'send command', 'args' => ['say hi']], $this->decode($command('say hi')['upstream']));
        $power = $filter->fromClient(WebSocketFrames::encode(WebSocketFrames::TEXT, '{"event":"set state","args":["restart"]}', true));
        self::assertSame(['event' => 'set state', 'args' => ['restart']], $this->decode($power['upstream']));
        $limited = $command('say again');
        self::assertSame('', $limited['upstream']);
        self::assertSame(['event' => 'panel', 'args' => ['rate_limited']], $this->decode($limited['client'], false));
        self::assertSame(
            [['service.game_console_command', '{"command":"say hi"}'], ['service.game_console_power', '{"signal":"restart"}']],
            array_map(static fn (array $row): array => [$row['action'], $row['details']], $this->db->fetchAll("SELECT action, details FROM nx_audit_log WHERE action LIKE 'service.game_console_%' AND actor_id = ? AND action <> 'service.game_console_opened_by_staff' ORDER BY id", [$staff->id])),
        );
        self::assertSame('starting', $this->db->fetchValue('SELECT power_state FROM nx_service_live_state WHERE service_id = ?', [$this->game]));

        // Wings status events update the power state of the live status.
        $filter->fromUpstream(WebSocketFrames::encode(WebSocketFrames::TEXT, '{"event":"status","args":["running"]}', false));
        self::assertSame('online', $this->db->fetchValue('SELECT power_state FROM nx_service_live_state WHERE service_id = ?', [$this->game]));
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $frame, bool $masked = true): array
    {
        $result = WebSocketFrames::take($frame, $masked, 65536);
        self::assertIsArray($result);

        return json_decode($result['payload'], true, 512, JSON_THROW_ON_ERROR);
    }
}
