<?php

declare(strict_types=1);

namespace Nebrix\Shell;

use DateTimeImmutable;
use DateTimeZone;
use Nebrix\Core\Clock;
use Nebrix\Core\Config;
use Nebrix\Database\Connection;
use Nebrix\Settings\SettingsRepository;
use Nebrix\View\Translator;
use PDOException;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * In-app notifications (bell in the customer and admin top bars).
 *
 * Rows store the type, the English source text and its placeholders, so
 * the text is translated when it is shown – in the reader's language. Links
 * are same-origin paths only. Every lookup is scoped to the user and the
 * audience (customer area or administration).
 *
 * Customer events come from the e-mails the application already sends
 * (NotificationRouter calls fromMail() for every queued e-mail); an in-app
 * entry is created even when the customer switched the e-mail off. Events
 * without an e-mail are collected by InAppCollector (scheduler).
 */
class InAppNotifications
{
    public const CUSTOMER = 'customer';
    public const STAFF = 'staff';
    public const DEFAULT_DAYS = 90;

    /**
     * type => English text with placeholders, icon
     *
     * @var array<string, array{title: string, icon: string}>
     */
    public const TYPES = [
        'invoice_created' => ['title' => 'New invoice :number', 'icon' => 'invoice'],
        'payment_received' => ['title' => 'Payment received for invoice :number', 'icon' => 'wallet'],
        'service_ready' => ['title' => 'Your service “:service” is ready', 'icon' => 'services'],
        'service_suspended' => ['title' => 'Your service “:service” has been suspended', 'icon' => 'alert'],
        'ticket_reply' => ['title' => 'New reply to your ticket “:subject”', 'icon' => 'support'],
        'ticket_closed' => ['title' => 'Your ticket “:subject” has been closed', 'icon' => 'support'],
        'maintenance' => ['title' => 'Maintenance announced: :title', 'icon' => 'clock'],
        'incident' => ['title' => 'Incident: :title', 'icon' => 'pulse'],
        'order_review' => ['title' => 'Your order :number is being reviewed', 'icon' => 'cart'],
        'team_joined' => ['title' => ':name accepted your team invitation', 'icon' => 'users'],
        'staff_ticket' => ['title' => 'New ticket #:id: :subject', 'icon' => 'support'],
        'staff_ticket_assigned' => ['title' => 'Ticket #:id has been assigned to you', 'icon' => 'support'],
        'staff_fraud_review' => ['title' => 'Order :number is held for fraud review', 'icon' => 'shield'],
        'staff_addon_setup' => ['title' => 'Add-on “:addon” is waiting for manual setup', 'icon' => 'plug'],
        'staff_whatsapp_post' => ['title' => 'Ready to post in WhatsApp: :title', 'icon' => 'bell'],
        'staff_monitor_down' => ['title' => 'Monitor “:name” is down', 'icon' => 'alert'],
        'staff_monitor_up' => ['title' => 'Monitor “:name” is reachable again', 'icon' => 'pulse'],
    ];

    /**
     * Mail template => [type, audience, placeholders (param => mail variable), natural event key variables]
     *
     * @var array<string, array{0: string, 1: string, 2: array<string, string>, 3: list<string>}>
     */
    private const MAIL = [
        'invoice_created' => ['invoice_created', self::CUSTOMER, ['number' => 'invoice_number'], ['invoice_number']],
        'payment_confirmation' => ['payment_received', self::CUSTOMER, ['number' => 'invoice_number'], ['invoice_number', 'amount']],
        'service_provisioned' => ['service_ready', self::CUSTOMER, ['service' => 'service_name'], ['service_url']],
        'service_suspended' => ['service_suspended', self::CUSTOMER, ['service' => 'service_name'], []],
        'ticket_reply' => ['ticket_reply', self::CUSTOMER, ['subject' => 'ticket_subject'], []],
        'ticket_closed' => ['ticket_closed', self::CUSTOMER, ['subject' => 'ticket_subject'], []],
        'status_maintenance' => ['maintenance', self::CUSTOMER, ['title' => 'title'], []],
        'status_incident' => ['incident', self::CUSTOMER, ['title' => 'title'], []],
        'order_review' => ['order_review', self::CUSTOMER, ['number' => 'order_number'], ['order_number']],
        'ticket_assigned' => ['staff_ticket_assigned', self::STAFF, ['id' => 'ticket_id', 'subject' => 'ticket_subject'], []],
    ];

    /** Links of the e-mails, in order of preference. */
    private const LINK_VARIABLES = ['invoice_url', 'service_url', 'ticket_url', 'status_url'];

    /**
     * Staff entries stay visible only while the reader holds the permission the
     * entry was created for (a removed permission hides older entries too).
     */
    public const STAFF_TYPE_PERMISSIONS = [
        'staff_ticket' => \Nebrix\Authorization\Permission::TICKETS_VIEW,
        'staff_ticket_assigned' => \Nebrix\Authorization\Permission::TICKETS_VIEW,
        'staff_fraud_review' => \Nebrix\Authorization\Permission::ORDERS_VIEW,
        'staff_addon_setup' => \Nebrix\Authorization\Permission::SERVICES_VIEW,
        'staff_whatsapp_post' => \Nebrix\Authorization\Permission::WHATSAPP_POST,
        'staff_monitor_down' => \Nebrix\Authorization\Permission::STATUS_MANAGE,
        'staff_monitor_up' => \Nebrix\Authorization\Permission::STATUS_MANAGE,
    ];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly Config $config,
        private readonly SettingsRepository $settings,
        private readonly Translator $translator,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Creates a notification. Never throws: a failure is logged and must not
     * break the action that caused it (e.g. creating an invoice).
     *
     * @param array<string, scalar|null> $params placeholders of the type's text
     * @param string|null $eventKey one notification per recipient and event key
     * @return bool whether a notification was created (false for duplicates and errors)
     */
    public function notify(int $userId, string $type, array $params = [], ?string $link = null, ?string $eventKey = null, string $audience = self::CUSTOMER): bool
    {
        if (!isset(self::TYPES[$type]) || !in_array($audience, [self::CUSTOMER, self::STAFF], true)) {
            $this->logger->warning('Unknown in-app notification type', ['type' => $type, 'audience' => $audience]);

            return false;
        }
        $clean = [];
        foreach ($params as $name => $value) {
            $clean[(string) $name] = mb_substr(trim((string) $value), 0, 150);
        }
        try {
            $this->db->insert('nx_user_notifications', [
                'user_id' => $userId,
                'audience' => $audience,
                'type' => $type,
                'title_key' => self::TYPES[$type]['title'],
                'params' => json_encode($clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'link' => self::safeLink($link),
                'dedupe_key' => $eventKey !== null ? hash('sha256', $type . '|' . $eventKey) : null,
                'created_at' => $this->clock->nowString(),
            ]);
        } catch (PDOException $exception) {
            if (($exception->errorInfo[1] ?? null) !== 1062) {
                $this->logger->error('In-app notification could not be saved', ['type' => $type, 'error' => $exception->getMessage()]);
            }

            return false;
        } catch (Throwable $exception) {
            $this->logger->error('In-app notification could not be saved', ['type' => $type, 'error' => $exception->getMessage()]);

            return false;
        }

        return true;
    }

    /**
     * Called for every queued e-mail (NotificationRouter): creates the in-app
     * entry for the events listed in MAIL, independent of the e-mail settings.
     *
     * @param array<string, scalar|null> $variables the e-mail's template variables
     */
    public function fromMail(string $email, string $template, array $variables, ?string $uniqueKey = null): void
    {
        if (!isset(self::MAIL[$template])) {
            return;
        }
        [$type, $audience, $placeholders, $keyVariables] = self::MAIL[$template];
        try {
            $user = $this->db->fetchOne(
                'SELECT u.`id`, r.`is_staff` FROM `nx_users` u JOIN `nx_roles` r ON r.`id` = u.`role_id` WHERE u.`email` = ?',
                [mb_strtolower($email)],
            );
        } catch (Throwable $exception) {
            $this->logger->error('In-app notification: recipient lookup failed', ['template' => $template, 'error' => $exception->getMessage()]);

            return;
        }
        if ($user === null || ($audience === self::STAFF && (int) $user['is_staff'] !== 1)) {
            return;
        }
        $params = [];
        foreach ($placeholders as $param => $variable) {
            $params[$param] = (string) ($variables[$variable] ?? '');
        }
        $link = null;
        foreach (self::LINK_VARIABLES as $variable) {
            if (isset($variables[$variable]) && ($link = $this->pathOf((string) $variables[$variable])) !== null) {
                break;
            }
        }
        $link ??= match ($type) {
            'payment_received' => $this->invoiceLink((int) $user['id'], (string) ($variables['invoice_number'] ?? '')),
            'order_review' => '/orders',
            default => null,
        };
        $eventKey = null;
        if ($uniqueKey !== null && $uniqueKey !== '') {
            $eventKey = 'mail:' . $uniqueKey;
        } elseif ($keyVariables !== []) {
            $eventKey = implode('|', array_map(static fn (string $v): string => (string) ($variables[$v] ?? ''), $keyVariables));
        }
        $this->notify((int) $user['id'], $type, $params, $link, $eventKey, $audience);
    }

    public function unreadCount(int $userId, string $audience): int
    {
        [$where, $params] = $this->visibleTypes($userId, $audience);

        return (int) $this->db->fetchValue(
            'SELECT COUNT(*) FROM `nx_user_notifications` WHERE `user_id` = ? AND `audience` = ? AND `read_at` IS NULL' . $where,
            [$userId, $audience, ...$params],
        );
    }

    /** For the badge in the top bars: never throws (the page must render, e.g. before the migration ran). */
    public function unreadBadge(int $userId, string $audience): int
    {
        try {
            return $this->unreadCount($userId, $audience);
        } catch (Throwable $exception) {
            $this->logger->error('Unread notifications unavailable', ['error' => $exception->getMessage()]);

            return 0;
        }
    }

    /**
     * @return list<array{id: int, type: string, title: string, icon: string, href: string|null, read: bool, created_at: string}>
     */
    public function latest(int $userId, string $audience, int $limit = 8): array
    {
        [$where, $params] = $this->visibleTypes($userId, $audience);

        return array_map($this->present(...), $this->db->fetchAll(
            'SELECT * FROM `nx_user_notifications` WHERE `user_id` = ? AND `audience` = ?' . $where . ' ORDER BY `id` DESC LIMIT ' . max(1, min(50, $limit)),
            [$userId, $audience, ...$params],
        ));
    }

    /**
     * @return array{items: list<array{id: int, type: string, title: string, icon: string, href: string|null, read: bool, created_at: string}>, total: int}
     */
    public function paginate(int $userId, string $audience, int $page, int $perPage = 30): array
    {
        [$where, $params] = $this->visibleTypes($userId, $audience);

        return [
            'items' => array_map($this->present(...), $this->db->fetchAll(
                'SELECT * FROM `nx_user_notifications` WHERE `user_id` = ? AND `audience` = ?' . $where . ' ORDER BY `id` DESC LIMIT ? OFFSET ?',
                [$userId, $audience, ...$params, $perPage, max(0, ($page - 1) * $perPage)],
            )),
            'total' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_user_notifications` WHERE `user_id` = ? AND `audience` = ?' . $where, [$userId, $audience, ...$params]),
        ];
    }

    /**
     * A notification of the user in this area (null for other users' IDs).
     *
     * @return array{id: int, type: string, title: string, icon: string, href: string|null, read: bool, created_at: string}|null
     */
    public function find(int $userId, string $audience, int $id): ?array
    {
        [$where, $params] = $this->visibleTypes($userId, $audience);
        $row = $this->db->fetchOne('SELECT * FROM `nx_user_notifications` WHERE `id` = ? AND `user_id` = ? AND `audience` = ?' . $where, [$id, $userId, $audience, ...$params]);

        return $row === null ? null : $this->present($row);
    }

    /** Marks one notification of the user as read; false when it is not theirs. */
    public function markRead(int $userId, string $audience, int $id): bool
    {
        if ($this->find($userId, $audience, $id) === null) {
            return false;
        }
        $this->db->run(
            'UPDATE `nx_user_notifications` SET `read_at` = ? WHERE `id` = ? AND `user_id` = ? AND `audience` = ? AND `read_at` IS NULL',
            [$this->clock->nowString(), $id, $userId, $audience],
        );

        return true;
    }

    public function markAllRead(int $userId, string $audience): int
    {
        return $this->db->run(
            'UPDATE `nx_user_notifications` SET `read_at` = ? WHERE `user_id` = ? AND `audience` = ? AND `read_at` IS NULL',
            [$this->clock->nowString(), $userId, $audience],
        )->rowCount();
    }

    /**
     * SQL condition limiting staff entries to the types the reader may see now.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function visibleTypes(int $userId, string $audience): array
    {
        if ($audience !== self::STAFF) {
            return ['', []];
        }
        $role = $this->db->fetchOne('SELECT r.`id`, r.`slug` FROM `nx_users` u JOIN `nx_roles` r ON r.`id` = u.`role_id` WHERE u.`id` = ?', [$userId]);
        $granted = $role === null ? [] : ($role['slug'] === 'super_admin'
            ? array_values(self::STAFF_TYPE_PERMISSIONS)
            : array_column($this->db->fetchAll('SELECT `permission` FROM `nx_role_permissions` WHERE `role_id` = ?', [(int) $role['id']]), 'permission'));
        $hidden = array_keys(array_filter(self::STAFF_TYPE_PERMISSIONS, static fn (string $permission): bool => !in_array($permission, $granted, true)));
        if ($hidden === []) {
            return ['', []];
        }

        return [' AND `type` NOT IN (' . implode(',', array_fill(0, count($hidden), '?')) . ')', $hidden];
    }

    /** Scheduler: removes notifications older than the retention period; returns how many. */
    public function prune(): int
    {
        $days = max(7, min(730, $this->settings->int('shell.notification_days') ?: self::DEFAULT_DAYS));
        $before = $this->clock->now()->modify('-' . $days . ' days')->format('Y-m-d H:i:s');
        $removed = 0;
        do {
            $count = $this->db->run('DELETE FROM `nx_user_notifications` WHERE `created_at` < ? ORDER BY `id` LIMIT 5000', [$before])->rowCount();
            $removed += $count;
        } while ($count === 5000);

        return $removed;
    }

    /**
     * A same-origin path for links: relative paths, or absolute URLs on the
     * application's host. Anything else (other hosts, protocol-relative
     * paths, control characters) gives null.
     */
    public function pathOf(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\x00-\x1F\x7F\\\\]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false) {
            return null;
        }
        if (isset($parts['host'])) {
            $app = parse_url($this->config->string('app.url'));
            if (!is_array($app) || strcasecmp((string) ($app['host'] ?? ''), $parts['host']) !== 0 || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)) {
                return null;
            }
        } elseif (isset($parts['scheme'])) {
            return null;
        }
        $path = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '') . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');

        return self::safeLink($path);
    }

    /** Only paths that start with a single "/" (no other host, no scheme). */
    private static function safeLink(?string $link): ?string
    {
        if ($link === null || $link === '' || !str_starts_with($link, '/') || str_starts_with($link, '//') || strlen($link) > 255
            || preg_match('/[\x00-\x1F\x7F\\\\\s]/', $link) === 1) {
            return null;
        }

        return $link;
    }

    private function invoiceLink(int $userId, string $number): string
    {
        $id = $number === '' ? null : $this->db->fetchValue('SELECT `id` FROM `nx_invoices` WHERE `number` = ? AND `user_id` = ?', [$number, $userId]);

        return $id !== null ? '/invoices/' . (int) $id : '/invoices';
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, type: string, title: string, icon: string, href: string|null, read: bool, created_at: string}
     */
    private function present(array $row): array
    {
        $params = json_decode((string) ($row['params'] ?? '{}'), true);
        $replace = [];
        foreach (is_array($params) ? $params : [] as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $replace[$name] = (string) $value;
            }
        }
        $type = (string) $row['type'];

        return [
            'id' => (int) $row['id'],
            'type' => $type,
            'title' => $this->translator->translate((string) $row['title_key'], $replace),
            'icon' => self::TYPES[$type]['icon'] ?? 'bell',
            'href' => self::safeLink(isset($row['link']) ? (string) $row['link'] : null),
            'read' => $row['read_at'] !== null,
            'created_at' => (string) $row['created_at'],
        ];
    }

    /** "Just now", "5 min. ago", "3 h ago", otherwise the local date and time. */
    public function ago(string $createdAt): string
    {
        try {
            $created = new DateTimeImmutable($createdAt, new DateTimeZone('UTC'));
        } catch (Throwable) {
            return $createdAt;
        }
        $seconds = $this->clock->now()->getTimestamp() - $created->getTimestamp();
        if ($seconds < 60) {
            return $this->translator->translate('Just now');
        }
        if ($seconds < 3600) {
            return $this->translator->translate(':n min. ago', ['n' => intdiv($seconds, 60)]);
        }
        if ($seconds < 86400) {
            return $this->translator->translate(':n h ago', ['n' => intdiv($seconds, 3600)]);
        }
        try {
            $timezone = new DateTimeZone($this->settings->string('general.timezone') ?: 'UTC');
        } catch (Throwable) {
            $timezone = new DateTimeZone('UTC');
        }
        $format = ($this->settings->string('general.date_format') ?: 'd.m.Y') . ' ' . ($this->settings->string('general.time_format') ?: 'H:i');

        return $created->setTimezone($timezone)->format($format);
    }
}
