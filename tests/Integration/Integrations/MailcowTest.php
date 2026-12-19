<?php

declare(strict_types=1);

namespace Nebrix\Tests\Integration\Integrations;

use GuzzleHttp\Psr7\Response;
use Nebrix\Database\Connection;
use Nebrix\Integration\HealthResult;
use Nebrix\Integration\IntegrationException;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Provisioning\MailcowProvisioner;
use Nebrix\Provisioning\ServiceActionRunner;
use Nebrix\Provisioning\ServiceStateException;
use Nebrix\Service\Service;
use Nebrix\Tests\Support\FakeHttp;
use Psr\Http\Message\RequestInterface;

final class MailcowTest extends IntegrationTestCase
{
    /** @var array<string, array<string, mixed>> domain => domain row */
    private array $domains = [];

    /** @var array<string, array<string, mixed>> address => mailbox row */
    private array $mailboxes = [];

    /** @var array<int, array<string, mixed>> id => alias row */
    private array $aliases = [];

    /** @var array<string, array<string, mixed>> username => domain admin */
    private array $admins = [];

    /** @var array<string, string> domain => DKIM TXT */
    private array $dkim = [];

    private int $integrationId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->integrationId = $this->createIntegration('mailcow', ['base_url' => 'https://203.0.113.70', 'mail_host' => 'mail.example.net', 'spf' => 'v=spf1 mx a ~all', 'rate_limit_hour' => 300, 'domain_admins' => true, 'verify_tls' => true], ['api_key' => 'ABCDEF-123456-ABCDEF-123456-ABCDEF']);
        $this->fakeMailcow();
    }

    private function fakeMailcow(): void
    {
        $json = static fn (mixed $data): Response => new Response(200, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
        $ok = static fn (string $msg): Response => $json([['type' => 'success', 'log' => [], 'msg' => [$msg]]]);
        $danger = static fn (string $msg): Response => $json([['type' => 'danger', 'log' => [], 'msg' => [$msg]]]);
        $body = static fn (RequestInterface $r): array => FakeHttp::json($r);

        $this->http
            ->on('GET', '/api/v1/get/status/version', ['version' => '2025-09'])
            ->on('GET', '/api/v1/get/domain/all', fn (): Response => $json(array_values($this->domains)))
            ->on('GET', '/api/v1/get/domain/(?<d>[^/]+)', fn ($r, array $m): Response => $json($this->domains[$m['d']] ?? []))
            ->on('POST', '/api/v1/add/domain', function ($r) use ($body, $ok, $danger, $json): Response {
                $d = $body($r);
                if (isset($this->domains[$d['domain']])) {
                    return $danger('domain_exists');
                }
                $this->domains[$d['domain']] = ['domain_name' => $d['domain'], 'description' => $d['description'], 'active' => 1, 'active_int' => 1, 'max_num_mboxes_for_domain' => $d['mailboxes'], 'max_num_aliases_for_domain' => $d['aliases'], 'max_quota_for_domain' => $d['quota'] * 1048576, 'max_quota_for_mbox' => $d['maxquota'] * 1048576, 'def_quota_for_mbox' => $d['defquota'] * 1048576, 'quota_used_in_domain' => '0', 'rl' => ['value' => $d['rl_value'], 'frame' => $d['rl_frame']]];
                $this->dkim[$d['domain']] = 'v=DKIM1;k=rsa;t=s;s=email;p=MIIBIj';

                return $ok('domain_added');
            })
            ->on('POST', '/api/v1/edit/domain', function ($r) use ($body, $ok): Response {
                $d = $body($r);
                foreach ($d['items'] as $domain) {
                    foreach ($d['attr'] as $key => $value) {
                        $this->domains[$domain][$key === 'active' ? 'active_int' : $key] = $value;
                    }
                }

                return $ok('domain_modified');
            })
            ->on('POST', '/api/v1/delete/domain', function ($r) use ($body, $ok, $danger): Response {
                foreach ($body($r) as $domain) {
                    foreach ($this->mailboxes as $m) {
                        if ($m['domain'] === $domain) {
                            return $danger('domain_not_empty');
                        }
                    }
                    unset($this->domains[$domain]);
                    $this->aliases = array_filter($this->aliases, static fn (array $a): bool => $a['domain'] !== $domain);
                }

                return $ok('domain_removed');
            })
            ->on('GET', '/api/v1/get/dkim/(?<d>[^/]+)', fn ($r, array $m): Response => $json(isset($this->dkim[$m['d']]) ? ['dkim_txt' => $this->dkim[$m['d']], 'dkim_selector' => 'dkim', 'length' => '2048', 'pubkey' => 'MIIBIj'] : []))
            ->on('POST', '/api/v1/add/dkim', fn (): Response => $ok('dkim_added'))
            ->on('POST', '/api/v1/delete/dkim', function ($r) use ($body, $ok): Response {
                foreach ($body($r) as $domain) {
                    unset($this->dkim[$domain]);
                }

                return $ok('dkim_removed');
            })
            // Like mailcow: an unknown domain lists every mailbox.
            ->on('GET', '/api/v1/get/mailbox/all/(?<d>[^/]+)', fn ($r, array $m): Response => $json(array_values(isset($this->domains[$m['d']]) ? array_filter($this->mailboxes, static fn (array $x): bool => $x['domain'] === $m['d']) : $this->mailboxes)))
            ->on('POST', '/api/v1/add/mailbox', function ($r) use ($body, $ok, $danger): Response {
                $d = $body($r);
                $address = $d['local_part'] . '@' . $d['domain'];
                if (isset($this->mailboxes[$address])) {
                    return $danger('object_exists');
                }
                $count = count(array_filter($this->mailboxes, static fn (array $x): bool => $x['domain'] === $d['domain']));
                if ($count >= (int) $this->domains[$d['domain']]['max_num_mboxes_for_domain']) {
                    return $danger('max_mailbox_exceeded');
                }
                $this->mailboxes[$address] = ['username' => $address, 'domain' => $d['domain'], 'local_part' => $d['local_part'], 'name' => $d['name'], 'quota' => $d['quota'] * 1048576, 'quota_used' => 2048, 'messages' => 3, 'active' => 1, 'active_int' => 1, 'password' => $d['password']];

                return $ok('mailbox_added');
            })
            ->on('POST', '/api/v1/edit/mailbox', function ($r) use ($body, $ok): Response {
                $d = $body($r);
                foreach ($d['items'] as $address) {
                    if (isset($d['attr']['password'])) {
                        $this->mailboxes[$address]['password'] = $d['attr']['password'];
                    }
                    if (isset($d['attr']['quota'])) {
                        $this->mailboxes[$address]['quota'] = $d['attr']['quota'] * 1048576;
                    }
                }

                return $ok('mailbox_modified');
            })
            ->on('POST', '/api/v1/delete/mailbox', function ($r) use ($body, $ok): Response {
                foreach ($body($r) as $address) {
                    unset($this->mailboxes[$address]);
                }

                return $ok('mailbox_removed');
            })
            ->on('GET', '/api/v1/get/alias/all/(?<d>[^/]+)', fn ($r, array $m): Response => $json(array_values(array_filter($this->aliases, static fn (array $a): bool => $a['domain'] === $m['d']))))
            ->on('POST', '/api/v1/add/alias', function ($r) use ($body, $ok): Response {
                $d = $body($r);
                $id = count($this->aliases) + 100;
                $this->aliases[$id] = ['id' => $id, 'address' => $d['address'], 'goto' => $d['goto'], 'domain' => explode('@', $d['address'])[1], 'active' => 1, 'active_int' => 1, 'group_id' => null];

                return $ok('alias_added');
            })
            ->on('POST', '/api/v1/delete/alias', function ($r) use ($body, $ok): Response {
                foreach ($body($r) as $id) {
                    unset($this->aliases[(int) $id]);
                }

                return $ok('alias_removed');
            })
            ->on('GET', '/api/v1/get/domain-admin/(?<u>[^/]+)', fn ($r, array $m): Response => $json(isset($this->admins[$m['u']]) ? ['username' => $m['u'], 'active' => $this->admins[$m['u']]['active']] : []))
            ->on('POST', '/api/v1/add/domain-admin', function ($r) use ($body, $ok): Response {
                $d = $body($r);
                $this->admins[$d['username']] = ['active' => $d['active'], 'domains' => $d['domains'], 'password' => $d['password']];

                return $ok('domain_admin_added');
            })
            ->on('POST', '/api/v1/edit/domain-admin', function ($r) use ($body, $ok): Response {
                $d = $body($r);
                foreach ($d['items'] as $username) {
                    $this->admins[$username] = $d['attr'] + $this->admins[$username];
                }

                return $ok('domain_admin_modified');
            })
            ->on('POST', '/api/v1/delete/domain-admin', function ($r) use ($body, $ok): Response {
                foreach ($body($r) as $username) {
                    unset($this->admins[$username]);
                }

                return $ok('domain_admin_removed');
            })
            ->on('POST', '/api/v1/add/sso/domain-admin', fn (): Response => $json(['token' => '591F6D-5C3DD2-7455CD-DAF1C1-AA4FCC']));
    }

    private function mailService(string $domain = 'kunde.de', array $config = ['mailboxes' => 2, 'aliases' => 10, 'quota_gb' => 10]): Service
    {
        return $this->createService($this->createUser(), 'mail', $this->integrationId, $config + ['_options' => ['domain' => $domain]]);
    }

    private function provisioner(): MailcowProvisioner
    {
        return $this->app->container()->get(MailcowProvisioner::class);
    }

    private function activate(Service $service): Service
    {
        $this->app->container()->get(Connection::class)->update('nx_services', ['status' => Service::STATUS_ACTIVE], ['id' => $service->id]);

        return $this->reload($service->id);
    }

    public function testLifecycle(): void
    {
        $service = $this->mailService();
        $owner = $this->app->container()->get(\Nebrix\Repository\UserRepository::class)->find($service->userId);
        self::assertNotNull($owner);

        $result = $this->provisioner()->provision($service, $owner);
        self::assertSame('mailcow:kunde.de', $result->externalId);
        $create = FakeHttp::json($this->http->requests('POST', '/api/v1/add/domain')[0]);
        self::assertSame('nebrix-service-' . $service->id, $create['description']);
        self::assertSame(2, $create['mailboxes']);
        self::assertSame(10, $create['aliases']);
        self::assertSame(10240, $create['quota']);
        self::assertSame(10240, $create['maxquota']);
        self::assertSame(5120, $create['defquota']);
        self::assertSame(300, $create['rl_value']);
        self::assertSame('ABCDEF-123456-ABCDEF-123456-ABCDEF', $this->http->last()->getHeaderLine('X-API-Key'));

        // Domain administrator with a stored password.
        $username = 'nxmail' . $service->id;
        self::assertSame(['kunde.de'], $this->admins[$username]['domains']);
        self::assertSame($this->admins[$username]['password'], $result->credentials['mailcow_password']);
        self::assertSame('https://203.0.113.70/SOGo/', $result->credentials['webmail_url']);

        // Idempotent: a retry neither creates the domain again nor fails.
        $this->provisioner()->provision($this->reload($service->id), $owner);
        self::assertCount(1, $this->http->requests('POST', '/api/v1/add/domain'));
        self::assertCount(1, $this->http->requests('POST', '/api/v1/add/domain-admin'));

        $this->provisioner()->suspend($this->reload($service->id));
        self::assertSame(0, $this->domains['kunde.de']['active_int']);
        self::assertSame(0, $this->admins[$username]['active']);
        $this->provisioner()->unsuspend($this->reload($service->id));
        self::assertSame(1, $this->domains['kunde.de']['active_int']);

        $status = $this->provisioner()->status($this->reload($service->id));
        self::assertSame('active', $status['state']);
        self::assertSame(10 * 1024 ** 3, $status['storage_total']);
        $types = array_map(static fn (array $r): string => $r['type'] . ' ' . $r['name'], $status['mail']['dns_records']);
        self::assertContains('MX @', $types);
        self::assertContains('TXT dkim._domainkey', $types);
        self::assertContains('TXT _dmarc', $types);
        self::assertSame('mail.example.net.', $status['mail']['dns_records'][0]['value']);

        // Package change: new limits on the domain.
        $this->provisioner()->changePackage($this->reload($service->id), ['mailboxes' => 10, 'aliases' => 50, 'quota_gb' => 50]);
        self::assertSame(10, $this->domains['kunde.de']['mailboxes']);
        self::assertSame(51200, $this->domains['kunde.de']['quota']);

        // Terminate: mailboxes, domain, DKIM key and domain admin are gone; a second run is a no-op.
        $this->mailboxes['info@kunde.de'] = ['username' => 'info@kunde.de', 'domain' => 'kunde.de', 'quota' => 1, 'quota_used' => 0, 'active' => 1];
        $this->provisioner()->terminate($this->reload($service->id));
        self::assertArrayNotHasKey('kunde.de', $this->domains);
        self::assertSame([], $this->mailboxes);
        self::assertArrayNotHasKey($username, $this->admins);
        self::assertArrayNotHasKey('kunde.de', $this->dkim);
        $this->provisioner()->terminate($this->reload($service->id));
    }

    public function testForeignDomainIsNeitherAdoptedNorDeleted(): void
    {
        $this->domains['fremd.de'] = ['domain_name' => 'fremd.de', 'description' => 'created by hand', 'active_int' => 1];
        $service = $this->mailService('fremd.de');
        $owner = $this->app->container()->get(\Nebrix\Repository\UserRepository::class)->find($service->userId);
        self::assertNotNull($owner);

        try {
            $this->provisioner()->provision($service, $owner);
            self::fail('A foreign domain must not be adopted.');
        } catch (IntegrationException $exception) {
            self::assertStringContainsString('does not belong to this service', $exception->getMessage());
        }

        $this->expectException(IntegrationException::class);
        $this->provisioner()->terminate($this->reload($service->id));
    }

    public function testMailboxAndAliasActions(): void
    {
        $service = $this->mailService();
        $owner = $this->app->container()->get(\Nebrix\Repository\UserRepository::class)->find($service->userId);
        self::assertNotNull($owner);
        $this->provisioner()->provision($service, $owner);
        // A mailbox of another domain must never be offered or changed.
        $this->domains['andere.de'] = ['domain_name' => 'andere.de', 'description' => 'nebrix-service-999', 'active_int' => 1];
        $this->mailboxes['chef@andere.de'] = ['username' => 'chef@andere.de', 'domain' => 'andere.de', 'quota' => 1, 'quota_used' => 0, 'active' => 1, 'password' => 'old'];
        $service = $this->activate($service);
        $runner = $this->app->container()->get(ServiceActionRunner::class);

        $runner->run($service, 'mailbox_create', ['local_part' => 'info', 'name' => 'Info', 'quota_gb' => '5', 'password' => 'Very-Secret-123'], $owner->id, '198.51.100.1');
        self::assertSame('Very-Secret-123', $this->mailboxes['info@kunde.de']['password']);
        self::assertSame(5 * 1024 ** 3, $this->mailboxes['info@kunde.de']['quota']);

        // The password is not written to the audit log.
        $audit = (string) $this->app->container()->get(Connection::class)->fetchValue("SELECT `details` FROM `nx_audit_log` WHERE `action` = 'service.action' ORDER BY `id` DESC LIMIT 1");
        self::assertStringContainsString('mailbox_create', $audit);
        self::assertStringNotContainsString('Very-Secret-123', $audit);

        $actions = $runner->available($service);
        self::assertSame(['info@kunde.de' => 'info@kunde.de'], $actions['mailbox_password']->fields['mailbox']['options']);
        self::assertArrayHasKey('login', $actions);

        $runner->run($service, 'mailbox_password', ['mailbox' => 'info@kunde.de', 'password' => 'Another-Secret-456'], $owner->id, null);
        self::assertSame('Another-Secret-456', $this->mailboxes['info@kunde.de']['password']);
        self::assertSame('old', $this->mailboxes['chef@andere.de']['password']);

        $runner->run($service, 'alias_create', ['local_part' => 'kontakt', 'goto' => 'info@kunde.de, extern@example.org'], $owner->id, null);
        $alias = array_values($this->aliases)[0];
        self::assertSame('kontakt@kunde.de', $alias['address']);
        self::assertSame('info@kunde.de,extern@example.org', $alias['goto']);

        // mailcow limit errors reach the customer as readable messages.
        $runner->run($service, 'mailbox_create', ['local_part' => 'max', 'quota_gb' => '1', 'password' => 'Very-Secret-123'], $owner->id, null);
        try {
            $runner->run($service, 'mailbox_create', ['local_part' => 'third', 'quota_gb' => '1', 'password' => 'Very-Secret-123'], $owner->id, null);
            self::fail('The mailbox limit must be enforced.');
        } catch (ServiceStateException $exception) {
            self::assertStringContainsString('All mailboxes of your package are in use', $exception->getMessage());
        }

        $login = $runner->run($service, 'login', [], $owner->id, null);
        self::assertSame('https://203.0.113.70/domainadmin/mailbox?sso_token=591F6D-5C3DD2-7455CD-DAF1C1-AA4FCC', $login['redirect']);

        $runner->run($service, 'alias_delete', ['alias' => (string) $alias['id']], $owner->id, null);
        self::assertSame([], $this->aliases);
        $runner->run($service, 'mailbox_delete', ['mailbox' => 'info@kunde.de'], $owner->id, null);
        self::assertArrayNotHasKey('info@kunde.de', $this->mailboxes);
        self::assertArrayHasKey('chef@andere.de', $this->mailboxes);
    }

    public function testHealthCheck(): void
    {
        $manager = $this->app->container()->get(IntegrationManager::class);
        $result = $manager->testConnection($manager->get($this->integrationId));

        self::assertSame(HealthResult::HEALTHY, $result->status);
        self::assertStringContainsString('mailcow 2025-09', $result->message);
    }

    public function testPackagesAreSeeded(): void
    {
        // The schema setup removes seeded packages; run the migration again (twice: it must not duplicate them).
        $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_12_19_000230_create_mail_hosting_packages.php';
        $migration->up($this->app->container()->get(Connection::class));
        $migration->up($this->app->container()->get(Connection::class));
        $rows = $this->app->container()->get(Connection::class)->fetchAll("SELECT `slug`, `is_visible`, `upgrade_group`, `provisioning_config` FROM `nx_products` WHERE `category` = 'mail' ORDER BY `sort_order`");

        self::assertSame(['mail-s', 'mail-m', 'mail-l', 'mail-xl'], array_column($rows, 'slug'));
        self::assertSame(['mail'], array_values(array_unique(array_column($rows, 'upgrade_group'))));
        self::assertSame(['mailboxes' => 2, 'aliases' => 10, 'quota_gb' => 10], json_decode((string) $rows[0]['provisioning_config'], true));
        self::assertSame(['0'], array_values(array_unique(array_map('strval', array_column($rows, 'is_visible')))));
    }
}
