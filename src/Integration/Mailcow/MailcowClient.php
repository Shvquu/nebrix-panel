<?php

declare(strict_types=1);

namespace Nebrix\Integration\Mailcow;

use Nebrix\Integration\HealthResult;
use Nebrix\Integration\Http\ApiClient;
use Nebrix\Integration\IntegrationException;

/**
 * mailcow: dockerized through its REST API
 * (https://mailcow.docs.apiary.io, data/web/api/openapi.yaml).
 *
 * Authentication: read-write API key in the X-API-Key header (System →
 * Configuration → Access → Edit → API). Write calls answer HTTP 200 for
 * failures too; the result is a list of messages whose "type" is "success",
 * "danger", "warning" or "info" (or one object {type, msg}). Quotas are sent
 * in MiB and returned in bytes.
 */
class MailcowClient
{
    private const DOMAIN = '/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';
    private const LOCAL_PART = '/^[a-z0-9]([a-z0-9._+-]{0,62}[a-z0-9])?$/';
    private const USERNAME = '/^[a-z0-9][a-z0-9._-]{2,63}$/';

    public function __construct(private readonly ApiClient $api)
    {
    }

    public function healthCheck(): HealthResult
    {
        try {
            $version = $this->get('/api/v1/get/status/version', 'status.version');
            $version = is_array($version) ? (string) ($version['version'] ?? 'unknown') : 'unknown';
            // Verifies that the key is accepted for domain data.
            $this->get('/api/v1/get/domain/all', 'domains.list');
        } catch (IntegrationException $exception) {
            return HealthResult::down($exception->getMessage());
        }

        return HealthResult::healthy(sprintf('mailcow %s, API reachable', $version));
    }

    /**
     * @return array<string, mixed>|null null when the domain does not exist
     */
    public function findDomain(string $domain): ?array
    {
        $data = $this->get('/api/v1/get/domain/' . rawurlencode($this->domain($domain)), 'domains.show');

        // Unknown domains answer {} or [].
        return is_array($data) && isset($data['domain_name']) && mb_strtolower((string) $data['domain_name']) === $domain ? $data : null;
    }

    /**
     * @param array{mailboxes: int, aliases: int, quota_mb: int, maxquota_mb: int, defquota_mb: int, rate_limit_hour: int} $limits
     */
    public function createDomain(string $domain, string $description, array $limits): void
    {
        $this->write('/api/v1/add/domain', [
            'domain' => $this->domain($domain),
            'description' => $description,
            'aliases' => $limits['aliases'],
            'mailboxes' => $limits['mailboxes'],
            'quota' => $limits['quota_mb'],
            'maxquota' => $limits['maxquota_mb'],
            'defquota' => $limits['defquota_mb'],
            'active' => 1,
            'gal' => 1,
            'backupmx' => 0,
            'relay_all_recipients' => 0,
            'relay_unknown_only' => 0,
            'rl_value' => $limits['rate_limit_hour'] > 0 ? $limits['rate_limit_hour'] : '',
            'rl_frame' => 'h',
            'dkim_selector' => 'dkim',
            'key_size' => 2048,
            'tags' => ['nebrix'],
            'restart_sogo' => 1,
        ], 'domains.create');
    }

    /**
     * @param array<string, int|string> $attributes
     */
    public function editDomain(string $domain, array $attributes): void
    {
        $this->write('/api/v1/edit/domain', ['items' => [$this->domain($domain)], 'attr' => $attributes], 'domains.edit');
    }

    public function deleteDomain(string $domain): void
    {
        $this->write('/api/v1/delete/domain', [$this->domain($domain)], 'domains.delete');
    }

    /**
     * DKIM key of a domain, null when it has none.
     *
     * @return array{selector: string, txt: string}|null
     */
    public function dkim(string $domain): ?array
    {
        $data = $this->get('/api/v1/get/dkim/' . rawurlencode($this->domain($domain)), 'dkim.show');
        if (!is_array($data) || trim((string) ($data['dkim_txt'] ?? '')) === '') {
            return null;
        }

        return ['selector' => (string) ($data['dkim_selector'] ?? 'dkim'), 'txt' => (string) $data['dkim_txt']];
    }

    public function createDkim(string $domain): void
    {
        $this->write('/api/v1/add/dkim', ['domains' => $this->domain($domain), 'dkim_selector' => 'dkim', 'key_size' => 2048], 'dkim.create');
    }

    public function deleteDkim(string $domain): void
    {
        $this->write('/api/v1/delete/dkim', [$this->domain($domain)], 'dkim.delete');
    }

    /**
     * Mailboxes of exactly this domain (mailcow answers every mailbox the key
     * can see for an unknown domain, so the list is filtered here).
     *
     * @return list<array{address: string, name: string, quota: int, used: int, active: bool, messages: int}>
     */
    public function mailboxes(string $domain): array
    {
        $data = $this->get('/api/v1/get/mailbox/all/' . rawurlencode($this->domain($domain)), 'mailboxes.list');
        $mailboxes = [];
        foreach (is_array($data) ? $data : [] as $row) {
            if (!is_array($row) || mb_strtolower((string) ($row['domain'] ?? '')) !== $domain) {
                continue;
            }
            $mailboxes[] = [
                'address' => mb_strtolower((string) ($row['username'] ?? '')),
                'name' => (string) ($row['name'] ?? ''),
                'quota' => (int) ($row['quota'] ?? 0),
                'used' => (int) ($row['quota_used'] ?? 0),
                'active' => (int) ($row['active_int'] ?? $row['active'] ?? 1) === 1,
                'messages' => (int) ($row['messages'] ?? 0),
            ];
        }
        usort($mailboxes, static fn (array $a, array $b): int => strcmp($a['address'], $b['address']));

        return $mailboxes;
    }

    public function createMailbox(string $domain, string $localPart, string $name, #[\SensitiveParameter] string $password, int $quotaMb): void
    {
        $this->write('/api/v1/add/mailbox', [
            'local_part' => $this->localPart($localPart),
            'domain' => $this->domain($domain),
            'name' => mb_substr($name, 0, 255),
            'password' => $password,
            'password2' => $password,
            'quota' => max(1, $quotaMb),
            'active' => 1,
            'force_pw_update' => 0,
            'tls_enforce_in' => 0,
            'tls_enforce_out' => 0,
        ], 'mailboxes.create');
    }

    public function setMailboxPassword(string $address, #[\SensitiveParameter] string $password): void
    {
        $this->write('/api/v1/edit/mailbox', ['items' => [$this->address($address)], 'attr' => ['password' => $password, 'password2' => $password]], 'mailboxes.password');
    }

    public function setMailboxQuota(string $address, int $quotaMb): void
    {
        $this->write('/api/v1/edit/mailbox', ['items' => [$this->address($address)], 'attr' => ['quota' => max(1, $quotaMb)]], 'mailboxes.quota');
    }

    /**
     * @param list<string> $addresses
     */
    public function deleteMailboxes(array $addresses): void
    {
        if ($addresses !== []) {
            $this->write('/api/v1/delete/mailbox', array_map($this->address(...), $addresses), 'mailboxes.delete');
        }
    }

    /**
     * Aliases of exactly this domain.
     *
     * @return list<array{id: int, address: string, goto: string, active: bool}>
     */
    public function aliases(string $domain): array
    {
        $data = $this->get('/api/v1/get/alias/all/' . rawurlencode($this->domain($domain)), 'aliases.list');
        $aliases = [];
        foreach (is_array($data) ? $data : [] as $row) {
            if (!is_array($row) || mb_strtolower((string) ($row['domain'] ?? '')) !== $domain || isset($row['group_id']) && $row['group_id'] !== null && $row['group_id'] !== '') {
                continue;
            }
            $aliases[] = [
                'id' => (int) ($row['id'] ?? 0),
                'address' => mb_strtolower((string) ($row['address'] ?? '')),
                'goto' => (string) ($row['goto'] ?? ''),
                'active' => (int) ($row['active_int'] ?? $row['active'] ?? 1) === 1,
            ];
        }
        usort($aliases, static fn (array $a, array $b): int => strcmp($a['address'], $b['address']));

        return $aliases;
    }

    /**
     * @param list<string> $destinations
     */
    public function createAlias(string $address, array $destinations): void
    {
        $this->write('/api/v1/add/alias', [
            'address' => $this->address($address),
            'goto' => implode(',', array_map($this->address(...), $destinations)),
            'active' => 1,
            'sogo_visible' => 1,
            'sender_allowed' => 1,
        ], 'aliases.create');
    }

    public function deleteAlias(int $id): void
    {
        $this->write('/api/v1/delete/alias', [$id], 'aliases.delete');
    }

    public function domainAdminExists(string $username): bool
    {
        $data = $this->get('/api/v1/get/domain-admin/' . rawurlencode($this->username($username)), 'domain_admins.show');

        return is_array($data) && mb_strtolower((string) ($data['username'] ?? '')) === $username;
    }

    public function createDomainAdmin(string $username, #[\SensitiveParameter] string $password, string $domain): void
    {
        $this->write('/api/v1/add/domain-admin', [
            'username' => $this->username($username),
            'password' => $password,
            'password2' => $password,
            'domains' => [$this->domain($domain)],
            'active' => 1,
        ], 'domain_admins.create');
    }

    /**
     * @param array<string, int|string|list<string>> $attributes active, password (+ password2 is added)
     */
    public function editDomainAdmin(string $username, array $attributes): void
    {
        if (isset($attributes['password'])) {
            $attributes['password2'] = $attributes['password'];
        }
        $this->write('/api/v1/edit/domain-admin', ['items' => [$this->username($username)], 'attr' => $attributes], 'domain_admins.edit');
    }

    public function deleteDomainAdmin(string $username): void
    {
        $this->write('/api/v1/delete/domain-admin', [$this->username($username)], 'domain_admins.delete');
    }

    /**
     * One-time login token (30 seconds) for /domainadmin/mailbox?sso_token=…
     */
    public function domainAdminLoginToken(string $username): string
    {
        $data = $this->api->request('POST', '/api/v1/add/sso/domain-admin', ['json' => ['username' => $this->username($username)], 'action' => 'domain_admins.sso'])['json'];
        if (is_array($data) && is_string($data['token'] ?? null) && preg_match('/^[A-F0-9-]{20,64}$/i', $data['token']) === 1) {
            return $data['token'];
        }
        $this->assertSuccess($data);

        throw new IntegrationException('mailcow did not return a login token.');
    }

    private function get(string $path, string $action): mixed
    {
        $data = $this->api->request('GET', $path, ['action' => $action])['json'];
        // Errors of read calls: {"type": "error", "msg": "..."}.
        if (is_array($data) && ($data['type'] ?? null) === 'error' && isset($data['msg'])) {
            throw new IntegrationException('mailcow: ' . $this->message($data['msg']));
        }

        return $data;
    }

    /**
     * @param array<int|string, mixed> $payload
     */
    private function write(string $path, array $payload, string $action): void
    {
        $this->assertSuccess($this->api->request('POST', $path, ['json' => $payload, 'action' => $action])['json']);
    }

    private function assertSuccess(mixed $data): void
    {
        if (!is_array($data)) {
            throw new IntegrationException('Unexpected response from mailcow.');
        }
        $messages = array_is_list($data) ? $data : [$data];
        $errors = [];
        foreach ($messages as $message) {
            if (is_array($message) && in_array($message['type'] ?? '', ['danger', 'error'], true)) {
                $errors[] = $this->message($message['msg'] ?? 'unknown error');
            }
        }
        if ($errors !== []) {
            $text = implode('; ', $errors);
            throw new IntegrationException('mailcow: ' . $text, str_contains($text, 'doesnt_exist') || str_contains($text, 'not_found') ? 404 : 400);
        }
    }

    /** "mailbox_quota_exceeded" or ["mailbox_quota_exceeded", 1024] → readable text. */
    private function message(mixed $msg): string
    {
        if (is_array($msg)) {
            $msg = implode(' ', array_map(static fn (mixed $part): string => is_scalar($part) ? (string) $part : '', $msg));
        }

        return mb_substr(trim((string) $msg), 0, 300);
    }

    private function domain(string $domain): string
    {
        if (preg_match(self::DOMAIN, $domain) !== 1) {
            throw new IntegrationException('Invalid domain.');
        }

        return $domain;
    }

    private function localPart(string $localPart): string
    {
        if (preg_match(self::LOCAL_PART, $localPart) !== 1 || str_contains($localPart, '..')) {
            throw new IntegrationException('Invalid mailbox name.');
        }

        return $localPart;
    }

    private function address(string $address): string
    {
        $parts = explode('@', $address);
        if (count($parts) !== 2 || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            throw new IntegrationException('Invalid e-mail address.');
        }

        return $address;
    }

    private function username(string $username): string
    {
        if (preg_match(self::USERNAME, $username) !== 1) {
            throw new IntegrationException('Invalid user name.');
        }

        return $username;
    }
}
