<?php

declare(strict_types=1);

namespace Nebrix\Provisioning;

use Nebrix\Auth\User;
use Nebrix\Billing\OrderException;
use Nebrix\Database\Connection;
use Nebrix\Integration\Integration;
use Nebrix\Integration\IntegrationException;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\Mailcow\MailcowClient;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;

/**
 * E-mail hosting on mailcow: one mail domain per service with the limits of
 * the package (mailboxes, aliases, storage for the whole domain). Customers
 * manage mailboxes and aliases in the panel; optionally a mailcow domain
 * administrator ("nxmail<service-id>") opens the mailcow interface by single
 * sign-on.
 *
 * Ownership: the domain description is "nebrix-service-<id>". Provisioning
 * adopts an existing domain only with this marker, and terminating deletes
 * only such a domain, so a service can never take over or delete a domain
 * that was created by hand or belongs to another service.
 */
final class MailcowProvisioner implements Provisioner, OrderPrecheck, PackageChangeable
{
    private const DOMAIN = '/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';
    private const LOCAL_PART_RULE = 'required|string|max:64|regex:/^[a-z0-9]([a-z0-9._+-]{0,62}[a-z0-9])?$/';
    private const PASSWORD_RULE = 'required|string|min:10|max:128';

    /** mailcow error keys => customer-facing messages (ServiceStateException is shown to customers). */
    private const CUSTOMER_ERRORS = [
        'object_exists' => 'This address already exists.',
        'is_alias_or_mailbox' => 'This address already exists as a mailbox or alias.',
        'max_mailbox_exceeded' => 'All mailboxes of your package are in use. Delete a mailbox or upgrade your package.',
        'max_alias_exceeded' => 'All aliases of your package are in use. Delete an alias or upgrade your package.',
        'mailbox_quota_exceeded' => 'Not enough free storage in your package. Choose less storage or upgrade your package.',
        'mailbox_quota_left_exceeded' => 'Not enough free storage in your package. Choose less storage or upgrade your package.',
        'mailbox_quota_exceeds_domain_quota' => 'Not enough free storage in your package. Choose less storage or upgrade your package.',
        'password_complexity' => 'The password does not meet the requirements of the mail server. Use a longer password with letters, digits and special characters.',
        'goto_invalid' => 'The destination address is not valid.',
        'mailboxes_in_use' => 'The new package has fewer mailboxes than are in use.',
        'aliases_in_use' => 'The new package has fewer aliases than are in use.',
        'max_quota_in_use' => 'The new package has less storage than is in use.',
    ];

    public function __construct(
        private readonly IntegrationManager $integrations,
        private readonly ServiceRepository $services,
        private readonly Connection $db,
    ) {
    }

    public function checkOrder(Integration $integration, array $config, User $user, array $options): void
    {
        $domain = mb_strtolower(trim((string) ($options['domain'] ?? '')));
        if ($this->heldByOtherService($domain, 0)) {
            throw new OrderException(sprintf('%s already has e-mail hosting in this panel.', $domain));
        }
    }

    public function provision(Service $service, User $owner): ProvisionResult
    {
        [$integration, $client] = $this->client($service);
        $domain = $this->domain($service);
        if ($this->heldByOtherService($domain, $service->id)) {
            throw new IntegrationException(sprintf('%s is already used by another e-mail hosting service.', $domain));
        }
        $this->services->mergeRemote($service->id, ['domain' => $domain]);

        // 1. Mail domain with the limits of the package.
        $existing = $client->findDomain($domain);
        if ($existing === null) {
            $client->createDomain($domain, $this->marker($service), $this->limits($service->config, $integration));
        } elseif ((string) ($existing['description'] ?? '') !== $this->marker($service)) {
            throw new IntegrationException(sprintf('The domain %s already exists on the mailcow server and does not belong to this service.', $domain));
        } else {
            // Created by an earlier attempt: make sure it matches the package and is active.
            $client->editDomain($domain, $this->domainAttributes($service->config) + ['active' => 1]);
        }
        if ($client->dkim($domain) === null) {
            $client->createDkim($domain);
        }

        // 2. Access data (stored before the remote call, so a retry keeps the password).
        $credentials = $this->services->credentials($service);
        $credentials = [
            'webmail_url' => $this->baseUrl($integration) . '/SOGo/',
            'imap_server' => $this->mailHost($integration) . ' (port 993, SSL/TLS)',
            'pop3_server' => $this->mailHost($integration) . ' (port 995, SSL/TLS)',
            'smtp_server' => $this->mailHost($integration) . ' (port 465 SSL/TLS or 587 STARTTLS)',
        ] + $credentials;

        // 3. Optional domain administrator for the mailcow interface.
        $remote = ['domain' => $domain];
        if ($this->domainAdmins($integration)) {
            $username = $this->adminUsername($service);
            if (($credentials['mailcow_password'] ?? '') === '') {
                $credentials += ['mailcow_url' => $this->baseUrl($integration), 'mailcow_username' => $username, 'mailcow_password' => self::password()];
            }
            $this->services->setCredentials($service->id, $credentials);
            if ($client->domainAdminExists($username)) {
                $client->editDomainAdmin($username, ['active' => 1, 'domains' => [$domain], 'password' => (string) $credentials['mailcow_password']]);
            } else {
                $client->createDomainAdmin($username, (string) $credentials['mailcow_password'], $domain);
            }
            $remote['domain_admin'] = $username;
        } else {
            $this->services->setCredentials($service->id, $credentials);
        }
        $this->services->mergeRemote($service->id, $remote);

        return new ProvisionResult('mailcow:' . $domain, $remote, $credentials);
    }

    public function suspend(Service $service): void
    {
        [, $client] = $this->client($service);
        $domain = $this->ownedDomain($service, $client);
        if ($domain === null) {
            return;
        }
        $client->editDomain($domain, ['active' => 0]);
        if (($admin = $this->remoteAdmin($service)) !== null && $client->domainAdminExists($admin)) {
            $client->editDomainAdmin($admin, ['active' => 0]);
        }
    }

    public function unsuspend(Service $service): void
    {
        [, $client] = $this->client($service);
        $domain = $this->ownedDomain($service, $client) ?? throw new IntegrationException('The mail domain was not found on the mailcow server.');
        $client->editDomain($domain, ['active' => 1]);
        if (($admin = $this->remoteAdmin($service)) !== null && $client->domainAdminExists($admin)) {
            $client->editDomainAdmin($admin, ['active' => 1]);
        }
    }

    public function terminate(Service $service): void
    {
        if (!isset($service->remote['domain'])) {
            return; // never created
        }
        [, $client] = $this->client($service);
        $domain = $this->ownedDomain($service, $client);
        if ($domain !== null) {
            // mailcow deletes only empty domains: mailboxes first (aliases go with the domain).
            $client->deleteMailboxes(array_column($client->mailboxes($domain), 'address'));
            $client->deleteDomain($domain);
            try {
                $client->deleteDkim($domain);
            } catch (IntegrationException) {
                // The key is harmless without the domain; nothing to retry.
            }
        }
        if (($admin = $this->remoteAdmin($service)) !== null && $client->domainAdminExists($admin)) {
            $client->deleteDomainAdmin($admin);
        }
    }

    public function status(Service $service): array
    {
        [$integration, $client] = $this->client($service);
        $domain = $this->ownedDomain($service, $client) ?? throw new IntegrationException('The mail domain was not found on the mailcow server.');
        $info = $client->findDomain($domain) ?? [];
        $mailboxes = $client->mailboxes($domain);
        $aliases = $client->aliases($domain);
        $dkim = $client->dkim($domain);
        $host = $this->mailHost($integration);

        $records = [
            ['type' => 'MX', 'name' => '@', 'prio' => 10, 'value' => $host . '.'],
            ['type' => 'TXT', 'name' => '@', 'prio' => null, 'value' => (string) $integration->config('spf', 'v=spf1 mx a ~all')],
            ['type' => 'TXT', 'name' => '_dmarc', 'prio' => null, 'value' => 'v=DMARC1; p=quarantine; adkim=s; aspf=s'],
            ['type' => 'CNAME', 'name' => 'autodiscover', 'prio' => null, 'value' => $host . '.'],
            ['type' => 'CNAME', 'name' => 'autoconfig', 'prio' => null, 'value' => $host . '.'],
        ];
        if ($dkim !== null) {
            array_splice($records, 2, 0, [['type' => 'TXT', 'name' => $dkim['selector'] . '._domainkey', 'prio' => null, 'value' => $dkim['txt']]]);
        }

        return [
            'state' => (int) ($info['active_int'] ?? $info['active'] ?? 1) === 1 ? 'active' : 'suspended',
            'storage_used' => (int) ($info['quota_used_in_domain'] ?? array_sum(array_column($mailboxes, 'used'))),
            'storage_total' => (int) ($info['max_quota_for_domain'] ?? 0) > 0 ? (int) $info['max_quota_for_domain'] : (int) $service->config('quota_gb', 0) * 1024 ** 3,
            'connection' => [
                'Domain' => $domain,
                'Mailboxes' => sprintf('%d / %d', count($mailboxes), (int) $service->config('mailboxes', 0)),
                'Aliases' => sprintf('%d / %d', count($aliases), (int) $service->config('aliases', 0)),
                'Webmail' => $this->baseUrl($integration) . '/SOGo/',
                'IMAP / SMTP server' => $host,
            ],
            'mail' => [
                'domain' => $domain,
                'mailboxes' => $mailboxes,
                'aliases' => $aliases,
                'mailbox_limit' => (int) $service->config('mailboxes', 0),
                'alias_limit' => (int) $service->config('aliases', 0),
                'host' => $host,
                'dns_records' => $records,
            ],
        ];
    }

    public function actions(Service $service): array
    {
        if (!isset($service->remote['domain']) || $service->status !== Service::STATUS_ACTIVE) {
            return [];
        }
        [, $client] = $this->client($service);
        $domain = $this->domain($service);
        $mailboxes = array_column($client->mailboxes($domain), 'address');
        $aliases = $client->aliases($domain);
        $mailboxOptions = array_combine($mailboxes, $mailboxes);
        $quotaGb = max(1, (int) $service->config('quota_gb', 1));

        $actions = [];
        if ($this->remoteAdmin($service) !== null) {
            $actions['login'] = new ServiceAction('Open mailcow', [], null, ServiceAction::REDIRECT);
        }
        $actions['mailbox_create'] = new ServiceAction('Create mailbox', [
            'local_part' => ['label' => 'Address (part before the @)', 'rules' => self::LOCAL_PART_RULE, 'help' => 'Lowercase letters, digits, dots, dashes and underscores, e.g. info or max.mustermann'],
            'name' => ['label' => 'Display name', 'rules' => 'nullable|string|max:100|regex:/^[^<>]*$/'],
            'quota_gb' => ['label' => 'Storage of the mailbox (GB)', 'rules' => 'required|int|min:1|max:' . $quotaGb, 'default' => (string) min($quotaGb, max(1, intdiv($quotaGb, max(1, (int) $service->config('mailboxes', 1))))), 'help' => 'All mailboxes share the storage of your package.'],
            'password' => ['label' => 'Password', 'rules' => self::PASSWORD_RULE, 'type' => 'password', 'secret' => true, 'help' => 'At least 10 characters.'],
        ]);
        if ($mailboxOptions !== []) {
            $actions['mailbox_password'] = new ServiceAction('Change mailbox password', [
                'mailbox' => ['label' => 'Mailbox', 'rules' => 'required|string|max:255', 'options' => $mailboxOptions],
                'password' => ['label' => 'New password', 'rules' => self::PASSWORD_RULE, 'type' => 'password', 'secret' => true, 'help' => 'At least 10 characters.'],
            ]);
            $actions['mailbox_quota'] = new ServiceAction('Change mailbox storage', [
                'mailbox' => ['label' => 'Mailbox', 'rules' => 'required|string|max:255', 'options' => $mailboxOptions],
                'quota_gb' => ['label' => 'Storage of the mailbox (GB)', 'rules' => 'required|int|min:1|max:' . $quotaGb],
            ]);
        }
        $actions['alias_create'] = new ServiceAction('Create alias / forwarding', [
            'local_part' => ['label' => 'Address (part before the @)', 'rules' => self::LOCAL_PART_RULE],
            'goto' => ['label' => 'Forward to (e-mail addresses, separated by commas)', 'rules' => 'required|string|max:1000'],
        ]);
        if ($aliases !== []) {
            $aliasOptions = [];
            foreach ($aliases as $alias) {
                $aliasOptions[(string) $alias['id']] = $alias['address'] . ' → ' . mb_strimwidth($alias['goto'], 0, 80, '…');
            }
            $actions['alias_delete'] = new ServiceAction('Delete alias / forwarding', [
                'alias' => ['label' => 'Alias', 'rules' => 'required|int|min:1', 'options' => $aliasOptions],
            ], 'Delete this alias? Messages to it are no longer delivered.', ServiceAction::SYNC, true);
        }
        if ($mailboxOptions !== []) {
            $actions['mailbox_delete'] = new ServiceAction('Delete mailbox', [
                'mailbox' => ['label' => 'Mailbox', 'rules' => 'required|string|max:255', 'options' => $mailboxOptions],
            ], 'Delete this mailbox with all its messages? This cannot be undone.', ServiceAction::SYNC, true);
        }

        return $actions;
    }

    public function perform(Service $service, string $action, array $input = []): string
    {
        [$integration, $client] = $this->client($service);
        $domain = $this->ownedDomain($service, $client) ?? throw new IntegrationException('The mail domain was not found on the mailcow server.');

        try {
            switch ($action) {
                case 'login':
                    $admin = $this->remoteAdmin($service) ?? throw new IntegrationException('No mailcow login exists for this service.');

                    return $this->baseUrl($integration) . '/domainadmin/mailbox?sso_token=' . rawurlencode($client->domainAdminLoginToken($admin));
                case 'mailbox_create':
                    $localPart = (string) $input['local_part'];
                    $client->createMailbox($domain, $localPart, trim((string) ($input['name'] ?? '')), (string) $input['password'], (int) $input['quota_gb'] * 1024);

                    return 'The mailbox has been created. Sign in with the full e-mail address and the password.';
                case 'mailbox_password':
                    $client->setMailboxPassword($this->ownMailbox($client, $domain, (string) $input['mailbox']), (string) $input['password']);

                    return 'The password has been changed.';
                case 'mailbox_quota':
                    $client->setMailboxQuota($this->ownMailbox($client, $domain, (string) $input['mailbox']), (int) $input['quota_gb'] * 1024);

                    return 'The storage of the mailbox has been changed.';
                case 'mailbox_delete':
                    $client->deleteMailboxes([$this->ownMailbox($client, $domain, (string) $input['mailbox'])]);

                    return 'The mailbox has been deleted.';
                case 'alias_create':
                    $destinations = $this->destinations((string) $input['goto']);
                    $client->createAlias((string) $input['local_part'] . '@' . $domain, $destinations);

                    return 'The alias has been created.';
                case 'alias_delete':
                    $id = (int) $input['alias'];
                    if (!in_array($id, array_column($client->aliases($domain), 'id'), true)) {
                        throw new ServiceStateException('The alias was not found.');
                    }
                    $client->deleteAlias($id);

                    return 'The alias has been deleted.';
            }
        } catch (IntegrationException $exception) {
            foreach (self::CUSTOMER_ERRORS as $key => $message) {
                if (str_contains($exception->getMessage(), $key)) {
                    throw new ServiceStateException($message);
                }
            }

            throw $exception;
        }

        throw new IntegrationException('Unsupported action.');
    }

    public function prepareReinstall(Service $service, array $input): void
    {
        throw new ServiceStateException('Reinstalling is not available for e-mail hosting.');
    }

    public function packageKeys(Service $service): array
    {
        return ['mailboxes', 'aliases', 'quota_gb'];
    }

    public function packageChangeBlocker(Service $service, array $newConfig): ?string
    {
        return isset($service->remote['domain']) ? null : 'The mail domain has not been created yet.';
    }

    public function changePackage(Service $service, array $newConfig): ?string
    {
        [, $client] = $this->client($service);
        $domain = $this->ownedDomain($service, $client) ?? throw new IntegrationException('The mail domain was not found on the mailcow server.');
        $client->editDomain($domain, $this->domainAttributes($newConfig));

        return null;
    }

    /**
     * Random password with letters, digits and special characters (mailcow
     * password policies can require all of them).
     */
    public static function password(): string
    {
        return ProxmoxProvisioner::generatePassword(18) . '-' . random_int(10, 99) . 'aZ';
    }

    /**
     * @param array<string, mixed> $config
     * @return array{mailboxes: int, aliases: int, quota_mb: int, maxquota_mb: int, defquota_mb: int, rate_limit_hour: int}
     */
    private function limits(array $config, Integration $integration): array
    {
        $attributes = $this->domainAttributes($config);

        return [
            'mailboxes' => $attributes['mailboxes'],
            'aliases' => $attributes['aliases'],
            'quota_mb' => $attributes['quota'],
            'maxquota_mb' => $attributes['maxquota'],
            'defquota_mb' => $attributes['defquota'],
            'rate_limit_hour' => max(0, (int) $integration->config('rate_limit_hour', 500)),
        ];
    }

    /**
     * Domain limits of a package. A single mailbox may use all storage; new
     * mailboxes get an equal share by default.
     *
     * @param array<string, mixed> $config
     * @return array{mailboxes: int, aliases: int, quota: int, maxquota: int, defquota: int}
     */
    private function domainAttributes(array $config): array
    {
        $mailboxes = max(1, (int) ($config['mailboxes'] ?? 1));
        $quotaMb = max(1, (int) ($config['quota_gb'] ?? 1)) * 1024;

        return [
            'mailboxes' => $mailboxes,
            // Note: an edit with 0 keeps mailcow's current alias limit (mailcow ignores 0 there).
            'aliases' => max(0, (int) ($config['aliases'] ?? 0)),
            'quota' => $quotaMb,
            'maxquota' => $quotaMb,
            'defquota' => max(1, min($quotaMb, intdiv($quotaMb, $mailboxes))),
        ];
    }

    /**
     * @return list<string>
     */
    private function destinations(string $input): array
    {
        $destinations = array_values(array_unique(array_filter(array_map(static fn (string $a): string => mb_strtolower(trim($a)), preg_split('/[\s,;]+/', $input) ?: []))));
        if ($destinations === [] || count($destinations) > 20) {
            throw new ServiceStateException('Enter between 1 and 20 destination addresses.');
        }
        foreach ($destinations as $destination) {
            if (filter_var($destination, FILTER_VALIDATE_EMAIL) === false) {
                throw new ServiceStateException('One of the destination addresses is not a valid e-mail address.');
            }
        }

        return $destinations;
    }

    /** A mailbox of this service's domain (never one of another domain). */
    private function ownMailbox(MailcowClient $client, string $domain, string $address): string
    {
        $address = mb_strtolower($address);
        if (!str_ends_with($address, '@' . $domain) || !in_array($address, array_column($client->mailboxes($domain), 'address'), true)) {
            throw new ServiceStateException('The mailbox was not found.');
        }

        return $address;
    }

    /** The service's domain, if it exists on mailcow and carries this service's marker. */
    private function ownedDomain(Service $service, MailcowClient $client): ?string
    {
        $domain = $this->domain($service);
        $existing = $client->findDomain($domain);
        if ($existing === null) {
            return null;
        }
        if ((string) ($existing['description'] ?? '') !== $this->marker($service)) {
            throw new IntegrationException('The mail domain on the mailcow server does not belong to this service; nothing was changed.');
        }

        return $domain;
    }

    private function domain(Service $service): string
    {
        $domain = mb_strtolower((string) ($service->remote['domain'] ?? $service->option('domain', '')));
        if (preg_match(self::DOMAIN, $domain) !== 1) {
            throw new IntegrationException('The service has no valid domain.');
        }

        return $domain;
    }

    private function marker(Service $service): string
    {
        return 'nebrix-service-' . $service->id;
    }

    private function adminUsername(Service $service): string
    {
        return 'nxmail' . $service->id;
    }

    private function remoteAdmin(Service $service): ?string
    {
        $admin = (string) ($service->remote['domain_admin'] ?? '');

        return $admin !== '' ? $admin : null;
    }

    private function heldByOtherService(string $domain, int $exceptServiceId): bool
    {
        return (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM `nx_services` WHERE `category` = 'mail' AND `id` <> ? AND `status` NOT IN ('terminated', 'cancelled', 'failed')
             AND (JSON_UNQUOTE(JSON_EXTRACT(`config`, '$._options.domain')) = ? OR JSON_UNQUOTE(JSON_EXTRACT(`remote`, '$.domain')) = ?)",
            [$exceptServiceId, $domain, $domain],
        ) > 0;
    }

    private function baseUrl(Integration $integration): string
    {
        return rtrim((string) $integration->config('base_url'), '/');
    }

    private function mailHost(Integration $integration): string
    {
        $host = trim((string) $integration->config('mail_host', ''));

        return $host !== '' ? mb_strtolower($host) : (string) parse_url($this->baseUrl($integration), PHP_URL_HOST);
    }

    private function domainAdmins(Integration $integration): bool
    {
        return (bool) $integration->config('domain_admins', true);
    }

    /**
     * @return array{0: Integration, 1: MailcowClient}
     */
    private function client(Service $service): array
    {
        if ($service->integrationId === null) {
            throw new IntegrationException('No mailcow integration is assigned to this service.');
        }
        $integration = $this->integrations->get($service->integrationId);

        return [$integration, $this->integrations->mailcow($integration)];
    }
}
