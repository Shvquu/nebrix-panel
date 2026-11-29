<?php

declare(strict_types=1);

namespace Nebrix\Shell;

use Nebrix\Account\TeamService;
use Nebrix\Auth\User;
use Nebrix\Authorization\Gate;
use Nebrix\Authorization\Permission;
use Nebrix\Billing\Money;
use Nebrix\Catalog\ProductCategory;
use Nebrix\Database\Connection;
use Nebrix\Settings\SettingsRepository;
use Nebrix\View\Translator;

/**
 * Server-side search of the command palette (Ctrl+K).
 *
 * Every group is scoped on the server: customers find their own objects
 * and the services and invoices shared with them through team access
 * (TeamService, same permissions as the detail pages); staff find only
 * the groups their permissions allow. Results carry plain text only – the
 * browser renders them with textContent.
 *
 * Staff searches use prefix matches (LIKE 'term%') on indexed columns, so
 * they stay index lookups with many customers; customer searches are
 * limited to the account's own rows first and may match anywhere.
 */
final class CommandSearch
{
    public const MIN_LENGTH = 2;
    public const MAX_LENGTH = 100;
    public const PER_GROUP = 8;

    /** Categories whose services have power actions (restart) on the service page. */
    public const SERVER_CATEGORIES = [ProductCategory::VPS, ProductCategory::LXC, ProductCategory::DEDICATED, ProductCategory::MINECRAFT, ProductCategory::TEAMSPEAK];

    private const STATUS_ORDER = "FIELD(s.`status`, 'active', 'suspended', 'provisioning', 'pending', 'failed', 'cancelled', 'terminated')";

    public function __construct(
        private readonly Connection $db,
        private readonly TeamService $team,
        private readonly Gate $gate,
        private readonly Translator $translator,
        private readonly SettingsRepository $settings,
    ) {
    }

    /** Trims, collapses white space and limits the length; '' when too short to search. */
    public static function normalize(string $query): string
    {
        $query = trim((string) preg_replace('/\s+/u', ' ', $query));
        $query = mb_substr($query, 0, self::MAX_LENGTH);

        return mb_strlen($query) >= self::MIN_LENGTH ? $query : '';
    }

    /**
     * Customer area: own services, domains, invoices, tickets and orders
     * plus services/invoices shared with the user (team access).
     *
     * @return list<array{key: string, label: string, items: list<array{title: string, subtitle: string, href: string, icon: string}>}>
     */
    public function forCustomer(User $user, string $query): array
    {
        $query = self::normalize($query);
        if ($query === '') {
            return [];
        }
        $like = '%' . self::escape($query) . '%';
        $id = self::numericId($query);
        [$scope, $scopeParams] = $this->serviceScope($user, 'services.view');
        $match = '(s.`name` LIKE ? OR s.`search_host` LIKE ? OR s.`id` = ? OR EXISTS (SELECT 1 FROM `nx_ip_addresses` ip WHERE ip.`service_id` = s.`id` AND ip.`address` LIKE ?))';
        $matchParams = [$like, $like, $id, $like];

        $groups = [];
        $services = $this->db->fetchAll(
            "SELECT s.`id`, s.`name`, s.`category`, s.`status` FROM `nx_services` s
              WHERE $scope AND s.`category` <> ? AND $match ORDER BY " . self::STATUS_ORDER . ', s.`id` DESC LIMIT ' . self::PER_GROUP,
            [...$scopeParams, ProductCategory::DOMAIN, ...$matchParams],
        );
        $groups[] = $this->group('services', 'Services', array_map(fn (array $row): array => $this->serviceItem($row, '/services/'), $services));

        $domains = $this->db->fetchAll(
            "SELECT s.`id`, s.`name`, s.`category`, s.`status` FROM `nx_services` s
              WHERE $scope AND s.`category` = ? AND $match ORDER BY " . self::STATUS_ORDER . ', s.`name` LIMIT ' . self::PER_GROUP,
            [...$scopeParams, ProductCategory::DOMAIN, ...$matchParams],
        );
        $groups[] = $this->group('domains', 'Domains', array_map(fn (array $row): array => $this->serviceItem($row, '/services/', 'globe'), $domains));

        [$invoiceScope, $invoiceParams] = $this->invoiceScope($user);
        $invoices = $this->db->fetchAll(
            "SELECT i.`id`, i.`number`, i.`status`, i.`total`, i.`currency`, i.`created_at` FROM `nx_invoices` i
              WHERE $invoiceScope AND (i.`number` LIKE ? OR i.`id` = ?) ORDER BY i.`id` DESC LIMIT " . self::PER_GROUP,
            [...$invoiceParams, $like, $id],
        );
        $groups[] = $this->group('invoices', 'Invoices', array_map(fn (array $row): array => $this->invoiceItem($row, '/invoices/'), $invoices));

        if ($this->settings->bool('system.tickets_enabled')) {
            $tickets = $this->db->fetchAll(
                'SELECT t.`id`, t.`subject`, t.`status` FROM `nx_tickets` t
                  WHERE t.`user_id` = ? AND (t.`subject` LIKE ? OR t.`id` = ?) ORDER BY t.`updated_at` DESC LIMIT ' . self::PER_GROUP,
                [$user->id, $like, $id],
            );
            $groups[] = $this->group('tickets', 'Support tickets', array_map(fn (array $row): array => $this->ticketItem($row, '/tickets/'), $tickets));
        }

        $orders = $this->db->fetchAll(
            'SELECT o.`id`, o.`number`, o.`status`, o.`total`, o.`currency`, o.`created_at`,
                    (SELECT MIN(i.`id`) FROM `nx_invoices` i WHERE i.`order_id` = o.`id` AND i.`user_id` = o.`user_id`) AS invoice_id
               FROM `nx_orders` o WHERE o.`user_id` = ? AND (o.`number` LIKE ? OR o.`id` = ?) ORDER BY o.`id` DESC LIMIT ' . self::PER_GROUP,
            [$user->id, $like, $id],
        );
        $groups[] = $this->group('orders', 'Orders', array_map(fn (array $row): array => [
            'title' => (string) $row['number'],
            'subtitle' => $this->subtitle(Money::format((int) $row['total'], (string) $row['currency'], $this->translator->locale()), $this->translator->translate((string) $row['status'])),
            'href' => $row['invoice_id'] !== null ? '/invoices/' . (int) $row['invoice_id'] : '/orders',
            'icon' => 'cart',
        ], $orders));

        return array_values(array_filter($groups, static fn (array $group): bool => $group['items'] !== []));
    }

    /**
     * Services the user may restart (own or shared with "services.manage"),
     * for the "Restart server" command. An empty query lists the newest ones.
     *
     * @return list<array{title: string, subtitle: string, href: string, icon: string}>
     */
    public function serversForCustomer(User $user, string $query): array
    {
        $query = trim(mb_substr($query, 0, self::MAX_LENGTH));
        [$scope, $params] = $this->serviceScope($user, 'services.manage');
        $placeholders = implode(', ', array_fill(0, count(self::SERVER_CATEGORIES), '?'));
        $sql = "SELECT s.`id`, s.`name`, s.`category`, s.`status` FROM `nx_services` s WHERE $scope AND s.`status` = 'active' AND s.`category` IN ($placeholders)";
        $params = [...$params, ...self::SERVER_CATEGORIES];
        if ($query !== '') {
            $like = '%' . self::escape($query) . '%';
            $sql .= ' AND (s.`name` LIKE ? OR s.`search_host` LIKE ?)';
            array_push($params, $like, $like);
        }
        $rows = $this->db->fetchAll($sql . ' ORDER BY s.`name`, s.`id` LIMIT ' . self::PER_GROUP, $params);

        return array_map(fn (array $row): array => $this->serviceItem($row, '/services/', 'refresh', '#service-actions'), $rows);
    }

    /**
     * Administration: only the groups the staff member's permissions allow.
     *
     * @return list<array{key: string, label: string, items: list<array{title: string, subtitle: string, href: string, icon: string}>}>
     */
    public function forStaff(User $user, string $query): array
    {
        $query = self::normalize($query);
        if ($query === '' || !$user->isStaff()) {
            return [];
        }
        $prefix = self::escape(ltrim($query, '#')) . '%';
        $id = self::numericId($query);
        $groups = [];

        if ($this->gate->allows($user, Permission::CUSTOMERS_VIEW)) {
            $groups[] = $this->group('customers', 'Customers', array_map(fn (array $row): array => [
                'title' => self::customerName($row),
                'subtitle' => $this->subtitle('#' . (int) $row['id'], (string) $row['email'], $this->translator->translate((string) $row['status'])),
                'href' => '/admin/customers/' . (int) $row['id'],
                'icon' => 'users',
            ], $this->customers($query, $prefix, $id)));
        }

        if ($this->gate->allows($user, Permission::SERVICES_VIEW)) {
            $ids = $this->ids([
                ['SELECT `id` FROM `nx_services` WHERE `name` LIKE ?', [$prefix]],
                ['SELECT `id` FROM `nx_services` WHERE `search_host` LIKE ?', [$prefix]],
                ['SELECT `service_id` FROM `nx_ip_addresses` WHERE `address` LIKE ? AND `service_id` IS NOT NULL', [$prefix]],
                ['SELECT `id` FROM `nx_services` WHERE `id` = ?', [$id]],
            ], 40);
            $rows = $ids === [] ? [] : $this->db->fetchAll(
                'SELECT s.`id`, s.`name`, s.`category`, s.`status`, u.`email` FROM `nx_services` s JOIN `nx_users` u ON u.`id` = s.`user_id`
                  WHERE s.`id` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY ' . self::STATUS_ORDER . ', s.`id` DESC',
                $ids,
            );
            $services = array_values(array_filter($rows, static fn (array $row): bool => $row['category'] !== ProductCategory::DOMAIN));
            $domains = array_values(array_filter($rows, static fn (array $row): bool => $row['category'] === ProductCategory::DOMAIN));
            $groups[] = $this->group('services', 'Services', array_map(fn (array $row): array => $this->serviceItem($row, '/admin/services/', 'services', '', (string) $row['email']), array_slice($services, 0, self::PER_GROUP)));
            $groups[] = $this->group('domains', 'Domains', array_map(fn (array $row): array => $this->serviceItem($row, '/admin/services/', 'globe', '', (string) $row['email']), array_slice($domains, 0, self::PER_GROUP)));
        }

        if ($this->gate->allows($user, Permission::INVOICES_VIEW)) {
            $rows = $this->db->fetchAll(
                'SELECT i.`id`, i.`number`, i.`status`, i.`total`, i.`currency`, i.`created_at`, u.`email` FROM `nx_invoices` i JOIN `nx_users` u ON u.`id` = i.`user_id`
                  WHERE i.`number` LIKE ? OR i.`id` = ? ORDER BY i.`id` DESC LIMIT ' . self::PER_GROUP,
                [$prefix, $id],
            );
            $groups[] = $this->group('invoices', 'Invoices', array_map(fn (array $row): array => $this->invoiceItem($row, '/admin/invoices/', (string) $row['email']), $rows));
        }

        if ($this->gate->allows($user, Permission::ORDERS_VIEW)) {
            $rows = $this->db->fetchAll(
                'SELECT o.`id`, o.`number`, o.`status`, o.`total`, o.`currency`, u.`email` FROM `nx_orders` o JOIN `nx_users` u ON u.`id` = o.`user_id`
                  WHERE o.`number` LIKE ? OR o.`id` = ? ORDER BY o.`id` DESC LIMIT ' . self::PER_GROUP,
                [$prefix, $id],
            );
            $groups[] = $this->group('orders', 'Orders', array_map(fn (array $row): array => [
                'title' => (string) $row['number'],
                'subtitle' => $this->subtitle((string) $row['email'], Money::format((int) $row['total'], (string) $row['currency'], $this->translator->locale()), $this->translator->translate((string) $row['status'])),
                'href' => '/admin/orders/' . (int) $row['id'],
                'icon' => 'cart',
            ], $rows));
        }

        if ($this->gate->allows($user, Permission::TICKETS_VIEW)) {
            $rows = $this->db->fetchAll(
                'SELECT t.`id`, t.`subject`, t.`status`, u.`email` FROM `nx_tickets` t JOIN `nx_users` u ON u.`id` = t.`user_id`
                  WHERE t.`id` = ? OR t.`subject` LIKE ? ORDER BY t.`id` = ? DESC, t.`updated_at` DESC LIMIT ' . self::PER_GROUP,
                [$id, $prefix, $id],
            );
            $groups[] = $this->group('tickets', 'Support tickets', array_map(fn (array $row): array => $this->ticketItem($row, '/admin/tickets/', (string) $row['email']), $rows));
        }

        return array_values(array_filter($groups, static fn (array $group): bool => $group['items'] !== []));
    }

    // ------------------------------------------------------------- scoping

    /**
     * Services the user may see with the given team permission: their own
     * plus those of accounts that shared them (all or selected services).
     *
     * @return array{0: string, 1: list<int>}
     */
    private function serviceScope(User $user, string $permission): array
    {
        $parts = ['s.`user_id` = ?'];
        $params = [$user->id];
        foreach ($this->team->memberships($user->id) as $membership) {
            /** @var list<string> $permissions */
            $permissions = $membership['permission_list'];
            if (!in_array($permission, $permissions, true)) {
                continue;
            }
            if ((int) $membership['all_services'] === 1) {
                $parts[] = 's.`user_id` = ?';
                $params[] = (int) $membership['owner_id'];
                continue;
            }
            /** @var list<int> $ids */
            $ids = $membership['service_list'];
            if ($ids !== []) {
                $parts[] = '(s.`user_id` = ? AND s.`id` IN (' . implode(', ', array_fill(0, count($ids), '?')) . '))';
                array_push($params, (int) $membership['owner_id'], ...$ids);
            }
        }

        return ['(' . implode(' OR ', $parts) . ')', $params];
    }

    /**
     * Own invoices and those of accounts that granted "billing".
     *
     * @return array{0: string, 1: list<int>}
     */
    private function invoiceScope(User $user): array
    {
        $owners = [$user->id];
        foreach ($this->team->memberships($user->id) as $membership) {
            /** @var list<string> $permissions */
            $permissions = $membership['permission_list'];
            if (in_array('billing', $permissions, true)) {
                $owners[] = (int) $membership['owner_id'];
            }
        }
        $owners = array_values(array_unique($owners));

        return ['i.`user_id` IN (' . implode(', ', array_fill(0, count($owners), '?')) . ')', $owners];
    }

    // -------------------------------------------------------------- queries

    /**
     * Customers (not staff accounts) by e-mail, first/last name, company or
     * customer number – each a prefix lookup on its own index.
     *
     * @return list<array<string, mixed>>
     */
    private function customers(string $query, string $prefix, int $id): array
    {
        $branches = [
            ['SELECT `id` FROM `nx_users` WHERE `email` LIKE ?', [$prefix]],
            ['SELECT `id` FROM `nx_users` WHERE `last_name` LIKE ?', [$prefix]],
            ['SELECT `id` FROM `nx_users` WHERE `first_name` LIKE ?', [$prefix]],
            ['SELECT `id` FROM `nx_users` WHERE `company` LIKE ?', [$prefix]],
            ['SELECT `id` FROM `nx_users` WHERE `id` = ?', [$id]],
        ];
        $words = explode(' ', $query, 2);
        if (count($words) === 2) {
            [$first, $last] = [self::escape($words[0]) . '%', self::escape($words[1]) . '%'];
            $branches[] = ['SELECT `id` FROM `nx_users` WHERE `first_name` LIKE ? AND `last_name` LIKE ?', [$first, $last]];
            $branches[] = ['SELECT `id` FROM `nx_users` WHERE `last_name` LIKE ? AND `first_name` LIKE ?', [$first, $last]];
        }
        $ids = $this->ids($branches, 30);
        if ($ids === []) {
            return [];
        }

        return $this->db->fetchAll(
            'SELECT u.`id`, u.`email`, u.`first_name`, u.`last_name`, u.`company`, u.`status` FROM `nx_users` u JOIN `nx_roles` r ON r.`id` = u.`role_id`
              WHERE r.`is_staff` = 0 AND u.`id` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY u.`last_name`, u.`first_name`, u.`id` LIMIT ' . self::PER_GROUP,
            $ids,
        );
    }

    /**
     * Runs several small indexed lookups and merges their IDs (portable
     * alternative to OR across columns, which may not use the indexes).
     *
     * @param list<array{0: string, 1: list<int|string>}> $branches
     * @return list<int>
     */
    private function ids(array $branches, int $limit): array
    {
        $ids = [];
        foreach ($branches as [$sql, $params]) {
            foreach ($this->db->fetchAll($sql . ' LIMIT ' . $limit, $params) as $row) {
                $ids[(int) array_values($row)[0]] = true;
            }
        }
        unset($ids[0]);

        return array_slice(array_keys($ids), 0, $limit);
    }

    // ---------------------------------------------------------- formatting

    /**
     * @param list<array{title: string, subtitle: string, href: string, icon: string}> $items
     * @return array{key: string, label: string, items: list<array{title: string, subtitle: string, href: string, icon: string}>}
     */
    private function group(string $key, string $label, array $items): array
    {
        return ['key' => $key, 'label' => $this->translator->translate($label), 'items' => $items];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{title: string, subtitle: string, href: string, icon: string}
     */
    private function serviceItem(array $row, string $base, string $icon = 'services', string $fragment = '', string $extra = ''): array
    {
        $category = ProductCategory::exists((string) $row['category']) ? (string) (ProductCategory::get((string) $row['category'])['label'] ?? $row['category']) : (string) $row['category'];

        return [
            'title' => (string) $row['name'],
            'subtitle' => $this->subtitle($extra, $this->translator->translate($category), $this->translator->translate((string) $row['status'])),
            'href' => $base . (int) $row['id'] . $fragment,
            'icon' => $icon,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{title: string, subtitle: string, href: string, icon: string}
     */
    private function invoiceItem(array $row, string $base, string $extra = ''): array
    {
        return [
            'title' => (string) $row['number'],
            'subtitle' => $this->subtitle($extra, Money::format((int) $row['total'], (string) $row['currency'], $this->translator->locale()), $this->translator->translate((string) $row['status'])),
            'href' => $base . (int) $row['id'],
            'icon' => 'invoice',
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{title: string, subtitle: string, href: string, icon: string}
     */
    private function ticketItem(array $row, string $base, string $extra = ''): array
    {
        return [
            'title' => (string) $row['subject'],
            'subtitle' => $this->subtitle('#' . (int) $row['id'], $extra, $this->translator->translate(ucfirst(str_replace('_', ' ', (string) $row['status'])))),
            'href' => $base . (int) $row['id'],
            'icon' => 'support',
        ];
    }

    private function subtitle(string ...$parts): string
    {
        return implode(' · ', array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /** @param array<string, mixed> $row */
    private static function customerName(array $row): string
    {
        $name = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
        $company = trim((string) ($row['company'] ?? ''));
        if ($company !== '') {
            return $name !== '' ? $company . ' (' . $name . ')' : $company;
        }

        return $name !== '' ? $name : (string) $row['email'];
    }

    private static function escape(string $value): string
    {
        return addcslashes($value, '%_\\');
    }

    /** "123", "#123" → 123; 0 when the query is not a number (never matches an ID). */
    private static function numericId(string $query): int
    {
        $digits = ltrim($query, '#');

        return ctype_digit($digits) && strlen($digits) <= 18 ? (int) $digits : 0;
    }
}
