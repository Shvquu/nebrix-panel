<?php

declare(strict_types=1);

namespace Nebrix\Tests\Integration\Integrations;

use DateTimeImmutable;
use Nebrix\Integration\IntegrationException;
use Nebrix\Integration\Proxmox\ProxmoxIpv4Addon;
use Nebrix\Network\IpPoolService;
use Nebrix\Provisioning\ProxmoxProvisioner;
use Nebrix\Provisioning\RetryLaterException;
use Nebrix\Provisioning\ServiceActionRunner;
use Nebrix\Provisioning\ServiceStateException;
use Nebrix\Server\ServerFeatures;
use Nebrix\Server\Snapshots\SnapshotJob;
use Nebrix\Server\Snapshots\SnapshotLocks;
use Nebrix\Server\Snapshots\SnapshotService;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;
use Nebrix\Tests\Support\FakeHttp;
use Nebrix\Tests\Support\FakeProxmox;

/**
 * Snapshot rollbacks restore the guest configuration of the snapshot's time
 * (Proxmox includes it). After the rollback the configuration must match the
 * panel again – current package, interfaces of the assigned addresses only –
 * before the guest runs; otherwise it stays stopped for a staff check.
 * Snapshots older than a package change or an address removal cannot be
 * restored. Against the Proxmox fake.
 */
final class SnapshotRollbackReconcileTest extends IntegrationTestCase
{
    private FakeProxmox $pve;

    private int $integrationId;

    private int $poolId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->integrationId = $this->createIntegration('proxmox', ['base_url' => 'https://203.0.113.10:8006', 'token_id' => 'nebrix@pve!panel', 'verify_tls' => true], ['token_secret' => '0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0']);
        $this->pve = new FakeProxmox();
        $this->pve->register($this->http);
        // 203.0.113.34–.38 usable (.33 is the gateway).
        $this->poolId = $this->pools()->createPool('Public', '203.0.113.32/29', '203.0.113.33', '1.1.1.1', null);
    }

    private function pools(): IpPoolService
    {
        return $this->app->container()->get(IpPoolService::class);
    }

    private function snapshots(): SnapshotService
    {
        return $this->app->container()->get(SnapshotService::class);
    }

    /**
     * An active server with its main address from the pool (203.0.113.34 for the first one).
     *
     * @param array<string, string> $guestConfig
     */
    private function server(string $category, array $guestConfig = []): Service
    {
        $lxc = $category === 'lxc';
        $service = $this->createService($this->createUser(), $category, $this->integrationId, [
            'node' => 'pve1', 'vmid_start' => $lxc ? 20000 : 10000, 'storage' => 'local-lvm', 'bridge' => 'vmbr1', 'ip_pool_id' => $this->poolId,
            'cores' => 2, 'memory_mb' => 2048, 'swap_mb' => 512, 'disk_gb' => 10, 'rate_mbps' => 50, 'max_snapshots' => 3,
        ]);
        $vmid = ($lxc ? 20000 : 10000) + $service->id;
        $main = $this->pools()->allocate($this->poolId, $service->id, 4)['address'];
        $this->app->container()->get(ServiceRepository::class)->mergeRemote($service->id, ['node' => 'pve1', 'vmid' => $vmid, 'type' => $lxc ? 'lxc' : 'qemu', 'step' => 'done', 'ipv4' => $main . '/29', 'gateway' => '203.0.113.33']);
        $this->db->update('nx_services', ['status' => 'active'], ['id' => $service->id]);
        $this->pve->addGuest($vmid, $lxc ? 'lxc' : 'qemu', $service->id, $guestConfig + ($lxc
            ? ['cores' => '2', 'memory' => '2048', 'swap' => '512', 'rootfs' => 'local-lvm:vm-' . $vmid . '-disk-0,size=10G', 'net0' => 'name=eth0,bridge=vmbr1,hwaddr=BC:24:11:00:00:01,ip=' . $main . '/29,gw=203.0.113.33,rate=50']
            : ['cores' => '2', 'memory' => '2048', 'scsi0' => 'local-lvm:vm-' . $vmid . '-disk-0,size=10G', 'net0' => 'virtio=BC:24:11:00:00:01,bridge=vmbr1,rate=50', 'ipconfig0' => 'ip=' . $main . '/29,gw=203.0.113.33']));

        return $this->reload($service->id);
    }

    private function vmid(Service $service): int
    {
        return (int) $service->remote['vmid'];
    }

    /** Runs the queued snapshot jobs (Proxmox tasks complete in between). */
    private function runJobs(): void
    {
        $job = $this->app->container()->get(SnapshotJob::class);
        foreach ($this->db->fetchAll("SELECT id, payload FROM nx_jobs WHERE type = 'service.snapshot' AND status = 'pending' ORDER BY id") as $row) {
            $this->db->update('nx_jobs', ['status' => 'completed'], ['id' => $row['id']]);
            for ($i = 0; $i < 8; $i++) {
                try {
                    $job->handle((array) json_decode((string) $row['payload'], true));
                    break;
                } catch (RetryLaterException) {
                    $this->pve->finishTasks();
                }
            }
        }
    }

    /** @return array<string, mixed> */
    private function task(int $id): array
    {
        return (array) $this->db->fetchOne('SELECT * FROM nx_server_snapshot_tasks WHERE id = ?', [$id]);
    }

    /**
     * Changing requests to the guest, in order ("PUT lxc/20001/config").
     *
     * @return list<string>
     */
    private function changes(int $vmid, int $from = 0): array
    {
        $calls = [];
        foreach (array_slice($this->http->history, $from) as $entry) {
            $request = $entry['request'];
            $path = $request->getUri()->getPath();
            if ($request->getMethod() !== 'GET' && preg_match('#^/api2/json/nodes/pve1/(lxc|qemu)/' . $vmid . '(/|$)#', $path) === 1) {
                $calls[] = $request->getMethod() . ' ' . substr($path, strlen('/api2/json/nodes/pve1/'));
            }
        }

        return $calls;
    }

    /** The form of the last configuration update of the guest. */
    private function lastConfigUpdate(int $vmid, string $method): array
    {
        $requests = $this->http->requests($method, '/api2/json/nodes/pve1/(lxc|qemu)/' . $vmid . '/config');
        self::assertNotSame([], $requests);

        return FakeHttp::form(end($requests));
    }

    public function testContainerRollbackRemovesReleasedAddressesAndRestoresThePackage(): void
    {
        $service = $this->server('lxc');
        $vmid = $this->vmid($service);
        $addon = $this->app->container()->get(ProxmoxIpv4Addon::class);
        self::assertSame('203.0.113.35', $addon->attach($service, 'addon:41')['address']);
        $taken = $this->snapshots()->request($this->reload($service->id), 'create', 'before', null, null, null);
        $this->runJobs();
        self::assertSame('done', $this->task($taken)['status']);
        self::assertSame('203.0.113.36', $addon->attach($this->reload($service->id), 'addon:42')['address'], 'Added after the snapshot.');

        // Released without marking the snapshots (e.g. before this protection existed) and handed
        // to another customer; the package was reduced and the rate limit lowered.
        $this->pools()->releaseAdditional('addon:41');
        unset($this->pve->guests[$vmid]['config']['net1']);
        $other = $this->createService($this->createUser(), 'lxc', $this->integrationId, ['ip_pool_id' => $this->poolId]);
        self::assertSame('203.0.113.35', $this->pools()->allocateAdditional($this->poolId, $other->id, 'addon:99')['address']);
        $this->app->container()->get(ServiceRepository::class)->update($service->id, ['config' => ['cores' => 1, 'memory_mb' => 1024, 'swap_mb' => 256, 'rate_mbps' => 20] + $service->config]);

        $before = count($this->http->history);
        $rollback = $this->snapshots()->request($this->reload($service->id), 'rollback', 'before', null, $service->userId, null);
        $this->runJobs();

        $guest = 'lxc/' . $vmid;
        self::assertSame(['POST ' . $guest . '/snapshot/before/rollback', 'PUT ' . $guest . '/config', 'POST ' . $guest . '/status/start'], $this->changes($vmid, $before), 'Reconciled while stopped, then started.');
        self::assertSame([], FakeHttp::form($this->http->requests('POST', '/api2/json/nodes/pve1/lxc/' . $vmid . '/snapshot/before/rollback')[0]), 'Proxmox does not start the guest itself.');
        self::assertSame([
            'net2' => 'name=eth2,bridge=vmbr1,ip=203.0.113.36/29,rate=20',
            'cores' => '1',
            'memory' => '1024',
            'swap' => '256',
            'net0' => 'name=eth0,bridge=vmbr1,hwaddr=BC:24:11:00:00:01,ip=203.0.113.34/29,gw=203.0.113.33,rate=20',
            'delete' => 'net1',
        ], $this->lastConfigUpdate($vmid, 'PUT'));
        $config = $this->pve->guests[$vmid]['config'];
        self::assertArrayNotHasKey('net1', $config, 'The address of the other customer is gone.');
        self::assertSame('running', $this->pve->guests[$vmid]['status']);
        self::assertSame('done', $this->task($rollback)['status']);
        self::assertSame('reconciled', $this->task($rollback)['phase']);
    }

    public function testVirtualMachineRollbackReconcilesNicsAndCloudInitAndKeepsManualNics(): void
    {
        // Interfaces staff added in Proxmox (no pool address) are left alone.
        $service = $this->server('vps', ['net3' => 'virtio=BC:24:11:00:00:09,bridge=vmbr9', 'net4' => 'virtio=BC:24:11:00:00:0A,bridge=vmbr2', 'ipconfig4' => 'ip=10.0.0.5/24']);
        $vmid = $this->vmid($service);
        $addon = $this->app->container()->get(ProxmoxIpv4Addon::class);
        $addon->attach($service, 'addon:41'); // .35 on net1
        $this->snapshots()->request($this->reload($service->id), 'create', 'before', null, null, null);
        $this->runJobs();
        $addon->attach($this->reload($service->id), 'addon:42'); // .36 on net2, after the snapshot
        $this->pools()->releaseAdditional('addon:41');
        unset($this->pve->guests[$vmid]['config']['net1'], $this->pve->guests[$vmid]['config']['ipconfig1']);
        $this->pve->guests[$vmid]['status'] = 'stopped';

        $before = count($this->http->history);
        $rollback = $this->snapshots()->request($this->reload($service->id), 'rollback', 'before', null, null, null);
        $this->runJobs();

        $guest = 'qemu/' . $vmid;
        self::assertSame(['POST ' . $guest . '/snapshot/before/rollback', 'POST ' . $guest . '/config'], $this->changes($vmid, $before), 'Stopped before: not started.');
        self::assertSame([
            'net2' => 'virtio,bridge=vmbr1,rate=50',
            'ipconfig2' => 'ip=203.0.113.36/29',
            'delete' => 'net1,ipconfig1',
        ], $this->lastConfigUpdate($vmid, 'POST'), 'Package unchanged: only the network is corrected.');
        $config = $this->pve->guests[$vmid]['config'];
        self::assertSame('virtio=BC:24:11:00:00:09,bridge=vmbr9', $config['net3']);
        self::assertSame('ip=10.0.0.5/24', $config['ipconfig4']);
        self::assertSame('stopped', $this->pve->guests[$vmid]['status']);
        self::assertSame('done', $this->task($rollback)['status']);

        // Nothing left to correct: a second reconciliation sends nothing.
        $count = count($this->http->requests('POST', '/api2/json/nodes/pve1/qemu/' . $vmid . '/config'));
        self::assertSame([], $this->app->container()->get(ProxmoxProvisioner::class)->reconcileGuest($this->reload($service->id)));
        self::assertCount($count, $this->http->requests('POST', '/api2/json/nodes/pve1/qemu/' . $vmid . '/config'));
    }

    public function testAGuestLeftRunningByTheRollbackIsStoppedBeforeTheReconciliation(): void
    {
        $service = $this->server('lxc');
        $vmid = $this->vmid($service);
        // The snapshot still has an interface with a pool address that is free by now.
        $this->pve->snapshots[$vmid] = [['name' => 'one', 'description' => '', 'snaptime' => 1764300000, 'config' => $this->pve->guests[$vmid]['config'] + ['net1' => 'name=eth1,bridge=vmbr1,ip=203.0.113.37/29']]];
        $this->pve->guests[$vmid]['status'] = 'stopped';
        $taskId = $this->snapshots()->request($service, 'rollback', 'one', null, null, null);
        try {
            $this->snapshots()->process($taskId);
        } catch (RetryLaterException) {
        }
        // A rollback queued before the reconciliation existed (no phase): Proxmox started the guest.
        $this->db->update('nx_server_snapshot_tasks', ['phase' => null], ['id' => $taskId]);
        $this->pve->guests[$vmid]['status'] = 'running';
        $this->pve->finishTasks();

        $before = count($this->http->history);
        $this->runJobs();
        $guest = 'lxc/' . $vmid;
        self::assertSame(['POST ' . $guest . '/status/stop', 'PUT ' . $guest . '/config', 'POST ' . $guest . '/status/start'], $this->changes($vmid, $before));
        self::assertSame(['delete' => 'net1'], $this->lastConfigUpdate($vmid, 'PUT'));
        self::assertSame('done', $this->task($taskId)['status']);
        self::assertSame('running', $this->pve->guests[$vmid]['status']);
    }

    public function testFailedReconciliationKeepsTheServerStoppedUntilStaffCheckIt(): void
    {
        $service = $this->server('lxc');
        $vmid = $this->vmid($service);
        $other = $this->createService($this->createUser(), 'lxc', $this->integrationId, ['ip_pool_id' => $this->poolId]);
        $foreign = $this->pools()->allocate($this->poolId, $other->id, 4)['address'];
        // A snapshot whose main interface carries an address of another customer.
        $old = $this->pve->guests[$vmid]['config'];
        $old['net0'] = 'name=eth0,bridge=vmbr1,ip=' . $foreign . '/29,gw=203.0.113.33,rate=50';
        $this->pve->snapshots[$vmid] = [['name' => 'odd', 'description' => '', 'snaptime' => 1764300000, 'config' => $old]];

        $rollback = $this->snapshots()->request($service, 'rollback', 'odd', null, null, null);
        $this->runJobs();

        $guest = 'lxc/' . $vmid;
        self::assertSame(['POST ' . $guest . '/snapshot/odd/rollback'], $this->changes($vmid), 'No configuration change, no start.');
        self::assertSame('stopped', $this->pve->guests[$vmid]['status']);
        $task = $this->task($rollback);
        self::assertSame('failed', $task['status']);
        self::assertSame(1, (int) $task['needs_review']);
        self::assertStringContainsString($foreign, (string) $task['error']);
        self::assertStringContainsString('Snapshot rollback', (string) $this->reload($service->id)->attributes['last_error']);
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'service.snapshot_rollback_review' AND target_id = ?", [$service->id]));

        // The server cannot be started (customer or staff), not even by an unsuspension.
        $runner = $this->app->container()->get(ServiceActionRunner::class);
        foreach (['start', 'reboot'] as $action) {
            try {
                $runner->run($this->reload($service->id), $action, [], $service->userId, null);
                self::fail('Started during the review: ' . $action);
            } catch (ServiceStateException $exception) {
                self::assertStringContainsString('cannot be started', $exception->getMessage());
            }
        }
        $this->app->container()->get(ProxmoxProvisioner::class)->unsuspend($this->reload($service->id));
        self::assertSame([], $this->http->requests('POST', '/api2/json/nodes/pve1/lxc/' . $vmid . '/status/start'));
        self::assertStringContainsString('checked by our support team', (string) $this->snapshots()->blocker($this->reload($service->id)));
        $features = $this->app->container()->get(ServerFeatures::class)->forService($this->reload($service->id));
        self::assertSame([$rollback], array_map('intval', array_column($features['rollback_review'], 'id')));

        // Staff check: still wrong → stays flagged; fixed in Proxmox → cleared.
        try {
            $this->snapshots()->recheck($service->id, $rollback, 1, null);
            self::fail('A wrong main interface was accepted.');
        } catch (IntegrationException) {
        }
        self::assertSame(1, (int) $this->task($rollback)['needs_review']);
        self::assertFalse($this->snapshots()->recheck($other->id, $rollback, 1, null), 'Bound to its service.');
        $staff = $this->createUser('admin');
        $this->pve->guests[$vmid]['config']['net0'] = 'name=eth0,bridge=vmbr1,ip=203.0.113.34/29,gw=203.0.113.33,rate=50';
        self::assertTrue($this->snapshots()->recheck($service->id, $rollback, $staff->id, '198.51.100.9'));
        self::assertSame(0, (int) $this->task($rollback)['needs_review']);
        self::assertSame($staff->id, (int) $this->task($rollback)['reviewed_by']);
        self::assertNull($this->reload($service->id)->attributes['last_error']);
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'service.snapshot_rollback_checked' AND actor_id = ?", [$staff->id]));
        $runner->run($this->reload($service->id), 'start', [], $service->userId, null);
        self::assertCount(1, $this->http->requests('POST', '/api2/json/nodes/pve1/lxc/' . $vmid . '/status/start'));
    }

    public function testAFailedRollbackIsReconciledButNotStartedAndAJobFailureIsFlagged(): void
    {
        $service = $this->server('lxc');
        $vmid = $this->vmid($service);
        $this->pve->snapshots[$vmid] = [['name' => 'one', 'description' => '', 'snaptime' => 1764300000]];
        // The current configuration has a higher rate than the package (e.g. changed by hand).
        $this->pve->guests[$vmid]['config']['net0'] .= '0';

        $this->pve->rollbackFails = true;
        $failed = $this->snapshots()->request($service, 'rollback', 'one', null, null, null);
        $this->runJobs();
        self::assertSame('failed', $this->task($failed)['status']);
        self::assertSame(0, (int) $this->task($failed)['needs_review']);
        self::assertStringContainsString('Proxmox:', (string) $this->task($failed)['error']);
        self::assertSame(['net0' => 'name=eth0,bridge=vmbr1,hwaddr=BC:24:11:00:00:01,ip=203.0.113.34/29,gw=203.0.113.33,rate=50'], $this->lastConfigUpdate($vmid, 'PUT'));
        self::assertSame([], $this->http->requests('POST', '/api2/json/nodes/pve1/lxc/' . $vmid . '/status/(start|stop)'), 'The running guest is left running.');

        // All attempts used while the rollback ran (e.g. Proxmox unreachable): flagged, stopped.
        $this->pve->rollbackFails = false;
        $taskId = $this->snapshots()->request($this->reload($service->id), 'rollback', 'one', null, null, null);
        try {
            $this->snapshots()->process($taskId);
        } catch (RetryLaterException) {
        }
        self::assertSame('running', $this->task($taskId)['status']);
        $this->pve->guests[$vmid]['status'] = 'running';
        $this->snapshots()->failed($taskId, 'Proxmox unreachable');
        self::assertSame('failed', $this->task($taskId)['status']);
        self::assertSame(1, (int) $this->task($taskId)['needs_review']);
        self::assertSame('stopped', $this->pve->guests[$vmid]['status'], 'Kept stopped.');
    }

    public function testSnapshotsBeforeAPackageChangeOrAnAddressRemovalCannotBeRestored(): void
    {
        $this->clock()->freeze(new DateTimeImmutable('2025-11-28 03:00:00', new \DateTimeZone('UTC')));
        $service = $this->server('lxc');
        $vmid = $this->vmid($service);
        $snapshots = $this->snapshots();
        $snapshots->request($service, 'create', 'one', null, null, null);
        $this->runJobs();
        self::assertTrue($snapshots->snapshots($this->reload($service->id))[0]['restorable']);

        // Package change: the snapshots that exist now are marked.
        $this->app->container()->get(ProxmoxProvisioner::class)->changePackage($this->reload($service->id), ['cores' => 4, 'memory_mb' => 4096, 'swap_mb' => 512, 'disk_gb' => 20, 'rate_mbps' => 50] + $service->config);
        $service = $this->reload($service->id);
        self::assertSame(['one@1764300000'], $service->remote['snapshot_locks']);
        self::assertSame(1764298800, $service->remote['snapshot_barrier']);
        self::assertFalse($snapshots->snapshots($service)[0]['restorable']);
        try {
            $snapshots->request($service, 'rollback', 'one', null, null, null);
            self::fail('An old snapshot was rolled back.');
        } catch (ServiceStateException $exception) {
            self::assertSame(SnapshotService::NOT_RESTORABLE, $exception->getMessage());
        }

        // A snapshot taken afterwards can be restored; one requested before a later change fails unexecuted.
        $snapshots->request($service, 'create', 'two', null, null, null);
        $this->runJobs();
        $rollback = $snapshots->request($this->reload($service->id), 'rollback', 'two', null, null, null);
        $addon = $this->app->container()->get(ProxmoxIpv4Addon::class);
        $addon->attach($this->reload($service->id), 'addon:7');
        $addon->detach($this->reload($service->id), 'addon:7');
        self::assertSame(['one@1764300000', 'two@1764300001'], $this->reload($service->id)->remote['snapshot_locks'], 'Address removal marks them too.');
        $this->runJobs();
        self::assertSame('failed', $this->task($rollback)['status']);
        self::assertSame([], $this->http->requests('POST', '/api2/json/nodes/pve1/lxc/' . $vmid . '/snapshot/two/rollback'));

        // Without a listing (Proxmox error) the time of the change still applies.
        $snapshots->request($this->reload($service->id), 'create', 'three', null, null, null);
        $this->runJobs();
        self::assertTrue(SnapshotLocks::restorable($this->reload($service->id), ['name' => 'three', 'snaptime' => 1764300002]));
        $this->clock()->freeze(new DateTimeImmutable('2025-11-28 03:30:00', new \DateTimeZone('UTC')));
        $this->app->container()->get(SnapshotLocks::class)->lock($service->id, [], 'test');
        self::assertFalse(SnapshotLocks::restorable($this->reload($service->id), ['name' => 'three', 'snaptime' => 1764300002]));
        self::assertTrue(SnapshotLocks::restorable($this->reload($service->id), ['name' => 'four', 'snaptime' => 1764300601]));
    }

    public function testInterfaceAddressesAreParsedCanonically(): void
    {
        self::assertSame(['203.0.113.5', '2001:db8::5'], ProxmoxProvisioner::interfaceAddresses('name=eth0,bridge=vmbr0,ip=203.0.113.5/24,gw=203.0.113.1,ip6=2001:0db8:0::5/64,gw6=fe80::1'));
        self::assertSame([], ProxmoxProvisioner::interfaceAddresses('name=eth0,bridge=vmbr0,ip=dhcp,ip6=auto'));
        self::assertSame(['198.51.100.7'], ProxmoxProvisioner::interfaceAddresses('ip=198.51.100.7/32'));
        self::assertSame([], ProxmoxProvisioner::interfaceAddresses('virtio=BC:24:11:00:00:01,bridge=vmbr0,rate=50'));
    }
}
