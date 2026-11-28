<?php

declare(strict_types=1);

namespace Nebrix\Marketing;

use Nebrix\Audit\AuditLogger;
use Nebrix\Auth\User;
use Nebrix\Core\Clock;
use Nebrix\Core\Config;
use Nebrix\Database\Connection;
use Nebrix\Mail\Mailer;
use Nebrix\Security\RateLimiter;
use Nebrix\Settings\SettingsRepository;
use Psr\Log\LoggerInterface;

/**
 * Newsletter subscriptions with double opt-in.
 *
 * - A sign-up stores the address as "pending" and sends a confirmation
 *   link with a 256-bit random token (stored as SHA-256, expires after the
 *   configured hours). Only the confirmation makes the address
 *   "confirmed"; campaigns are sent to confirmed addresses only.
 * - Proof of consent: time, truncated IP address and source of the request
 *   and of the confirmation, and the text the subscriber agreed to.
 * - A sign-up request is kept apart from that proof (pending_* columns next
 *   to the token) and only replaces it on confirmation: a request for an
 *   address that is waiting or has unsubscribed changes nothing of the
 *   existing record. A confirmation link stays valid until it expires;
 *   further requests in the meantime neither replace it nor send e-mails.
 * - The website form answers the same for every address (no enumeration).
 *   Confirmation e-mails are limited per address (sub-addresses such as
 *   name+tag@ and Gmail dot variants count as one address), per recipient
 *   domain and in total per hour; sign-ups per network (controller).
 * - Customers with a verified account e-mail address subscribe in their
 *   account; the signed-in, verified account is the confirmation.
 */
class Newsletter
{
    public const PENDING = 'pending';
    public const CONFIRMED = 'confirmed';
    public const UNSUBSCRIBED = 'unsubscribed';

    /** Confirmation e-mails per address and day (sign-up form). */
    private const MAILS_PER_ADDRESS = 3;

    /** Columns of a sign-up request; their pending_* copies become the proof of consent on confirmation. */
    private const REQUEST_COLUMNS = ['locale', 'source', 'consent_text', 'requested_at', 'requested_ip'];

    /** Mail domains that ignore dots in the local part. */
    private const DOTLESS_DOMAINS = ['gmail.com'];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly SettingsRepository $settings,
        private readonly Mailer $mailer,
        private readonly Config $config,
        private readonly RateLimiter $limiter,
        private readonly AuditLogger $audit,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function enabled(): bool
    {
        return $this->settings->bool('newsletter.enabled');
    }

    /**
     * Sign-up from the website. Never reveals whether the address is
     * already known: confirmed addresses get no e-mail, addresses with a
     * confirmation link that is still valid get no further one (that link
     * keeps working), every other address a new link – within the limits
     * of mayQueueConfirmation().
     *
     * The request is stored in the pending_* columns. The record of an
     * address that is waiting or has unsubscribed (status, language,
     * source, consent text, time and IP address of the earlier sign-up and
     * of the withdrawal) only changes when the new link is confirmed.
     */
    public function subscribe(string $email, string $locale, string $ip, string $consentText): void
    {
        $email = mb_strtolower(trim($email));
        $now = $this->clock->nowString();
        $this->db->transaction(function () use ($email, $locale, $ip, $consentText, $now): void {
            $existing = $this->db->fetchOne('SELECT * FROM `nx_newsletter_subscribers` WHERE `email` = ? FOR UPDATE', [$email]);
            if ($existing !== null && $existing['status'] === self::CONFIRMED) {
                return;
            }
            // A pending confirmation stays valid: a new request must neither invalidate the link the
            // owner of the address already received nor send another e-mail.
            if ($existing !== null && $existing['confirm_token_hash'] !== null && (string) $existing['confirm_expires_at'] > $now) {
                return;
            }
            if (!$this->mayQueueConfirmation($email)) {
                return;
            }
            $token = bin2hex(random_bytes(32));
            $request = [
                'locale' => $locale,
                'source' => 'website',
                'consent_text' => mb_substr($consentText, 0, 500),
                'requested_at' => $now,
                'requested_ip' => IpAddress::truncate($ip),
            ];
            $pending = [
                'confirm_token_hash' => hash('sha256', $token),
                'confirm_expires_at' => $this->clock->now()->modify(sprintf('+%d hours', $this->confirmHours()))->format('Y-m-d H:i:s'),
                'updated_at' => $now,
            ];
            foreach ($request as $column => $value) {
                $pending['pending_' . $column] = $value;
            }
            if ($existing === null) {
                // A new address has no earlier record to protect; the row is deleted again if nobody confirms.
                $this->db->insert('nx_newsletter_subscribers', $pending + $request + ['email' => $email, 'status' => self::PENDING, 'created_at' => $now]);
            } else {
                $this->db->update('nx_newsletter_subscribers', $pending, ['id' => (int) $existing['id']]);
            }
            $this->mailer->queue($email, null, 'newsletter_confirm', [
                'confirm_url' => $this->url('/newsletter/confirm/' . $token),
                'expires_hours' => $this->confirmHours(),
            ], $locale);
        });
    }

    /**
     * The address as the rate limits see it: lowercase, without a
     * sub-address ("name+tag@") and, for Gmail, without dots in the local
     * part – variants that reach the same mailbox count as one address.
     */
    public static function rateLimitAddress(string $email): string
    {
        $email = mb_strtolower(trim($email));
        $at = strrpos($email, '@');
        if ($at === false) {
            return $email;
        }
        $local = substr($email, 0, $at);
        $domain = rtrim(substr($email, $at + 1), '.');
        if ($domain === 'googlemail.com') {
            $domain = 'gmail.com';
        }
        $plus = strpos($local, '+');
        if ($plus !== false && $plus > 0) {
            $local = substr($local, 0, $plus);
        }
        if (in_array($domain, self::DOTLESS_DOMAINS, true)) {
            $local = str_replace('.', '', $local);
        }

        return $local . '@' . $domain;
    }

    /**
     * Counts a confirmation e-mail against the limits and reports whether it
     * may be sent: MAILS_PER_ADDRESS per (normalised) address and day, the
     * configured number per recipient domain and hour and in total per
     * hour. A limit that stops the e-mail takes back the hits the earlier
     * limits counted for it; reaching a limit is logged once per window.
     */
    private function mayQueueConfirmation(string $email): bool
    {
        $address = self::rateLimitAddress($email);
        $domain = substr($address, (int) strrpos($address, '@') + 1);
        $addressKey = 'newsletter-confirm:' . hash('sha256', $address);
        if (!$this->limiter->attempt($addressKey, self::MAILS_PER_ADDRESS, 86400)) {
            return false;
        }

        $domainKey = 'newsletter-confirm-domain:' . $domain;
        $domainLimit = $this->limit('newsletter.confirm_mails_per_domain', 20);
        $domainHits = $this->limiter->hit($domainKey, 3600);
        if ($domainHits > $domainLimit) {
            $this->limiter->release($addressKey);
            if ($domainHits === $domainLimit + 1) {
                $this->logger->warning('Hourly limit of newsletter confirmation e-mails to one domain reached – possible abuse of the sign-up form', ['domain' => $domain, 'limit' => $domainLimit]);
            }

            return false;
        }

        $totalLimit = $this->limit('newsletter.confirm_mails_per_hour', 100);
        $totalHits = $this->limiter->hit('newsletter-confirm:all', 3600);
        if ($totalHits > $totalLimit) {
            $this->limiter->release($addressKey);
            $this->limiter->release($domainKey);
            if ($totalHits === $totalLimit + 1) {
                $this->logger->warning('Hourly limit of newsletter confirmation e-mails reached – possible abuse of the sign-up form', ['limit' => $totalLimit]);
            }

            return false;
        }

        return true;
    }

    /**
     * @return array<string, mixed>|null the pending subscription of a valid, unexpired token
     */
    public function findPending(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }

        // Pending sign-ups and new sign-ups of addresses that unsubscribed (confirmed addresses have no token).
        return $this->db->fetchOne(
            'SELECT * FROM `nx_newsletter_subscribers` WHERE `confirm_token_hash` = ? AND `status` <> ? AND `confirm_expires_at` > ?',
            [hash('sha256', $token), self::CONFIRMED, $this->clock->nowString()],
        );
    }

    /**
     * Confirms a subscription (double opt-in); the token can be used once.
     * The confirmed request becomes the proof of consent.
     */
    public function confirm(string $token, string $ip): bool
    {
        $subscriber = $this->findPending($token);
        if ($subscriber === null) {
            return false;
        }
        $now = $this->clock->nowString();
        // The request is copied before it is cleared (the assignments run from left to right; rows of an
        // earlier version keep their request in the main columns, hence COALESCE).
        $copy = implode(', ', array_map(static fn (string $column): string => sprintf('`%1$s` = COALESCE(`pending_%1$s`, `%1$s`)', $column), self::REQUEST_COLUMNS));
        $confirmed = $this->db->run(
            'UPDATE `nx_newsletter_subscribers` SET ' . $copy . ', `status` = ?, `confirmed_at` = ?, `confirmed_ip` = ?, `unsubscribed_at` = NULL, ' . self::clearRequestSql() . ', `updated_at` = ?
              WHERE `id` = ? AND `status` <> ? AND `confirm_token_hash` = ? AND `confirm_expires_at` > ?',
            [self::CONFIRMED, $now, IpAddress::truncate($ip), $now, (int) $subscriber['id'], self::CONFIRMED, hash('sha256', $token), $now],
        )->rowCount() === 1;
        if ($confirmed) {
            $details = ['source' => $subscriber['pending_source'] ?? $subscriber['source']];
            if ($subscriber['confirmed_at'] !== null) {
                // A new subscription after a withdrawal: the earlier consent and withdrawal stay traceable.
                $details += ['previous_confirmed_at' => $subscriber['confirmed_at'], 'previous_unsubscribed_at' => $subscriber['unsubscribed_at']];
            }
            $this->audit->log($subscriber['user_id'] !== null ? (int) $subscriber['user_id'] : null, 'newsletter.confirmed', 'newsletter_subscriber', (int) $subscriber['id'], $details, IpAddress::truncate($ip));
        }

        return $confirmed;
    }

    /**
     * The subscriber of an unsubscribe link (token of a delivered newsletter), or null.
     *
     * @return array<string, mixed>|null
     */
    public function findByUnsubscribeToken(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return null;
        }

        return $this->db->fetchOne(
            'SELECT s.* FROM `nx_newsletter_deliveries` d JOIN `nx_newsletter_subscribers` s ON s.`id` = d.`subscriber_id` WHERE d.`unsubscribe_token_hash` = ?',
            [hash('sha256', $token)],
        );
    }

    /** Unsubscribes the recipient of a newsletter link; false for unknown tokens. */
    public function unsubscribeByToken(string $token, ?string $ip): bool
    {
        $subscriber = $this->findByUnsubscribeToken($token);
        if ($subscriber === null) {
            return false;
        }
        $this->markUnsubscribed((int) $subscriber['id'], 'link', $ip);

        return true;
    }

    /**
     * The subscription of a customer account (by account or e-mail address).
     *
     * @return array<string, mixed>|null
     */
    public function forUser(User $user): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `nx_newsletter_subscribers` WHERE `user_id` = ? OR `email` = ? ORDER BY (`user_id` = ?) DESC LIMIT 1', [$user->id, mb_strtolower($user->email), $user->id]);
    }

    public function isSubscribed(User $user): bool
    {
        return ($this->forUser($user)['status'] ?? null) === self::CONFIRMED;
    }

    /**
     * Subscription in the customer account. The account's e-mail address
     * is verified and the customer is signed in, so the subscription is
     * confirmed at once (no further e-mail); without a verified address a
     * confirmation link is sent instead.
     */
    public function subscribeAccount(User $user, string $ip, string $consentText): bool
    {
        if ($user->emailVerifiedAt === null) {
            $this->subscribe($user->email, (string) ($user->attributes['language'] ?? 'en'), $ip, $consentText);

            return false;
        }
        $now = $this->clock->nowString();
        $email = mb_strtolower($user->email);
        $this->db->transaction(function () use ($user, $email, $ip, $consentText, $now): void {
            $existing = $this->db->fetchOne('SELECT * FROM `nx_newsletter_subscribers` WHERE `email` = ? FOR UPDATE', [$email]);
            $row = [
                'user_id' => $user->id,
                'locale' => (string) ($user->attributes['language'] ?? 'en') ?: 'en',
                'status' => self::CONFIRMED,
                'source' => 'account',
                'consent_text' => mb_substr($consentText, 0, 500),
                'confirm_token_hash' => null,
                'confirm_expires_at' => null,
                'requested_at' => $now,
                'requested_ip' => IpAddress::truncate($ip),
                'confirmed_at' => $now,
                'confirmed_ip' => IpAddress::truncate($ip),
                'unsubscribed_at' => null,
                'updated_at' => $now,
            ] + self::clearedRequest();
            if ($existing === null) {
                $id = $this->db->insert('nx_newsletter_subscribers', $row + ['email' => $email, 'created_at' => $now]);
            } elseif ($existing['status'] !== self::CONFIRMED) {
                $id = (int) $existing['id'];
                $this->db->update('nx_newsletter_subscribers', $row, ['id' => $id]);
            } else {
                $this->db->update('nx_newsletter_subscribers', ['user_id' => $user->id, 'updated_at' => $now], ['id' => (int) $existing['id']]);

                return;
            }
            $this->audit->log($user->id, 'newsletter.confirmed', 'newsletter_subscriber', $id, ['source' => 'account'], IpAddress::truncate($ip));
        });

        return true;
    }

    public function unsubscribeAccount(User $user, string $ip): void
    {
        $subscriber = $this->forUser($user);
        if ($subscriber !== null && $subscriber['status'] !== self::UNSUBSCRIBED) {
            $this->markUnsubscribed((int) $subscriber['id'], 'account', $ip, $user->id);
        }
    }

    /**
     * Subscribers for the administration.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function search(string $search, string $status, int $page, int $perPage = 50): array
    {
        [$where, $params] = $this->filter($search, $status);

        return [
            'rows' => $this->db->fetchAll('SELECT * FROM `nx_newsletter_subscribers` WHERE ' . $where . ' ORDER BY `id` DESC LIMIT ' . $perPage . ' OFFSET ' . (max(1, $page) - 1) * $perPage, $params),
            'total' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_newsletter_subscribers` WHERE ' . $where, $params),
        ];
    }

    /**
     * @return \Generator<int, array<string, mixed>>
     */
    public function export(string $search, string $status): \Generator
    {
        [$where, $params] = $this->filter($search, $status);
        $lastId = 0;
        do {
            $rows = $this->db->fetchAll('SELECT * FROM `nx_newsletter_subscribers` WHERE ' . $where . ' AND `id` > ? ORDER BY `id` LIMIT 1000', [...$params, $lastId]);
            foreach ($rows as $row) {
                $lastId = (int) $row['id'];
                yield $row;
            }
        } while (count($rows) === 1000);
    }

    /**
     * @return array<string, int> status => count
     */
    public function counts(): array
    {
        $counts = [self::PENDING => 0, self::CONFIRMED => 0, self::UNSUBSCRIBED => 0];
        foreach ($this->db->fetchAll('SELECT `status`, COUNT(*) AS `n` FROM `nx_newsletter_subscribers` GROUP BY `status`') as $row) {
            $counts[(string) $row['status']] = (int) $row['n'];
        }

        return $counts;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `nx_newsletter_subscribers` WHERE `id` = ?', [$id]);
    }

    /** Deletes a subscriber with their deliveries (erasure request). */
    public function delete(int $id): void
    {
        $this->db->transaction(function () use ($id): void {
            $this->db->run('DELETE FROM `nx_newsletter_deliveries` WHERE `subscriber_id` = ?', [$id]);
            $this->db->run('DELETE FROM `nx_newsletter_subscribers` WHERE `id` = ?', [$id]);
        });
    }

    /**
     * Scheduler: removes sign-up requests whose link expired more than 7
     * days ago. Addresses that were never confirmed are deleted (no
     * consent, no reason to keep them). Of addresses with an earlier
     * subscription only the request is removed – the record of the earlier
     * consent and its withdrawal is kept as proof; rows that an earlier
     * version set back to "pending" on a new request return to
     * "unsubscribed".
     *
     * @return int removed sign-ups and requests
     */
    public function pruneUnconfirmed(): int
    {
        $cutoff = $this->clock->now()->modify('-7 days')->format('Y-m-d H:i:s');

        return (int) $this->db->transaction(function () use ($cutoff): int {
            $deleted = $this->db->run(
                'DELETE FROM `nx_newsletter_subscribers` WHERE `status` = ? AND `confirm_expires_at` < ? AND `confirmed_at` IS NULL',
                [self::PENDING, $cutoff],
            )->rowCount();
            $cleared = $this->db->run(
                'UPDATE `nx_newsletter_subscribers` SET `status` = IF(`status` = ?, ?, `status`), ' . self::clearRequestSql() . ', `updated_at` = ?
                  WHERE `confirm_expires_at` < ? AND `status` <> ?',
                [self::PENDING, self::UNSUBSCRIBED, $this->clock->nowString(), $cutoff, self::CONFIRMED],
            )->rowCount();

            return $deleted + $cleared;
        });
    }

    private function markUnsubscribed(int $id, string $via, ?string $ip, ?int $actorId = null): void
    {
        $now = $this->clock->nowString();
        $changed = $this->db->run(
            'UPDATE `nx_newsletter_subscribers` SET `status` = ?, `unsubscribed_at` = ?, ' . self::clearRequestSql() . ', `updated_at` = ? WHERE `id` = ? AND `status` <> ?',
            [self::UNSUBSCRIBED, $now, $now, $id, self::UNSUBSCRIBED],
        )->rowCount() === 1;
        if ($changed) {
            $this->audit->log($actorId, 'newsletter.unsubscribed', 'newsletter_subscriber', $id, ['via' => $via], $ip !== null ? IpAddress::truncate($ip) : null);
        } else {
            // Already unsubscribed: an open new sign-up request ends as well (the withdrawal keeps its time).
            $this->db->run('UPDATE `nx_newsletter_subscribers` SET ' . self::clearRequestSql() . ', `updated_at` = ? WHERE `id` = ? AND `confirm_token_hash` IS NOT NULL', [$now, $id]);
        }
    }

    /**
     * Column values that end an open sign-up request.
     *
     * @return array<string, null>
     */
    private static function clearedRequest(): array
    {
        $columns = ['confirm_token_hash' => null, 'confirm_expires_at' => null];
        foreach (self::REQUEST_COLUMNS as $column) {
            $columns['pending_' . $column] = null;
        }

        return $columns;
    }

    /** SQL assignments that end an open sign-up request. */
    private static function clearRequestSql(): string
    {
        return implode(', ', array_map(static fn (string $column): string => '`' . $column . '` = NULL', array_keys(self::clearedRequest())));
    }

    private function limit(string $key, int $default): int
    {
        $value = $this->settings->int($key);

        return $value > 0 ? $value : $default;
    }

    /**
     * @return array{0: string, 1: list<string>}
     */
    private function filter(string $search, string $status): array
    {
        $where = '1 = 1';
        $params = [];
        if (in_array($status, [self::PENDING, self::CONFIRMED, self::UNSUBSCRIBED], true)) {
            $where .= ' AND `status` = ?';
            $params[] = $status;
        }
        $search = mb_substr(trim($search), 0, 100);
        if ($search !== '') {
            $where .= ' AND `email` LIKE ?';
            $params[] = '%' . addcslashes(mb_strtolower($search), '%_\\') . '%';
        }

        return [$where, $params];
    }

    private function confirmHours(): int
    {
        return max(1, min(168, $this->settings->int('newsletter.confirm_hours') ?: 48));
    }

    private function url(string $path): string
    {
        return rtrim($this->config->string('app.url'), '/') . $path;
    }
}
