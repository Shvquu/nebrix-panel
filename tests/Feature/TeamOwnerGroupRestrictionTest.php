<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use GuzzleHttp\ClientInterface;
use Nebrix\Auth\User;
use Nebrix\Core\Config;
use Nebrix\Integration\IntegrationLogger;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\IntegrationRepository;
use Nebrix\Network\IpPoolService;
use Nebrix\Security\UrlGuard;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\FakeHttp;
use Nebrix\Tests\Support\FakeProxmox;
use Nebrix\Tests\Support\FakeRobot;
use Nebrix\Tests\Support\FakeSkrime;
use Nebrix\Tests\Support\FakeSkrimeDns;

/**
 * Regression (security review): a customer group without the "manage
 * services" right binds team members of its customers as well. Snapshots,
 * reverse DNS and DNS records used to check the signed-in member's own group
 * instead of the service owner's – the member could roll back the owner's
 * server. Remote systems are fakes.
 */
final class TeamOwnerGroupRestrictionTest extends FeatureTestCase
{
    private FakeHttp $http;

    private FakeProxmox $pve;

    private FakeRobot $robot;

    private FakeSkrime $skrime;

    private FakeSkrimeDns $skrimeDns;

    private int $groupId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new FakeHttp();
        $this->pve = new FakeProxmox();
        $this->pve->register($this->http);
        $this->robot = new FakeRobot();
        $this->robot->register($this->http);
        $this->skrime = new FakeSkrime();
        $this->skrime->register($this->http);
        $this->skrimeDns = new FakeSkrimeDns();
        $this->skrimeDns->register($this->http);
        $container = $this->app->container();
        $container->set(ClientInterface::class, fn (): ClientInterface => $this->http->client());
        $container->set(UrlGuard::class, fn (): UrlGuard => new UrlGuard(false, false, static fn (string $host): array => $host === 'skrime.eu' ? ['203.0.113.90'] : []));
        $container->set(IntegrationManager::class, fn ($c): IntegrationManager => new IntegrationManager($c->get(IntegrationRepository::class), $c->get(ClientInterface::class), $c->get(UrlGuard::class), $c->get(IntegrationLogger::class), $c->get(Config::class)));
        $this->groupId = $this->db->insert('nx_customer_groups', ['name' => 'Read only', 'discount_bp' => 0, 'can_order' => 1, 'can_manage_services' => 0, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
    }

    /** An LXC server with a snapshot and its main address in a pool with reverse DNS through Robot. */
    private function server(User $owner): Service
    {
        $integrations = $this->app->container()->get(IntegrationRepository::class);
        $proxmox = $integrations->create('proxmox', 'Cluster', true, ['base_url' => 'https://203.0.113.10:8006', 'token_id' => 'nebrix@pve!panel', 'verify_tls' => true], ['token_secret' => '0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0']);
        $robot = $integrations->create('hetzner_robot', 'Robot', true, ['base_url' => 'https://203.0.113.50', 'username' => '#ws+AbCdEf', 'pool_prefix' => 'nebrix-free', 'verify_tls' => true], ['password' => 'robot-pass']);
        $pools = $this->app->container()->get(IpPoolService::class);
        $pool = $pools->createPool('Hetzner subnet', '203.0.113.64/29', '203.0.113.65', null, null);
        $pools->setRdnsIntegration($pool, $robot);

        $services = $this->app->container()->get(ServiceRepository::class);
        $id = $services->create([
            'user_id' => $owner->id, 'integration_id' => $proxmox, 'category' => 'lxc', 'name' => 'web01', 'status' => Service::STATUS_ACTIVE,
            'billing_cycle' => 'monthly', 'recurring_amount' => 500, 'tax_rate_bp' => 1900, 'currency' => 'EUR', 'next_due_at' => '2026-12-28 00:00:00',
            'config' => ['max_snapshots' => 3, 'node' => 'pve1', 'vmid_start' => 20000, 'bridge' => 'vmbr0', 'ip_pool_id' => $pool, '_options' => ['hostname' => 'web01']],
        ]);
        $services->mergeRemote($id, ['node' => 'pve1', 'vmid' => 20000 + $id, 'type' => 'lxc', 'step' => 'done']);
        $pools->allocate($pool, $id, 4);
        $this->pve->addGuest(20000 + $id, 'lxc', $id);
        $this->pve->snapshots[20000 + $id] = [['name' => 'initial', 'description' => 'x', 'snaptime' => 1764300000]];

        return $services->find($id) ?? throw new \RuntimeException('missing');
    }

    private function domain(User $owner): Service
    {
        $integration = $this->app->container()->get(IntegrationRepository::class)->create('skrime', 'SKRIME', true, ['environment' => 'live', 'accept_terms' => true, 'dns_management' => true], ['api_key' => FakeSkrime::KEY]);
        $this->skrime->domains['muster.de'] = ['id' => 'P-1', 'handle' => 'H', 'state' => 'active', 'autoRenew' => false, 'expireAt' => '2027-11-28 00:00:00', 'nameserver' => ['ns1.skrime.eu', 'ns2.skrime.eu']];
        $this->skrimeDns->zones['muster.de'] = [['name' => '@', 'type' => 'A', 'data' => '203.0.113.10']];
        $services = $this->app->container()->get(ServiceRepository::class);
        $id = $services->create([
            'user_id' => $owner->id, 'integration_id' => $integration, 'category' => 'domain', 'name' => 'muster.de', 'status' => Service::STATUS_ACTIVE,
            'billing_cycle' => 'annually', 'recurring_amount' => 900, 'tax_rate_bp' => 1900, 'currency' => 'EUR', 'config' => ['tld' => 'de', '_options' => ['domain' => 'muster.de']],
        ]);
        $services->mergeRemote($id, ['submitted' => 'register', 'registry_ref' => 'P-1', 'registry_env' => 'live', 'domain' => 'muster.de']);

        return $services->find($id) ?? throw new \RuntimeException('missing');
    }

    /** The owner shares all services with "manage services"; the member accepts. */
    private function join(User $owner, User $member): void
    {
        $this->actingAs($owner);
        $this->post('/account/team', ['email' => $member->email, 'permissions' => ['services.manage'], 'all_services' => '1']);
        $mail = $this->lastMail('team_invitation');
        self::assertNotNull($mail);
        preg_match('#/team/invitations/([a-f0-9]{64})#', (string) $mail['html'], $match);
        self::assertNotEmpty($match[1] ?? null);
        $this->actingAs($member);
        $this->post('/team/invitations/' . $match[1] . '/accept');
    }

    public function testTeamMembersAreBoundByTheOwnersCustomerGroup(): void
    {
        $owner = $this->createUser(attributes: ['customer_group_id' => $this->groupId]);
        $member = $this->createUser(); // no group of their own: unrestricted
        $server = $this->server($owner);
        $domain = $this->domain($owner);

        // The owner is restricted by the group.
        $this->actingAs($owner);
        self::assertSame(404, $this->get('/services/' . $server->id . '/snapshots')->status());
        self::assertSame(404, $this->get('/services/' . $server->id . '/rdns')->status());
        self::assertSame(403, $this->post('/services/' . $domain->id . '/dns/records', ['type' => 'A', 'name' => 'www', 'content' => '203.0.113.11'])->status());

        // So is a team member with "manage services" on the owner's services.
        $this->join($owner, $member);
        $this->actingAs($member);
        self::assertSame(404, $this->get('/services/' . $server->id . '/snapshots')->status(), 'Snapshot page');
        self::assertSame(404, $this->post('/services/' . $server->id . '/snapshots/rollback', ['snapshot' => 'initial', 'confirm' => '1'])->status(), 'Rollback');
        self::assertSame(404, $this->post('/services/' . $server->id . '/snapshots', ['name' => 'mine'])->status(), 'Create');
        self::assertSame(404, $this->post('/services/' . $server->id . '/snapshots/delete', ['snapshot' => 'initial'])->status(), 'Delete');
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_server_snapshot_tasks WHERE service_id = ?', [$server->id]), 'Nothing was queued.');
        self::assertSame(404, $this->get('/services/' . $server->id . '/rdns')->status(), 'Reverse DNS page');
        self::assertSame(404, $this->post('/services/' . $server->id . '/rdns', ['ip' => '203.0.113.66', 'ptr' => 'hijack.example.com'])->status(), 'Reverse DNS change');
        self::assertSame(404, $this->post('/services/' . $server->id . '/rdns/delete', ['ip' => '203.0.113.66'])->status());
        self::assertSame([], $this->robot->rdns);
        self::assertSame(403, $this->post('/services/' . $domain->id . '/dns/records', ['type' => 'A', 'name' => 'www', 'content' => '203.0.113.11'])->status(), 'DNS record');
        self::assertSame(403, $this->post('/services/' . $domain->id . '/dns/records/delete', ['record' => 'abc'])->status());
        self::assertSame([], $this->skrimeDns->updates, 'No DNS change reached the registrar.');
        $dns = $this->get('/services/' . $domain->id . '/dns');
        self::assertSame(200, $dns->status(), 'The records stay visible (read-only).');
        self::assertStringNotContainsString('action="/services/' . $domain->id . '/dns/records"', $dns->body());
        self::assertSame(403, $this->post('/services/' . $server->id . '/action', ['action' => 'reboot'])->status(), 'Same rule as the service actions.');

        // With the right granted to the owner's group, the member may manage the services.
        $this->db->update('nx_customer_groups', ['can_manage_services' => 1], ['id' => $this->groupId]);
        self::assertSame(200, $this->get('/services/' . $server->id . '/snapshots')->status());
        $this->post('/services/' . $server->id . '/snapshots/rollback', ['snapshot' => 'initial', 'confirm' => '1']);
        self::assertSame('rollback', $this->db->fetchValue('SELECT action FROM nx_server_snapshot_tasks WHERE service_id = ? ORDER BY id DESC LIMIT 1', [$server->id]));
        self::assertSame(200, $this->get('/services/' . $server->id . '/rdns')->status());
        $this->post('/services/' . $server->id . '/rdns', ['ip' => '203.0.113.66', 'ptr' => 'web01.example.com']);
        self::assertSame(['203.0.113.66' => 'web01.example.com'], $this->robot->rdns);
        $this->post('/services/' . $domain->id . '/dns/records', ['type' => 'A', 'name' => 'www', 'content' => '203.0.113.11']);
        self::assertCount(1, $this->skrimeDns->updates);
    }

    public function testAMembersOwnRestrictedGroupDoesNotLimitAnUnrestrictedOwner(): void
    {
        $owner = $this->createUser();
        $member = $this->createUser(attributes: ['customer_group_id' => $this->groupId]);
        $server = $this->server($owner);
        $this->join($owner, $member);

        $this->actingAs($member);
        self::assertSame(200, $this->get('/services/' . $server->id . '/snapshots')->status(), 'The owner\'s group decides.');
    }
}
