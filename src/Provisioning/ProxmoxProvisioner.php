<?php

declare(strict_types=1);

namespace Nebrix\Provisioning;

use DateTimeImmutable;
use DateTimeZone;
use Nebrix\Auth\User;
use Nebrix\Billing\OrderException;
use Nebrix\Catalog\ProductCategory;
use Nebrix\Database\Connection;
use Nebrix\Integration\Integration;
use Nebrix\Integration\IntegrationException;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\Proxmox\ProxmoxClient;
use Nebrix\Integration\Proxmox\NodeShell;
use Nebrix\Network\IpPoolService;
use Nebrix\Server\Snapshots\SnapshotLocks;
use Nebrix\Server\SshKeys\SshKeyRepository;
use Nebrix\Server\Templates\ServerTemplateRepository;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;
use Psr\Log\LoggerInterface;

/**
 * Provisions KVM virtual machines (clone of a cloud-init template) and LXC
 * containers on Proxmox VE.
 *
 * Idempotency: the VMID is deterministic (vmid_start + service ID) and the
 * node, VMID, current step and task UPID are persisted before each remote
 * call. A retried job resumes the state machine instead of creating a second
 * guest. An existing guest is only adopted if its description carries the
 * marker "nebrix-service-<id>" written at creation time; any other guest on
 * the VMID is treated as a conflict (the hostname is customer-chosen and
 * therefore not proof of ownership).
 *
 * Addressing: with an IP pool on the product the guest gets a static IPv4
 * address (allocated once per service, released after termination);
 * otherwise DHCP. Reinstalling destroys the guest (step "destroy") and
 * re-creates it with the same VMID, address and a new root password.
 *
 * Backups (product settings "backup_storage" and "max_backups"): vzdump in
 * snapshot mode with the note "nebrix-service-<id>". Customers only ever see,
 * restore or delete backups of their own guest that carry this note and were
 * made after the service was created, so a reused VMID never exposes another
 * customer's data. A restore runs through the provisioning queue (steps
 * "restore" and "restore_start") and keeps the guest's VMID and address.
 * Terminating the service deletes its backups.
 *
 * Templates and SSH keys: besides the product's template (and the lines of
 * "reinstall_templates") a product can offer server templates (Admin →
 * Server templates); the customer chooses one when ordering and reinstalling
 * (option "os_template", reinstall value "t:<id>"). Chosen SSH keys of the
 * service owner are installed through cloud-init ("sshkeys", KVM) or
 * "ssh-public-keys" (LXC). Additional IPv4 addresses (add-ons) are attached
 * as further interfaces (net1 …) and re-attached after a reinstall.
 *
 * Snapshot rollbacks and backup restores bring back the guest configuration
 * of their time; reconcileGuest() then re-applies the current package and the
 * interfaces of the addresses assigned to the service before the guest runs
 * again (an address released in the meantime may belong to another customer).
 */
final class ProxmoxProvisioner implements Provisioner, ConsoleProvider, PackageChangeable, OrderPrecheck
{
    public function __construct(
        private readonly IntegrationManager $integrations,
        private readonly ServiceRepository $services,
        private readonly IpPoolService $ipPools,
        private readonly Connection $db,
        private readonly LoggerInterface $logger,
        private readonly NodeShell $nodeShell,
        private readonly SshKeyRepository $sshKeys,
        private readonly ServerTemplateRepository $templates,
        private readonly SnapshotLocks $snapshotLocks,
    ) {
    }

    /**
     * Order check: the chosen template must be offered by the product and the
     * chosen SSH keys must belong to the customer.
     */
    public function checkOrder(Integration $integration, array $config, User $user, array $options): void
    {
        $template = null;
        $templateId = (int) ($options['os_template'] ?? 0);
        if ($templateId > 0) {
            $template = $this->templates->offeredTemplate((int) ($config['_product_id'] ?? 0), $templateId);
            if ($template === null) {
                throw new OrderException('Choose one of the offered operating systems.');
            }
        }
        $keys = is_array($options['ssh_keys'] ?? null) ? array_map('intval', $options['ssh_keys']) : [];
        if ($keys !== [] && !$this->sshKeys->ownsAll($user->id, $keys)) {
            throw new OrderException('Choose one of your SSH keys.');
        }
        if ($keys !== [] && $template !== null && !$template['ssh_keys']) {
            throw new OrderException('The chosen operating system does not support SSH keys.');
        }
    }

    private function client(Service $service): ProxmoxClient
    {
        if ($service->integrationId === null) {
            throw new IntegrationException('No Proxmox integration is assigned to this service.');
        }

        return $this->integrations->proxmox($this->integrations->get($service->integrationId));
    }

    /** LXC root passwords: only with SSH access to the guest's node (forced command). */
    private function lxcPasswordAvailable(Service $service): bool
    {
        // Imported legacy containers carry no ownership marker, which the node script requires.
        if ($this->type($service) !== ProxmoxClient::TYPE_LXC || $service->integrationId === null || !isset($service->remote['node']) || ($service->remote['legacy'] ?? false) === true) {
            return false;
        }
        try {
            return $this->nodeShell->available($this->integrations->get($service->integrationId), (string) $service->remote['node']);
        } catch (IntegrationException) {
            return false;
        }
    }

    private function type(Service $service): string
    {
        return $service->category === ProductCategory::LXC ? ProxmoxClient::TYPE_LXC : ProxmoxClient::TYPE_QEMU;
    }

    private function hostname(Service $service): string
    {
        $hostname = (string) $service->option('hostname', 'nebrix-' . $service->id);

        return preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $hostname) === 1 ? $hostname : 'nebrix-' . $service->id;
    }

    public function provision(Service $service, User $owner): ProvisionResult
    {
        $client = $this->client($service);
        $type = $this->type($service);
        $remote = $service->remote;

        // 1. Fix node and VMID before anything is created remotely.
        if (!isset($remote['vmid'], $remote['node'])) {
            $configuredNode = (string) $service->config('node', '');
            $remote['node'] = $configuredNode !== '' ? $configuredNode : $client->pickNode();
            $remote['vmid'] = (int) $service->config('vmid_start', $type === ProxmoxClient::TYPE_LXC ? 20000 : 10000) + $service->id;
            $remote['type'] = $type;
            $remote['step'] = 'create';
            // Template and SSH keys chosen with the order (checked again: offered templates and the owner's keys only).
            $remote += $this->orderChoices($service);
            $this->services->mergeRemote($service->id, $remote);
        }

        // Static address from the product's IP pool (idempotent per service).
        $poolId = (int) $service->config('ip_pool_id', 0);
        if ($poolId > 0 && !isset($remote['ipv4'])) {
            $lease = $this->ipPools->allocate($poolId, $service->id, 4);
            $addressing = ['ipv4' => $lease['address'] . '/' . $lease['prefix'], 'gateway' => $lease['gateway'], 'dns' => implode(' ', $lease['dns'])];
            $this->services->mergeRemote($service->id, $addressing);
            $remote = $addressing + $remote;
        }
        // Static IPv6 address (otherwise SLAAC); resolvers of the IPv6 pool are added.
        $pool6Id = (int) $service->config('ip6_pool_id', 0);
        if ($pool6Id > 0 && !isset($remote['ipv6'])) {
            $lease = $this->ipPools->allocate($pool6Id, $service->id, 6);
            // Resolvers of both pools; guests use at most three.
            $dns = trim(implode(' ', array_slice(array_values(array_unique([...array_filter(explode(' ', (string) ($remote['dns'] ?? ''))), ...$lease['dns']])), 0, 3)));
            $addressing = ['ipv6' => $lease['address'] . '/' . $lease['prefix'], 'gateway6' => $lease['gateway'], 'dns' => $dns];
            $this->services->mergeRemote($service->id, $addressing);
            $remote = $addressing + $remote;
        }

        // Nothing exists remotely yet (e.g. retry after a failed create call):
        // re-evaluate the node so that a corrected product configuration applies.
        if (($remote['step'] ?? 'create') === 'create' && !isset($remote['upid']) && $client->findGuest((int) $remote['vmid']) === null) {
            $configuredNode = (string) $service->config('node', '');
            $node = $configuredNode !== '' ? $configuredNode : $client->pickNode();
            if ($node !== $remote['node']) {
                $remote['node'] = $node;
                $this->services->mergeRemote($service->id, ['node' => $node]);
            }
        }

        $node = (string) $remote['node'];
        $vmid = (int) $remote['vmid'];
        $credentials = $this->services->credentials($service);

        // 2. Wait for a pending task of the current step.
        if (isset($remote['upid'])) {
            $this->awaitTask($client, $service->id, $node, (string) $remote['upid']);
            $remote = $this->advance($service->id, $remote);
        }

        // 3. Run the remaining steps.
        while (true) {
            $step = (string) ($remote['step'] ?? 'create');

            if ($step === 'restore') {
                $this->restoreGuest($client, $service, $remote, $node, $vmid, $type);
            }

            if ($step === 'restore_reconcile') {
                // The backup brought back the configuration of its time; the guest is still stopped.
                $this->reconcileGuest($this->services->find($service->id) ?? $service);
                $remote = $this->advance($service->id, $remote);
                continue;
            }

            if ($step === 'restore_start') {
                $upid = $client->power($node, $type, $vmid, 'start');
                $this->services->mergeRemote($service->id, ['upid' => $upid]);

                throw new RetryLaterException('Waiting for the restored server to start.', 5);
            }

            if ($step === 'destroy') {
                // Reinstall: remove the old guest first (throws RetryLater while running).
                $this->destroyGuest($client, $service, $remote, $node, $vmid, $type);
                $this->services->mergeRemote($service->id, ['step' => 'create', 'destroy_upid' => null]);
                $remote['step'] = 'create';
                unset($remote['destroy_upid']);
                continue;
            }

            if ($step === 'create') {
                $existing = $client->findGuest($vmid);
                if ($existing !== null) {
                    if (!$this->isOwnGuest($client, $service, $existing, $node, $type)) {
                        throw new IntegrationException(sprintf('VM ID %d is already used by another guest ("%s"). Adjust "vmid_start" on the product.', $vmid, (string) ($existing['name'] ?? '?')));
                    }
                    // Created by an earlier attempt whose task completed.
                    $remote = $this->advance($service->id, $remote);
                    continue;
                }

                if (($credentials['password'] ?? '') === '') {
                    $credentials = ['username' => $this->loginUser($service, $remote), 'password' => self::generatePassword()];
                    $this->services->setCredentials($service->id, $credentials);
                }

                $upid = $type === ProxmoxClient::TYPE_LXC
                    ? $client->createContainer($node, $this->containerParameters($service, $vmid, (string) $credentials['password'], $remote))
                    : $client->cloneVm($node, (int) ($remote['template'] ?? $service->config('template_vmid')), [
                        'newid' => $vmid,
                        'name' => $this->hostname($service),
                        'full' => 1,
                        'storage' => (string) $service->config('storage'),
                        'description' => 'nebrix-service-' . $service->id,
                    ]);
                $this->services->mergeRemote($service->id, ['upid' => $upid]);

                throw new RetryLaterException('Waiting for Proxmox to create the guest.', 10);
            }

            if ($step === 'configure') {
                $client->updateVmConfig($node, $vmid, $this->vmParameters($service, (string) ($credentials['password'] ?? ''), $remote));
                $client->resizeDisk($node, ProxmoxClient::TYPE_QEMU, $vmid, 'scsi0', (int) $service->config('disk_gb'));
                $remote = $this->advance($service->id, $remote);
                continue;
            }

            if ($step === 'start') {
                $upid = $client->power($node, ProxmoxClient::TYPE_QEMU, $vmid, 'start');
                $this->services->mergeRemote($service->id, ['upid' => $upid]);

                throw new RetryLaterException('Waiting for the virtual machine to start.', 5);
            }

            // step === 'done'
            return new ProvisionResult(
                sprintf('pve:%s:%d', $node, $vmid),
                ['node' => $node, 'vmid' => $vmid, 'type' => $type, 'step' => 'done', 'restore_volid' => null],
                $credentials,
            );
        }
    }

    /**
     * Restore step: waits for a running backup, verifies that the backup
     * still belongs to the service, stops the guest and restores the backup
     * over it (same VMID). Ends by throwing RetryLater with the restore task
     * persisted as "upid"; the state machine then reconciles the restored
     * configuration with the panel (step "restore_reconcile") and starts the
     * guest. If the reconciliation fails, the guest stays stopped and the
     * provisioning job fails for the staff.
     *
     * @param array<string, mixed> $remote
     */
    private function restoreGuest(ProxmoxClient $client, Service $service, array $remote, string $node, int $vmid, string $type): never
    {
        $storage = $this->backupStorage($service) ?? throw new IntegrationException('Backups are not enabled for this product.');
        $volid = (string) ($remote['restore_volid'] ?? '');

        // A backup of the guest may still be running (the guest is locked then).
        if (isset($remote['backup_upid'])) {
            if ($client->taskStatus($node, (string) $remote['backup_upid'])['status'] !== 'stopped') {
                throw new RetryLaterException('Waiting for the running backup to finish before restoring.', 15);
            }
            $this->services->mergeRemote($service->id, ['backup_upid' => null]);
        }

        if (!isset($this->ownBackups($client, $service, $node, $vmid)[$volid])) {
            // Nothing has been changed yet: a retry by the staff re-activates the service unchanged.
            $this->services->mergeRemote($service->id, ['step' => 'done', 'restore_volid' => null]);

            throw new IntegrationException('The selected backup does not exist (anymore); nothing was restored.');
        }
        $existing = $client->findGuest($vmid);
        if ($existing !== null && !$this->isOwnGuest($client, $service, $existing, $node, $type)) {
            throw new IntegrationException(sprintf('VM ID %d belongs to another guest ("%s"); the backup was not restored.', $vmid, (string) ($existing['name'] ?? '?')));
        }
        if ($existing !== null && ($client->status($node, $type, $vmid)['status'] ?? '') === 'running') {
            $client->power($node, $type, $vmid, 'stop');

            throw new RetryLaterException('Waiting for the server to stop before restoring.', 10);
        }

        $upid = $client->restoreBackup($node, $type, $vmid, $volid, $storage, (string) $service->config('storage'));
        $this->services->mergeRemote($service->id, ['upid' => $upid]);

        throw new RetryLaterException('Waiting for Proxmox to restore the backup.', 15);
    }

    /**
     * @param array<string, mixed> $remote
     * @return array<string, mixed>
     */
    private function advance(int $serviceId, array $remote): array
    {
        $order = ($remote['type'] ?? '') === ProxmoxClient::TYPE_LXC
            ? ['create' => 'done']
            : ['create' => 'configure', 'configure' => 'start', 'start' => 'done'];
        $order += ['restore' => 'restore_reconcile', 'restore_reconcile' => 'restore_start', 'restore_start' => 'done'];

        $remote['step'] = $order[(string) ($remote['step'] ?? 'create')] ?? 'done';
        unset($remote['upid']);
        $this->services->mergeRemote($serviceId, ['step' => $remote['step'], 'upid' => null]);

        return $remote;
    }

    private function awaitTask(ProxmoxClient $client, int $serviceId, string $node, string $upid): void
    {
        $task = $client->taskStatus($node, $upid);
        if ($task['status'] !== 'stopped') {
            throw new RetryLaterException('Proxmox task is still running.', 10);
        }
        if ($task['exitstatus'] !== 'OK') {
            // Forget the failed task so that a manual retry starts the step again.
            $this->services->mergeRemote($serviceId, ['upid' => null]);

            throw new IntegrationException('Proxmox task failed: ' . mb_substr((string) $task['exitstatus'], 0, 200));
        }
    }

    /**
     * @param array<string, mixed> $guest entry from /cluster/resources
     */
    private function isOwnGuest(ProxmoxClient $client, Service $service, array $guest, string $node, string $type): bool
    {
        if (isset($guest['type']) && (string) $guest['type'] !== $type) {
            return false;
        }
        if (isset($guest['node']) && (string) $guest['node'] !== $node) {
            return false;
        }

        $config = $client->guestConfig($node, $type, (int) $guest['vmid']);
        $marker = 'nebrix-service-' . $service->id;

        // Guests imported from RED-Host carry no marker: accept the VMID the
        // legacy database recorded only if the guest still has the recorded
        // host name and no marker of another service (a deleted legacy VM's
        // VMID may have been reused).
        if (($service->remote['legacy'] ?? false) === true && (int) ($service->remote['vmid'] ?? 0) === (int) $guest['vmid']) {
            $legacyName = (string) $service->option('hostname', '');

            return $legacyName !== ''
                && (string) ($guest['name'] ?? $config['hostname'] ?? $config['name'] ?? '') === $legacyName
                && !str_contains((string) ($config['description'] ?? ''), 'nebrix-service-');
        }

        foreach (preg_split('/\R/', (string) ($config['description'] ?? '')) ?: [] as $line) {
            if (trim($line) === $marker) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $remote
     * @return array<string, scalar>
     */
    private function containerParameters(Service $service, int $vmid, string $password, array $remote): array
    {
        $rate = (int) $service->config('rate_mbps', 0);
        $unprivileged = (bool) $service->config('unprivileged', true);
        $ipv4 = isset($remote['ipv4']) ? sprintf('ip=%s,gw=%s', (string) $remote['ipv4'], (string) ($remote['gateway'] ?? '')) : 'ip=dhcp';

        $parameters = [
            'vmid' => $vmid,
            'hostname' => $this->hostname($service),
            'ostemplate' => (string) ($remote['template'] ?? $service->config('ostemplate')),
            'cores' => (int) $service->config('cores', 1),
            'memory' => (int) $service->config('memory_mb', 1024),
            'swap' => (int) $service->config('swap_mb', 512),
            'rootfs' => sprintf('%s:%d', (string) $service->config('storage'), (int) $service->config('disk_gb', 10)),
            'net0' => sprintf('name=eth0,bridge=%s,%s,%s%s', (string) $service->config('bridge', 'vmbr0'), $ipv4, self::ipv6Setting($remote), $rate > 0 ? ',rate=' . $rate : ''),
            'password' => $password,
            'unprivileged' => $unprivileged ? 1 : 0,
            'onboot' => 1,
            'start' => 1,
            'description' => 'nebrix-service-' . $service->id,
        ];

        // Proxmox only lets root@pam set feature flags on privileged
        // containers, so nesting is requested for unprivileged ones only.
        if ($unprivileged) {
            $parameters['features'] = 'nesting=1';
        }
        if (($remote['dns'] ?? '') !== '') {
            $parameters['nameserver'] = (string) $remote['dns'];
        }
        $keys = $this->installKeys($service, $remote);
        if ($keys !== []) {
            // Plain newline-separated authorized_keys lines (form-encoded once like every value).
            $parameters['ssh-public-keys'] = implode("\n", $keys);
        }
        // Additional IPv4 addresses (add-ons): one interface each, without a gateway.
        foreach ($this->ipPools->additionalAddresses($service->id) as $extra) {
            $parameters[$extra['guest_interface']] = self::lxcExtraInterface($extra, (string) $service->config('bridge', 'vmbr0'), $rate);
        }

        return $parameters;
    }

    /**
     * Template and SSH keys of the order (only an active template the product
     * offers; key IDs are resolved against the owner when the guest is created).
     *
     * @return array<string, mixed>
     */
    private function orderChoices(Service $service): array
    {
        $choices = [];
        $templateId = (int) $service->option('os_template', 0);
        if ($templateId > 0 && $service->productId !== null) {
            $template = $this->templates->offeredTemplate($service->productId, $templateId);
            if ($template !== null && $template['integration_id'] === $service->integrationId) {
                $choices['template'] = (string) $template['source'];
                $choices['template_id'] = $template['id'];
            } else {
                $this->logger->warning('Ordered server template is not offered (anymore); the product template is used', ['service' => $service->id, 'template' => $templateId]);
            }
        }
        $keys = $service->option('ssh_keys', []);
        if (is_array($keys) && $keys !== []) {
            $choices['ssh_key_ids'] = array_values(array_filter(array_map('intval', $keys), static fn (int $id): bool => $id > 0));
        }

        return $choices;
    }

    /**
     * Public keys to install: the chosen keys of the service owner (never of
     * anyone else), unless the template does not support SSH keys.
     *
     * @param array<string, mixed> $remote
     * @return list<string>
     */
    private function installKeys(Service $service, array $remote): array
    {
        $ids = is_array($remote['ssh_key_ids'] ?? null) ? array_map('intval', $remote['ssh_key_ids']) : [];
        if ($ids === []) {
            return [];
        }
        $template = isset($remote['template_id']) ? $this->templates->find((int) $remote['template_id']) : null;
        if ($template !== null && !$template['ssh_keys']) {
            return [];
        }

        return $this->sshKeys->publicKeys($service->userId, $ids);
    }

    /**
     * Login of the server: the template's cloud-init user (KVM) or root.
     *
     * @param array<string, mixed> $remote
     */
    private function loginUser(Service $service, array $remote): string
    {
        if ($this->type($service) !== ProxmoxClient::TYPE_QEMU || !isset($remote['template_id'])) {
            return 'root';
        }
        $user = (string) ($this->templates->find((int) $remote['template_id'])['cloud_init_user'] ?? '');

        return preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $user) === 1 ? $user : 'root';
    }

    /**
     * @param array{address: string, prefix: int, guest_interface: string} $extra
     */
    public static function lxcExtraInterface(array $extra, string $bridge, int $rate): string
    {
        return sprintf('name=eth%d,bridge=%s,ip=%s/%d%s', (int) substr($extra['guest_interface'], 3), $bridge, $extra['address'], $extra['prefix'], $rate > 0 ? ',rate=' . $rate : '');
    }

    public static function kvmExtraInterface(string $bridge, int $rate): string
    {
        return sprintf('virtio,bridge=%s%s', $bridge, $rate > 0 ? ',rate=' . $rate : '');
    }

    /**
     * @param array<string, mixed> $remote
     * @return array<string, scalar>
     */
    private function vmParameters(Service $service, string $password, array $remote): array
    {
        $rate = (int) $service->config('rate_mbps', 0);
        $parameters = [
            'cores' => (int) $service->config('cores', 2),
            'memory' => (int) $service->config('memory_mb', 2048),
            'ciuser' => $this->loginUser($service, $remote),
            'cipassword' => $password,
            'ipconfig0' => (isset($remote['ipv4']) ? sprintf('ip=%s,gw=%s', (string) $remote['ipv4'], (string) ($remote['gateway'] ?? '')) : 'ip=dhcp') . ',' . self::ipv6Setting($remote),
            'net0' => sprintf('virtio,bridge=%s%s', (string) $service->config('bridge', 'vmbr0'), $rate > 0 ? ',rate=' . $rate : ''),
            'onboot' => 1,
        ];
        if (($remote['dns'] ?? '') !== '') {
            $parameters['nameserver'] = (string) $remote['dns'];
        }
        $keys = $this->installKeys($service, $remote);
        if ($keys !== []) {
            // Proxmox expects "sshkeys" URL-encoded (spaces as %20, not "+"); the form
            // encoding of the request then encodes it a second time.
            $parameters['sshkeys'] = rawurlencode(implode("\n", $keys));
        }
        // Additional IPv4 addresses (add-ons): an extra NIC with a static address (cloud-init, no gateway).
        foreach ($this->ipPools->additionalAddresses($service->id) as $extra) {
            $parameters[$extra['guest_interface']] = self::kvmExtraInterface((string) $service->config('bridge', 'vmbr0'), $rate);
            $parameters['ipconfig' . substr($extra['guest_interface'], 3)] = sprintf('ip=%s/%d', $extra['address'], $extra['prefix']);
        }

        return $parameters;
    }

    /**
     * "ip6=…,gw6=…" for a static address, "ip6=auto" (SLAAC) otherwise.
     *
     * @param array<string, mixed> $remote
     */
    private static function ipv6Setting(array $remote): string
    {
        return isset($remote['ipv6'])
            ? sprintf('ip6=%s,gw6=%s', (string) $remote['ipv6'], (string) ($remote['gateway6'] ?? ''))
            : 'ip6=auto';
    }

    public function suspend(Service $service): void
    {
        $this->powerIfState($service, 'running', 'stop');
    }

    public function unsuspend(Service $service): void
    {
        if ($this->rollbackPending($service)) {
            // The guest stays stopped until the configuration of a rollback has been reconciled.
            $this->logger->warning('Unsuspended server not started: a snapshot rollback waits for a staff check', ['service' => $service->id]);

            return;
        }
        $this->powerIfState($service, 'stopped', 'start');
    }

    private function powerIfState(Service $service, string $state, string $action): void
    {
        [$node, $vmid, $type] = $this->guest($service);
        $client = $this->client($service);
        if ($client->findGuest($vmid) === null) {
            return;
        }
        $this->ownedGuest($service, $client);
        if (($client->status($node, $type, $vmid)['status'] ?? '') === $state) {
            $client->power($node, $type, $vmid, $action);
        }
    }

    public function terminate(Service $service): void
    {
        if (!isset($service->remote['vmid'])) {
            $this->ipPools->release($service->id);

            return; // never created
        }

        [$node, $vmid, $type] = $this->guest($service);
        $client = $this->client($service);
        $this->destroyGuest($client, $service, $service->remote, $node, $vmid, $type);
        $this->services->mergeRemote($service->id, ['destroy_upid' => null]);
        $this->deleteAllBackups($client, $service, $node, $vmid);
        $this->ipPools->release($service->id);
    }

    /**
     * The contract has ended: the customer's backups are deleted as well.
     * A failure does not block the termination; it is logged for the staff.
     */
    private function deleteAllBackups(ProxmoxClient $client, Service $service, string $node, int $vmid): void
    {
        $storage = $this->backupStorage($service);
        if ($storage === null) {
            return;
        }
        try {
            foreach (array_keys($this->ownBackups($client, $service, $node, $vmid)) as $volid) {
                $client->deleteBackup($node, $storage, $volid);
            }
        } catch (IntegrationException $exception) {
            $this->logger->error('Backups of a terminated service could not be deleted; delete them manually.', ['service' => $service->id, 'storage' => $storage, 'message' => $exception->getMessage()]);
        }
    }

    /**
     * Stops and deletes the service's guest. Returns when the guest no longer
     * exists; throws RetryLater while Proxmox works on it. Never deletes a
     * guest that does not carry the service's marker.
     *
     * @param array<string, mixed> $remote
     */
    private function destroyGuest(ProxmoxClient $client, Service $service, array $remote, string $node, int $vmid, string $type): void
    {
        if (isset($remote['destroy_upid'])) {
            $task = $client->taskStatus($node, (string) $remote['destroy_upid']);
            if ($task['status'] !== 'stopped') {
                throw new RetryLaterException('Waiting for Proxmox to delete the guest.', 10);
            }
            $this->services->mergeRemote($service->id, ['destroy_upid' => null]);
        }

        $existing = $client->findGuest($vmid);
        if ($existing === null) {
            return;
        }
        // Never delete a guest this service does not own (e.g. after a VMID conflict).
        if (!$this->isOwnGuest($client, $service, $existing, $node, $type)) {
            throw new IntegrationException(sprintf('VM ID %d belongs to another guest ("%s"); it was not deleted. Check the Proxmox cluster.', $vmid, (string) ($existing['name'] ?? '?')));
        }

        if (($client->status($node, $type, $vmid)['status'] ?? '') === 'running') {
            $client->power($node, $type, $vmid, 'stop');

            throw new RetryLaterException('Waiting for the guest to stop before deletion.', 10);
        }

        $upid = $client->destroy($node, $type, $vmid);
        $this->services->mergeRemote($service->id, ['destroy_upid' => $upid]);

        throw new RetryLaterException('Waiting for Proxmox to delete the guest.', 10);
    }

    public function status(Service $service): array
    {
        $client = $this->client($service);
        [$node, $vmid, $type] = $this->ownedGuest($service, $client);
        $status = $client->status($node, $type, $vmid);

        return [
            'state' => (string) ($status['status'] ?? 'unknown'),
            'uptime' => (int) ($status['uptime'] ?? 0),
            'cpu_percent' => round((float) ($status['cpu'] ?? 0) * 100, 1),
            'cpus' => (int) ($status['cpus'] ?? 0),
            'memory_used' => (int) ($status['mem'] ?? 0),
            'memory_total' => (int) ($status['maxmem'] ?? 0),
            'disk_used' => (int) ($status['disk'] ?? 0),
            'disk_total' => (int) ($status['maxdisk'] ?? 0),
            'net_in' => (int) ($status['netin'] ?? 0),
            'net_out' => (int) ($status['netout'] ?? 0),
            'connection' => array_filter([
                'Hostname' => $this->hostname($service),
                'IPv4' => isset($service->remote['ipv4']) ? strtok((string) $service->remote['ipv4'], '/') : '',
                'IPv6' => isset($service->remote['ipv6']) ? strtok((string) $service->remote['ipv6'], '/') : '',
                'Operating system' => isset($service->remote['template_id']) ? (string) ($this->templates->find((int) $service->remote['template_id'])['name'] ?? '') : '',
                'Node' => $node,
                'ID' => (string) $vmid,
            ], static fn (string|false $value): bool => $value !== '' && $value !== false),
        ];
    }

    public function actions(Service $service): array
    {
        $actions = [
            'start' => ServiceAction::simple('Start'),
            'shutdown' => ServiceAction::simple('Shut down', 'Shut the server down?'),
            'reboot' => ServiceAction::simple('Reboot', 'Reboot the server?'),
            'stop' => ServiceAction::simple('Force stop', 'Force-stop the server? Unsaved data may be lost.', true),
        ];
        if ($this->type($service) === ProxmoxClient::TYPE_QEMU || $this->lxcPasswordAvailable($service)) {
            $actions['reset_password'] = ServiceAction::simple('Reset root password', 'Set a new root password? The current password stops working.');
        }
        $templates = $this->reinstallTemplates($service);
        $current = isset($service->remote['template_id']) ? 't:' . (int) $service->remote['template_id'] : '';
        $fields = [
            'template' => ['label' => 'Operating system', 'rules' => 'required|string|max:255', 'type' => 'select', 'options' => $templates, 'default' => array_key_exists($current, $templates) ? $current : (string) array_key_first($templates)],
        ];
        // The owner's SSH keys only (whitelist), also when staff reinstall the server.
        $keys = $this->sshKeys->options($service->userId);
        if ($keys !== []) {
            $fields['ssh_keys'] = ['label' => 'SSH keys', 'rules' => 'nullable|array|max:10|ids', 'type' => 'checkboxes', 'options' => array_map('strval', $keys), 'help' => 'Installed for the login of the server. Templates without SSH key support ignore them.'];
        }
        $actions['reinstall'] = new ServiceAction('Reinstall', $fields, 'Reinstall the server? ALL data on the server will be deleted.', ServiceAction::REINSTALL, true);

        return $actions + $this->backupActions($service);
    }

    /**
     * @return array<string, ServiceAction>
     */
    private function backupActions(Service $service): array
    {
        $max = (int) $service->config('max_backups', 0);
        if ($this->backupStorage($service) === null || $max < 1 || !isset($service->remote['node'], $service->remote['vmid'])) {
            return [];
        }
        [$node, $vmid] = $this->guest($service);
        try {
            $backups = $this->ownBackups($this->client($service), $service, $node, $vmid);
        } catch (IntegrationException $exception) {
            // The backup storage being unavailable must not hide the other actions.
            $this->logger->warning('Backups could not be listed', ['service' => $service->id, 'message' => $exception->getMessage()]);

            return [];
        }
        $options = [];
        foreach ($backups as $volid => $backup) {
            $options[$volid] = gmdate('Y-m-d H:i', $backup['ctime']) . ' UTC (' . self::formatSize($backup['size']) . ')';
        }

        // Always offered: at the limit, the customer gets an explanatory message.
        $actions = ['backup_create' => ServiceAction::simple('Create backup', 'Create a backup of the server now? The server keeps running.')];
        if ($options !== []) {
            $field = ['backup' => ['label' => 'Backup', 'rules' => 'required|string|max:255', 'type' => 'select', 'options' => $options, 'default' => (string) array_key_first($options)]];
            $actions['backup_restore'] = new ServiceAction('Restore backup', $field, 'Restore this backup? All changes since the backup are lost. The root password is the one that was valid at the time of the backup.', ServiceAction::REINSTALL, true, 'The backup is being restored. The server restarts when the restore is finished.');
            $actions['backup_delete'] = new ServiceAction('Delete backup', $field, 'Delete this backup permanently?', ServiceAction::SYNC, true);
        }

        return $actions;
    }

    private function backupStorage(Service $service): ?string
    {
        $storage = trim((string) $service->config('backup_storage', ''));

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $storage) === 1 ? $storage : null;
    }

    /**
     * Backups that belong to this service: guest VMID, note
     * "nebrix-service-<id>" and made after the service was created. Newest
     * first.
     *
     * @return array<string, array{volid: string, ctime: int, size: int, notes: string}> volid => backup
     */
    private function ownBackups(ProxmoxClient $client, Service $service, string $node, int $vmid): array
    {
        $storage = $this->backupStorage($service);
        if ($storage === null) {
            return [];
        }
        $createdAt = (string) ($service->attributes['created_at'] ?? '');
        $since = $createdAt !== '' ? (new DateTimeImmutable($createdAt, new DateTimeZone('UTC')))->getTimestamp() : 0;
        $marker = 'nebrix-service-' . $service->id;

        $own = [];
        foreach ($client->backups($node, $storage, $vmid) as $backup) {
            if (trim($backup['notes']) === $marker && $backup['ctime'] >= $since) {
                $own[$backup['volid']] = $backup;
            }
        }
        uasort($own, static fn (array $a, array $b): int => $b['ctime'] <=> $a['ctime']);

        return $own;
    }

    public static function formatSize(int $bytes): string
    {
        return $bytes >= 1073741824 ? number_format($bytes / 1073741824, 1) . ' GB' : number_format(max(0, $bytes) / 1048576, 0) . ' MB';
    }

    /**
     * @param array<string, mixed> $input
     */
    private function performBackupAction(Service $service, ProxmoxClient $client, string $action, array $input, string $node, int $vmid): string
    {
        $storage = $this->backupStorage($service) ?? throw new ServiceStateException('Backups are not enabled for this server.');

        if ($action === 'backup_delete') {
            $volid = (string) ($input['backup'] ?? '');
            if (!isset($this->ownBackups($client, $service, $node, $vmid)[$volid])) {
                throw new ServiceStateException('The selected backup does not exist (anymore).');
            }
            $client->deleteBackup($node, $storage, $volid);

            return 'The backup has been deleted.';
        }

        // backup_create: serialised per service, so that concurrent requests
        // cannot exceed the number of backups of the product.
        return $this->db->withLock('nebrix-backup-' . $service->id, 5, function () use ($service, $client, $storage, $node, $vmid): string {
            $remote = ($this->services->find($service->id) ?? $service)->remote;
            if (isset($remote['backup_upid']) && $client->taskStatus($node, (string) $remote['backup_upid'])['status'] !== 'stopped') {
                throw new ServiceStateException('A backup is already running. Please wait until it is finished.');
            }
            if (count($this->ownBackups($client, $service, $node, $vmid)) >= (int) $service->config('max_backups', 0)) {
                throw new ServiceStateException('The maximum number of backups has been reached. Delete an old backup first.');
            }
            $upid = $client->createBackup($node, $vmid, $storage, 'nebrix-service-' . $service->id);
            $this->services->mergeRemote($service->id, ['backup_upid' => $upid]);

            return 'The backup has been started. It appears in the list when it is finished.';
        });
    }

    public function perform(Service $service, string $action, array $input = []): string
    {
        $client = $this->client($service);
        [$node, $vmid, $type] = $this->ownedGuest($service, $client);

        if ($action === 'reset_password' && $type === ProxmoxClient::TYPE_LXC) {
            if (!$this->lxcPasswordAvailable($service)) {
                throw new IntegrationException('Unsupported action.');
            }
            $password = self::generatePassword();
            // Through the forced command on the node (no Proxmox API for this); the
            // ownership of the guest was checked above and is checked again on the node.
            $this->nodeShell->setLxcRootPassword($this->integrations->get((int) $service->integrationId), $node, $vmid, $service->id, $password);
            $this->services->setCredentials($service->id, ['password' => $password] + $this->services->credentials($service));

            return 'A new root password has been set. You can view it under access data.';
        }

        if ($action === 'reset_password' && $type === ProxmoxClient::TYPE_QEMU) {
            $password = self::generatePassword();
            // The login of the server: root or the cloud-init user of its template.
            $login = (string) ($this->services->credentials($service)['username'] ?? 'root');
            $login = preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $login) === 1 ? $login : 'root';
            try {
                // Immediate change through the QEMU guest agent …
                $client->setUserPassword($node, $vmid, $login, $password);
                $message = 'A new root password has been set. You can view it under access data.';
            } catch (IntegrationException) {
                // … or through cloud-init, applied at the next boot – only if the VM has a cloud-init drive.
                $hasCloudInit = false;
                foreach ($client->guestConfig($node, ProxmoxClient::TYPE_QEMU, $vmid) as $value) {
                    $hasCloudInit = $hasCloudInit || (is_string($value) && str_contains($value, 'cloudinit'));
                }
                if (!$hasCloudInit) {
                    throw new IntegrationException('The QEMU guest agent is not running and the server has no cloud-init drive. Start the guest agent and try again.');
                }
                $client->updateVmConfig($node, $vmid, ['cipassword' => $password]);
                $message = 'The new root password takes effect after the next restart of the server. You can view it under access data.';
            }
            $this->services->setCredentials($service->id, ['password' => $password] + $this->services->credentials($service));

            return $message;
        }

        if (in_array($action, ['backup_create', 'backup_delete'], true)) {
            return $this->performBackupAction($service, $client, $action, $input, $node, $vmid);
        }
        if (!in_array($action, ['start', 'shutdown', 'reboot', 'stop'], true)) {
            throw new IntegrationException('Unsupported action.');
        }
        if (in_array($action, ['start', 'reboot'], true) && $this->rollbackPending($service)) {
            // Until the configuration restored by a rollback has been reconciled with the panel.
            throw new ServiceStateException('The server cannot be started while a snapshot rollback is being completed or checked by our support team.');
        }
        $client->power($node, $type, $vmid, $action);

        return 'The action has been sent to the server.';
    }

    public function openConsole(Service $service): array
    {
        $client = $this->client($service);
        [$node, $vmid, $type] = $this->ownedGuest($service, $client);
        $proxy = $client->vncProxy($node, $type, $vmid);

        // Proxmox uses the VNC ticket as the VNC password.
        return $client->vncWebSocketTarget($node, $type, $vmid, $proxy['port'], $proxy['ticket']) + ['password' => $proxy['ticket']];
    }

    public function prepareReinstall(Service $service, array $input): void
    {
        if (!isset($service->remote['node'], $service->remote['vmid'])) {
            throw new ServiceStateException('The server has not been created yet.');
        }
        $this->assertNoSnapshotTask($service);

        // Restore: the backup was offered from the service's own backups
        // (select whitelist); the provisioning job checks it again.
        if (isset($input['backup'])) {
            $storage = $this->backupStorage($service) ?? throw new ServiceStateException('Backups are not enabled for this server.');
            $volid = (string) $input['backup'];
            if (!ProxmoxClient::isBackupVolume($volid, $storage)) {
                throw new ServiceStateException('Choose one of the offered backups.');
            }
            $this->services->mergeRemote($service->id, ['step' => 'restore', 'upid' => null, 'destroy_upid' => null, 'restore_volid' => $volid]);

            return;
        }

        $templates = $this->reinstallTemplates($service);
        $template = (string) ($input['template'] ?? '');
        if (!array_key_exists($template, $templates)) {
            throw new ServiceStateException('Choose one of the offered operating systems.');
        }

        $templateId = null;
        if (str_starts_with($template, 't:')) {
            // A server template: offered by the product (checked again) – the source is stored, so a
            // later change of the template does not affect this reinstall.
            $chosen = $service->productId !== null ? $this->templates->offeredTemplate($service->productId, (int) substr($template, 2)) : null;
            if ($chosen === null) {
                throw new ServiceStateException('Choose one of the offered operating systems.');
            }
            $templateId = $chosen['id'];
            $template = (string) $chosen['source'];
        }
        $keys = is_array($input['ssh_keys'] ?? null) ? array_values(array_map('intval', $input['ssh_keys'])) : [];
        if (!$this->sshKeys->ownsAll($service->userId, $keys)) {
            throw new ServiceStateException('Choose one of your SSH keys.');
        }

        // New root password; the provisioning run destroys and re-creates the guest.
        $this->services->setCredentials($service->id, []);
        $this->services->mergeRemote($service->id, ['step' => 'destroy', 'upid' => null, 'destroy_upid' => null, 'template' => $template, 'template_id' => $templateId, 'ssh_key_ids' => $keys === [] ? null : $keys]);
    }

    /**
     * Snapshots and reinstalls/restores must not overlap (the guest is locked
     * or replaced while a snapshot task runs).
     */
    private function assertNoSnapshotTask(Service $service): void
    {
        $open = (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_server_snapshot_tasks` WHERE `service_id` = ? AND `status` IN ('queued', 'running')", [$service->id]);
        if ($open > 0) {
            throw new ServiceStateException('A snapshot task is still running. Please wait until it is finished.');
        }
    }

    /**
     * Client, node, VMID and type of the service's guest after the ownership
     * check (marker) – for snapshots, graphs and additional addresses.
     *
     * @return array{0: ProxmoxClient, 1: string, 2: int, 3: string}
     *
     * @throws IntegrationException
     */
    public function verifiedGuest(Service $service): array
    {
        $client = $this->client($service);
        [$node, $vmid, $type] = $this->ownedGuest($service, $client);

        return [$client, $node, $vmid, $type];
    }

    /** Whether the guest exists on Proxmox (false before creation and after deletion). */
    public function guestExists(Service $service): bool
    {
        if (!isset($service->remote['node'], $service->remote['vmid'])) {
            return false;
        }

        return $this->client($service)->findGuest((int) $service->remote['vmid']) !== null;
    }

    /**
     * Templates offered for reinstalling: the product's template first, then
     * the lines "value|Label" of the product setting "reinstall_templates",
     * then the server templates the product offers ("t:<id>").
     *
     * @return array<string, string> template => label
     */
    private function reinstallTemplates(Service $service): array
    {
        $templates = $this->legacyTemplates($service);
        if ($service->productId !== null) {
            foreach ($this->templates->offeredBy($service->productId) as $template) {
                if ($template['integration_id'] === $service->integrationId) {
                    $templates['t:' . $template['id']] = mb_substr((string) $template['name'], 0, 80);
                }
            }
        }

        return $templates;
    }

    /**
     * @return array<string, string> template => label
     */
    private function legacyTemplates(Service $service): array
    {
        $isVm = $this->type($service) === ProxmoxClient::TYPE_QEMU;
        $pattern = $isVm ? '/^\d{3,9}$/' : '/^[A-Za-z0-9._-]+:vztmpl\/[A-Za-z0-9._+-]+$/';
        $default = (string) ($isVm ? $service->config('template_vmid', '') : $service->config('ostemplate', ''));
        $templates = [];
        if (preg_match($pattern, $default) === 1) {
            $templates[$default] = 'Default image';
        }
        foreach (preg_split('/\R/', (string) $service->config('reinstall_templates', '')) ?: [] as $line) {
            [$value, $label] = array_pad(array_map('trim', explode('|', $line, 2)), 2, '');
            if (preg_match($pattern, $value) === 1) {
                $templates[$value] = $label !== '' ? mb_substr($label, 0, 60) : $value;
            }
        }

        return $templates;
    }

    /**
     * @return array{0: string, 1: int, 2: string}
     */
    /**
     * Node, VMID and type of the service's guest – after checking that the guest still
     * carries this service's marker (VMIDs are reused after a guest was deleted outside
     * the panel). Every customer-facing action goes through this check.
     *
     * @return array{0: string, 1: int, 2: string}
     */
    private function ownedGuest(Service $service, ProxmoxClient $client): array
    {
        [$node, $vmid, $type] = $this->guest($service);
        if (!$this->isOwnGuest($client, $service, ['vmid' => $vmid, 'node' => $node, 'type' => $type], $node, $type)) {
            $this->logger->warning('Proxmox guest does not carry the marker of its service', ['service' => $service->id, 'node' => $node, 'vmid' => $vmid]);

            throw new IntegrationException('The server could not be verified as belonging to this service. Please contact support.');
        }

        return [$node, $vmid, $type];
    }

    /**
     * @return array{0: string, 1: int, 2: string}
     */
    private function guest(Service $service): array
    {
        if (!isset($service->remote['node'], $service->remote['vmid'])) {
            throw new IntegrationException('The server has not been created yet.');
        }

        return [(string) $service->remote['node'], (int) $service->remote['vmid'], (string) ($service->remote['type'] ?? $this->type($service))];
    }

    public function packageKeys(Service $service): array
    {
        // The backup storage stays as it is: its archives must remain reachable (and are deleted on termination).
        $keys = ['cores', 'memory_mb', 'disk_gb', 'rate_mbps', 'max_backups', 'max_snapshots'];

        return $this->type($service) === ProxmoxClient::TYPE_LXC ? [...$keys, 'swap_mb'] : $keys;
    }

    public function packageChangeBlocker(Service $service, array $newConfig): ?string
    {
        if (!isset($service->remote['node'], $service->remote['vmid'])) {
            return 'The server has not been created yet.';
        }
        if ((int) ($newConfig['disk_gb'] ?? 0) < (int) $service->config('disk_gb', 0)) {
            return 'The disk cannot be made smaller.';
        }

        return null;
    }

    public function changePackage(Service $service, array $newConfig): ?string
    {
        $client = $this->client($service);
        [$node, $vmid, $type] = $this->ownedGuest($service, $client);
        $current = $client->guestConfig($node, $type, $vmid);
        $disk = $type === ProxmoxClient::TYPE_LXC ? 'rootfs' : 'scsi0';
        $currentSize = self::diskSizeGb((string) ($current[$disk] ?? ''));
        $newSize = (int) ($newConfig['disk_gb'] ?? 0);
        if ($currentSize !== null && $newSize < $currentSize) {
            throw new IntegrationException('The disk cannot be made smaller.');
        }

        $this->updateConfig($client, $node, $vmid, $type, $this->packageParameters($type, $current, $newConfig));
        if ($currentSize === null || $newSize > $currentSize) {
            $client->resizeDisk($node, $type, $vmid, $disk, $newSize);
        }
        // Existing snapshots contain the old package: they can no longer be restored.
        $this->snapshotLocks->lockCurrent($service, $client, $node, $type, $vmid, 'package change');

        // Containers apply CPU and memory at once; VMs only after a restart (unless hotplug is configured).
        return $type === ProxmoxClient::TYPE_QEMU ? 'CPU and memory changes take effect after the next restart of the server.' : null;
    }

    /**
     * Brings the guest configuration back in line with the panel after
     * Proxmox restored an older one (snapshot rollback, backup restore):
     *
     * - CPU, memory, swap and the network rate of the current package (the
     *   service configuration), with the same parameters as a package change;
     *   the disk is grown to the package size if it is smaller;
     * - the interfaces of the additional addresses assigned to the service
     *   (nx_ip_addresses) are re-created where they are missing or carry
     *   something else; further interfaces that carry an address of an IP
     *   pool (an address released in the meantime, possibly assigned to
     *   another customer by now) are removed. Interfaces without pool
     *   addresses (added by staff in Proxmox) are left alone.
     *
     * All changes are sent in one configuration update. Throws when the
     * configuration cannot be brought in line (e.g. the main interface
     * carries a pool address of another service) – the caller keeps the
     * guest stopped then.
     *
     * @return list<string> changed configuration keys (empty: nothing to do)
     *
     * @throws IntegrationException
     */
    public function reconcileGuest(Service $service): array
    {
        $client = $this->client($service);
        [$node, $vmid, $type] = $this->ownedGuest($service, $client);
        $current = $client->guestConfig($node, $type, $vmid);

        // Values missing in the service configuration: the defaults the guest was created with.
        $defaults = $type === ProxmoxClient::TYPE_LXC ? ['cores' => 1, 'memory_mb' => 1024, 'swap_mb' => 512] : ['cores' => 2, 'memory_mb' => 2048];
        $params = $this->packageParameters($type, $current, $service->config + $defaults);
        foreach (['cores', 'memory', 'swap'] as $key) {
            if (isset($params[$key], $current[$key]) && (string) $current[$key] === (string) $params[$key]) {
                unset($params[$key]); // already as in the package
            }
        }
        [$set, $delete] = $this->networkChanges($service, $type, $current);
        $params = $set + $params;
        $changed = [...array_keys($params), ...$delete];
        if ($delete !== []) {
            $params['delete'] = implode(',', $delete);
        }
        if ($params !== []) {
            $this->updateConfig($client, $node, $vmid, $type, $params);
        }

        $disk = $type === ProxmoxClient::TYPE_LXC ? 'rootfs' : 'scsi0';
        $currentSize = self::diskSizeGb((string) ($current[$disk] ?? ''));
        $size = (int) $service->config('disk_gb', 0);
        if ($currentSize !== null && $size > $currentSize) {
            $client->resizeDisk($node, $type, $vmid, $disk, $size);
            $changed[] = $disk;
        }
        if ($changed !== []) {
            $this->logger->info('Guest configuration reconciled with the panel', ['service' => $service->id, 'vmid' => $vmid, 'changed' => $changed]);
        }

        return $changed;
    }

    /**
     * Network changes that make the guest's interfaces match the addresses
     * assigned to the service.
     *
     * @param array<string, mixed> $current guest configuration
     * @return array{0: array<string, string>, 1: list<string>} keys to set, keys to delete
     *
     * @throws IntegrationException
     */
    private function networkChanges(Service $service, string $type, array $current): array
    {
        $lxc = $type === ProxmoxClient::TYPE_LXC;
        $bridge = (string) $service->config('bridge', 'vmbr0');
        $rate = (int) $service->config('rate_mbps', 0);
        $expected = [];
        foreach ($this->ipPools->additionalAddresses($service->id) as $extra) {
            $expected[$extra['guest_interface']] = $extra;
        }

        // Interface numbers present on the guest (KVM: NIC and/or cloud-init line).
        $numbers = [];
        foreach (array_keys($current) as $key) {
            if (preg_match('/^(net|ipconfig)(\d+)$/', (string) $key, $match) === 1 && (!$lxc || $match[1] === 'net')) {
                $numbers[(int) $match[2]] = true;
            }
        }
        ksort($numbers);
        $carried = [];
        $all = [];
        foreach (array_keys($numbers) as $n) {
            $carried[$n] = self::interfaceAddresses((string) ($current[$lxc ? 'net' . $n : 'ipconfig' . $n] ?? ''));
            $all = [...$all, ...$carried[$n]];
        }
        $owners = $this->ipPools->owners(array_values(array_unique($all)));

        $set = [];
        $delete = [];
        foreach (array_keys($numbers) as $n) {
            $interface = 'net' . $n;
            $managed = array_values(array_filter($carried[$n], static fn (string $address): bool => array_key_exists($address, $owners)));
            if ($n === 0) {
                foreach ($managed as $address) {
                    if ($owners[$address] !== $service->id) {
                        throw new IntegrationException(sprintf('The main interface of the guest carries the address %s, which is not assigned to this server.', $address));
                    }
                }
                continue;
            }
            if (isset($expected[$interface])) {
                $extra = $expected[$interface];
                $line = (string) ($current[$interface] ?? '');
                if ($line === '' || $managed !== [$extra['address']]) {
                    // Missing or carrying something else: the interface of the assigned address.
                    if ($lxc) {
                        $set[$interface] = self::lxcExtraInterface($extra, $bridge, $rate);
                    } else {
                        if ($line === '') {
                            $set[$interface] = self::kvmExtraInterface($bridge, $rate);
                        } elseif (self::withRate($line, $rate) !== $line) {
                            $set[$interface] = self::withRate($line, $rate);
                        }
                        $set['ipconfig' . $n] = sprintf('ip=%s/%d', $extra['address'], $extra['prefix']);
                    }
                } elseif (self::withRate($line, $rate) !== $line) {
                    $set[$interface] = self::withRate($line, $rate); // the rate of the current package
                }
                continue;
            }
            if ($managed !== []) {
                // A pool address that is not (or no longer) assigned to this interface of the server.
                if (isset($current[$interface])) {
                    $delete[] = $interface;
                }
                if (!$lxc && isset($current['ipconfig' . $n])) {
                    $delete[] = 'ipconfig' . $n;
                }
            }
        }
        foreach ($expected as $interface => $extra) {
            $n = (int) substr($interface, 3);
            if (!isset($numbers[$n])) {
                $set[$interface] = $lxc ? self::lxcExtraInterface($extra, $bridge, $rate) : self::kvmExtraInterface($bridge, $rate);
                if (!$lxc) {
                    $set['ipconfig' . $n] = sprintf('ip=%s/%d', $extra['address'], $extra['prefix']);
                }
            }
        }

        return [$set, $delete];
    }

    /**
     * Static addresses of an interface line ("ip=…/24", "ip6=…/64"), canonical.
     *
     * @return list<string>
     */
    public static function interfaceAddresses(string $line): array
    {
        preg_match_all('#(?:^|,)ip6?=([0-9A-Fa-f.:]+)(?:/\d+)?(?=,|$)#', $line, $matches);
        $addresses = [];
        foreach ($matches[1] as $candidate) {
            $binary = @inet_pton($candidate);
            if ($binary !== false) {
                $addresses[] = (string) inet_ntop($binary);
            }
        }

        return array_values(array_unique($addresses));
    }

    /**
     * Configuration parameters of a package: cores, memory, swap (LXC) and the
     * network rate, which is part of net0 (the rest of the line – MAC address,
     * bridge, IP – stays unchanged).
     *
     * @param array<string, mixed> $current guest configuration
     * @param array<string, mixed> $config package configuration
     * @return array<string, scalar>
     */
    private function packageParameters(string $type, array $current, array $config): array
    {
        $params = [
            'cores' => (int) ($config['cores'] ?? 1),
            'memory' => (int) ($config['memory_mb'] ?? 1024),
        ];
        if ($type === ProxmoxClient::TYPE_LXC) {
            $params['swap'] = (int) ($config['swap_mb'] ?? 0);
        }
        $net = (string) ($current['net0'] ?? '');
        if ($net !== '') {
            $updated = self::withRate($net, (int) ($config['rate_mbps'] ?? 0));
            if ($updated !== $net) {
                $params['net0'] = $updated;
            }
        }

        return $params;
    }

    /** An interface line with the given rate limit (0 = none). */
    private static function withRate(string $line, int $rate): string
    {
        return (string) preg_replace('/,rate=[0-9.]+/', '', $line) . ($rate > 0 ? ',rate=' . $rate : '');
    }

    /**
     * @param array<string, scalar> $params
     */
    private function updateConfig(ProxmoxClient $client, string $node, int $vmid, string $type, array $params): void
    {
        if ($type === ProxmoxClient::TYPE_LXC) {
            $client->updateContainerConfig($node, $vmid, $params);
        } else {
            $client->updateVmConfig($node, $vmid, $params);
        }
    }

    /**
     * Whether a snapshot rollback of the service is open or waits for a check
     * by the staff (the guest must not be started meanwhile).
     */
    public function rollbackPending(Service $service): bool
    {
        return (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM `nx_server_snapshot_tasks` WHERE `service_id` = ? AND `action` = 'rollback' AND (`status` IN ('queued', 'running') OR `needs_review` = 1)",
            [$service->id],
        ) > 0;
    }

    /** Size of a Proxmox disk line ("local-lvm:vm-100-disk-0,size=40G") in GB. */
    public static function diskSizeGb(string $line): ?int
    {
        if (preg_match('/(?:^|,)size=(\d+(?:\.\d+)?)([KMGT])?/', $line, $match) !== 1) {
            return null;
        }
        $factor = match ($match[2] ?? 'G') {
            'K' => 1 / (1024 * 1024),
            'M' => 1 / 1024,
            'T' => 1024,
            default => 1,
        };

        return (int) ceil((float) $match[1] * $factor);
    }

    public static function generatePassword(int $length = 20): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $password = '';
        for ($i = 0; $i < $length; $i++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $password;
    }
}
