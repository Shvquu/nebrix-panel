<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use DateTimeImmutable;
use Nebrix\Auth\Role;
use Nebrix\Status\StatusMonitors;
use Nebrix\Status\TcpProbe;
use Nebrix\Tests\FeatureTestCase;

/**
 * TCP monitors of the status page: checks, state of the component, uptime
 * bars, intervals, staff notifications and what stays internal.
 */
final class StatusMonitorTest extends FeatureTestCase
{
    /** @var resource */
    private $server;
    private int $openPort;
    private int $closedPort;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-07-01 10:00:00'));
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertNotFalse($server, $errstr);
        $this->server = $server;
        $this->openPort = self::port($server);
        // A port that was just free and is closed again refuses connections.
        $closed = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($closed);
        $this->closedPort = self::port($closed);
        fclose($closed);
    }

    protected function tearDown(): void
    {
        fclose($this->server);
        parent::tearDown();
    }

    /** @param resource $server */
    private static function port($server): int
    {
        $name = (string) stream_socket_get_name($server, false);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    private function monitors(): StatusMonitors
    {
        return $this->app->container()->get(StatusMonitors::class);
    }

    private function component(string $name): int
    {
        $this->post('/admin/status/components', ['name' => $name, 'group_name' => 'Game servers', 'status' => 'operational', 'is_visible' => '1']);

        return (int) $this->db->fetchValue('SELECT `id` FROM `nx_status_components` WHERE `name` = ?', [$name]);
    }

    /** @param array<string, string> $overrides */
    private function monitor(int $component, string $name, int $port, array $overrides = []): int
    {
        $this->post('/admin/status/monitors', $overrides + [
            'component_id' => (string) $component, 'name' => $name, 'host' => '127.0.0.1', 'port' => (string) $port,
            'interval_minutes' => '1', 'timeout_seconds' => '2', 'failure_threshold' => '2', 'is_enabled' => '1',
        ]);

        return (int) $this->db->fetchValue('SELECT `id` FROM `nx_status_monitors` WHERE `name` = ?', [$name]);
    }

    private function minutesLater(int $minutes): void
    {
        $this->clock()->freeze($this->clock()->now()->modify('+' . $minutes . ' minutes'));
    }

    public function testTcpProbeChecksAllPortsAtOnce(): void
    {
        $results = (new TcpProbe())->probe([
            'open' => ['host' => '127.0.0.1', 'port' => $this->openPort, 'timeout' => 2],
            'closed' => ['host' => '127.0.0.1', 'port' => $this->closedPort, 'timeout' => 2],
            'unknown' => ['host' => 'does-not-exist.invalid', 'port' => 80, 'timeout' => 2],
        ]);
        self::assertSame(['open', 'closed', 'unknown'], array_keys($results));
        self::assertTrue($results['open']['up']);
        self::assertIsInt($results['open']['latency_ms']);
        self::assertFalse($results['closed']['up']);
        self::assertNotEmpty($results['closed']['error']);
        self::assertFalse($results['unknown']['up']);
        self::assertSame('The host name could not be resolved', $results['unknown']['error']);
    }

    public function testReachablePortShowsUptimeOnThePublicPage(): void
    {
        $this->actingAs($this->createUser(Role::ADMIN));
        $component = $this->component('Minecraft node FSN');
        $id = $this->monitor($component, 'Wings FSN-1', $this->openPort);
        self::assertGreaterThan(0, $id);
        self::assertSame('pending', $this->monitors()->find($id)['state']);

        self::assertSame(['checked' => 1, 'up' => 1, 'down' => 0, 'changed' => 0], $this->monitors()->runDue());
        $monitor = $this->monitors()->find($id);
        self::assertSame('up', $monitor['state']);
        self::assertNotNull($monitor['last_latency_ms']);

        $admin = $this->get('/admin/status')->body();
        self::assertStringContainsString('Wings FSN-1', $admin);
        self::assertStringContainsString('127.0.0.1:' . $this->openPort, $admin);

        $this->cookies = [];
        $page = $this->get('/status')->body();
        self::assertStringContainsString('All systems operational', $page);
        self::assertStringContainsString('st-bar st-bar-up', $page);
        self::assertSame(90, substr_count($page, 'class="st-bar '));
        self::assertStringContainsString('100.00 % uptime', $page);
        self::assertStringNotContainsString('127.0.0.1', $page, 'Hosts stay internal.');
        self::assertStringNotContainsString('Wings FSN-1', $page, 'Monitor names stay internal.');

        $json = json_decode($this->get('/status.json')->body(), true);
        self::assertEquals(100, $json['components'][0]['uptime_90d']);
        self::assertStringNotContainsString((string) $this->openPort, json_encode($json));
    }

    public function testClosedPortBecomesAnOutageAfterTheThreshold(): void
    {
        $admin = $this->createUser(Role::ADMIN);
        $this->actingAs($admin);
        $component = $this->component('TeamSpeak');
        $id = $this->monitor($component, 'TS3 voice', $this->closedPort);

        // One failed check is not an outage yet (threshold 2).
        $this->monitors()->runDue();
        self::assertSame('pending', $this->monitors()->find($id)['state']);
        self::assertSame(1, (int) $this->monitors()->find($id)['consecutive_failures']);
        $this->cookies = [];
        self::assertStringContainsString('All systems operational', $this->get('/status')->body());

        // Not due again within the same minute.
        self::assertSame(0, $this->monitors()->runDue()['checked']);

        $this->minutesLater(1);
        $this->monitors()->runDue();
        $monitor = $this->monitors()->find($id);
        self::assertSame('down', $monitor['state']);
        self::assertNotEmpty($monitor['last_error']);
        $page = $this->get('/status')->body();
        self::assertStringContainsString('Major outage', $page);
        self::assertStringContainsString('st-bar st-bar-major', $page);
        self::assertSame('major_outage', json_decode($this->get('/status.json')->body(), true)['status']);

        // Staff with status.manage are told; customers are not.
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_user_notifications` WHERE `type` = 'staff_monitor_down' AND `user_id` = ?", [$admin->id]));

        // A new target: the component is operational again once it answers.
        $this->actingAs($admin);
        $this->post('/admin/status/monitors/' . $id, [
            'component_id' => (string) $component, 'name' => 'TS3 voice', 'host' => '127.0.0.1', 'port' => (string) $this->openPort,
            'interval_minutes' => '1', 'timeout_seconds' => '2', 'failure_threshold' => '2', 'is_enabled' => '1',
        ]);
        self::assertSame('pending', $this->monitors()->find($id)['state'], 'A new target starts over.');
        $this->post('/admin/status/monitors/' . $id . '/check');
        self::assertSame('up', $this->monitors()->find($id)['state']);
        $this->cookies = [];
        self::assertStringContainsString('All systems operational', $this->get('/status')->body());
    }

    public function testSomeMonitorsDownIsAPartialOutage(): void
    {
        $this->actingAs($this->createUser(Role::ADMIN));
        $component = $this->component('Cloud servers');
        $this->monitor($component, 'Node 1', $this->openPort);
        $this->monitor($component, 'Node 2', $this->closedPort, ['failure_threshold' => '1']);
        $this->monitors()->runDue();

        $this->cookies = [];
        $page = $this->get('/status')->body();
        self::assertStringContainsString('Partial outage', $page);
        self::assertStringContainsString('50.00 % uptime', $page);
    }

    public function testIntervalIsRespected(): void
    {
        $this->actingAs($this->createUser(Role::ADMIN));
        $id = $this->monitor($this->component('Web'), 'HTTPS', $this->openPort, ['interval_minutes' => '5']);
        self::assertSame(1, $this->monitors()->runDue()['checked']);
        foreach ([1, 1, 1, 1] as $minutes) {
            $this->minutesLater($minutes);
            self::assertSame(0, $this->monitors()->runDue()['checked']);
        }
        $this->minutesLater(1);
        self::assertSame(1, $this->monitors()->runDue()['checked']);
        self::assertSame(2, (int) $this->db->fetchValue('SELECT `checks` FROM `nx_status_monitor_days` WHERE `monitor_id` = ?', [$id]));

        // Disabled monitors are not checked.
        $this->db->update('nx_status_monitors', ['is_enabled' => 0], ['id' => $id]);
        $this->minutesLater(10);
        self::assertSame(0, $this->monitors()->runDue()['checked']);
    }

    public function testValidationAndDeletion(): void
    {
        $this->actingAs($this->createUser(Role::ADMIN));
        $component = $this->component('Mail');
        foreach ([['host' => 'http://mail.example.com'], ['host' => 'mail.example.com:25'], ['port' => '70000'], ['interval_minutes' => '6'], ['host' => '-bad-.example']] as $bad) {
            $this->monitor($component, 'Bad', 25, $bad);
            self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_status_monitors`'), json_encode($bad) . ' must be rejected.');
        }
        $this->monitor($component, 'SMTP v6', 25, ['host' => '[2001:db8::25]']);
        self::assertSame('2001:db8::25', $this->db->fetchValue('SELECT `host` FROM `nx_status_monitors`'));
        $this->monitor($component, 'SMTP', 25, ['host' => 'Mail.Example.com']);
        self::assertSame('mail.example.com', $this->db->fetchValue("SELECT `host` FROM `nx_status_monitors` WHERE `name` = 'SMTP'"));

        // Customers cannot manage monitors.
        $this->actingAs($this->createUser());
        self::assertNotSame(200, $this->get('/admin/status/monitors/create')->status());

        // Deleting the component removes its monitors and their history.
        $this->actingAs($this->createUser(Role::ADMIN));
        $this->post('/admin/status/components/' . $component . '/delete');
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_status_monitors`'));
    }

    public function testOldHistoryIsPurged(): void
    {
        $this->actingAs($this->createUser(Role::ADMIN));
        $id = $this->monitor($this->component('Web'), 'HTTPS', $this->openPort);
        $this->db->insert('nx_status_monitor_days', ['monitor_id' => $id, 'day' => '2026-01-01', 'checks' => 10, 'up_checks' => 10, 'latency_ms_sum' => 10]);
        $this->db->insert('nx_status_monitor_days', ['monitor_id' => $id, 'day' => '2026-06-30', 'checks' => 10, 'up_checks' => 10, 'latency_ms_sum' => 10]);
        self::assertSame(1, $this->monitors()->purgeHistory());
        self::assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_status_monitor_days`'));
    }
}
