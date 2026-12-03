<?php

declare(strict_types=1);

namespace Nebrix\Dashboard;

use DateTimeImmutable;
use Nebrix\Account\TeamService;
use Nebrix\Auth\User;
use Nebrix\Catalog\ProductCategory;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Integration\IntegrationRepository;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;

/**
 * View models of the service cards (service list and dashboard): game
 * cover or operating system logo, connection addresses with copy buttons,
 * the SSH command of servers, the expiry of domains, next due date and
 * price. Everything comes from the database (no remote calls), so the list
 * renders fast; live values (mini graphs) are loaded per card afterwards.
 *
 * Addresses are only shown while a service is active or suspended.
 * Customer labels (nickname, color, tags) come from ServiceLabels.
 */
class ServiceCards
{
    /** Categories whose cards show an operating system and an SSH command. */
    private const SERVERS = [ProductCategory::VPS, ProductCategory::LXC, ProductCategory::DEDICATED];

    private const DOMAIN_WARNING_DAYS = 30;

    public function __construct(
        private readonly Connection $db,
        private readonly IntegrationRepository $integrations,
        private readonly Clock $clock,
        private readonly Sparklines $sparklines,
        private readonly ServiceLabels $labels,
        private readonly ServiceRepository $services,
        private readonly TeamService $team,
        private readonly \Nebrix\Provisioning\ProvisionerRegistry $provisioners,
        private readonly \Nebrix\RemoteConsole\ConsoleSessions $consoles,
        private readonly \Nebrix\Repository\CustomerGroupRepository $groups,
    ) {
    }

    /** @var array<int, ?int> owner id => customer group id of an account whose services are shared with the viewer */
    private array $ownerGroups = [];

    /** @var array<int, bool> customer group id => the group lets its members' services be managed */
    private array $groupManage = [];

    /**
     * Whether the customer group of the service's owner allows managing
     * services (same rule as ServiceController::mayManage). The viewer's own
     * group is taken from the signed-in user, so own services cost no
     * statement unless the account is in a group.
     */
    private function groupAllows(Service $service, ?User $viewer): bool
    {
        $ownerId = $service->userId;
        if ($viewer !== null && $viewer->id === $ownerId) {
            $groupId = $viewer->customerGroupId;
        } else {
            if (!array_key_exists($ownerId, $this->ownerGroups)) {
                $value = $this->db->fetchValue('SELECT `customer_group_id` FROM `nx_users` WHERE `id` = ?', [$ownerId]);
                $this->ownerGroups[$ownerId] = $value !== null ? (int) $value : null;
            }
            $groupId = $this->ownerGroups[$ownerId];
        }
        if ($groupId === null) {
            return true;
        }
        if (!isset($this->groupManage[$groupId])) {
            $group = $this->groups->find($groupId);
            $this->groupManage[$groupId] = $group === null || (bool) $group['can_manage_services'];
        }

        return $this->groupManage[$groupId];
    }

    /**
     * The service list of a user: own and shared services, filtered by a
     * search text and a tag (both optional).
     *
     * The service list: own and shared services as cards, filtered by
     * search text, tag, category (ServiceCategories key) and status
     * (STATUS_FILTERS key). The filters work on the loaded cards, so they
     * add no statement.
     *
     * @return array{services: list<Service>, shared: list<array{service: Service, owner: string, permissions: list<string>}>, cards: list<array<string, mixed>>, shared_cards: list<array<string, mixed>>, tags: list<string>, q: string, tag: string, category: string, status: string, categories: list<array{key: string, label: string, count: int}>, statuses: list<array{key: string, label: string, count: int}>, filtered: bool, total: int, label_colors: array<string, string>}
     */
    public function listing(User $user, string $search = '', string $tag = '', string $category = '', string $status = ''): array
    {
        $services = $this->services->forUser($user->id);
        $shared = $this->team->sharedServices($user);
        $cards = $this->build($services, [], $user);
        $sharedCards = $this->buildShared($shared, $user);

        $tags = [];
        $categoryCounts = [];
        foreach ([...$cards, ...$sharedCards] as $card) {
            foreach ($card['tags'] as $name) {
                $tags[mb_strtolower($name)] ??= $name;
            }
        }
        uasort($tags, 'strnatcasecmp');
        $search = mb_substr(trim($search), 0, 100);
        $tag = isset($tags[mb_strtolower(trim($tag))]) ? $tags[mb_strtolower(trim($tag))] : '';
        $category = ServiceCategories::exists($category) ? $category : '';
        $status = isset(self::STATUS_FILTERS[$status]) ? $status : '';

        // The status chips count the services of the current search, tag and category (every status).
        $own = self::filter($cards, $search, $tag, $category);
        $foreign = self::filter($sharedCards, $search, $tag, $category);
        $statuses = [['key' => '', 'label' => 'All', 'count' => count($own) + count($foreign)]];
        foreach (self::STATUS_FILTERS as $key => $filter) {
            $count = count(self::filter([...$own, ...$foreign], '', '', '', $key));
            if ($count > 0 || $key === $status) {
                $statuses[] = ['key' => $key, 'label' => $filter['label'], 'count' => $count];
            }
        }
        // The category options count the services of the current search, tag and status (every category).
        foreach (self::filter([...$cards, ...$sharedCards], $search, $tag, '', $status) as $card) {
            $key = ServiceCategories::keyOf((string) $card['category']);
            $categoryCounts[$key] = ($categoryCounts[$key] ?? 0) + 1;
        }
        $categories = [];
        foreach (ServiceCategories::TILES as $key => $tile) {
            if (($categoryCounts[$key] ?? 0) > 0 || $key === $category) {
                $categories[] = ['key' => $key, 'label' => $tile['label'], 'count' => $categoryCounts[$key] ?? 0];
            }
        }

        return [
            'services' => $services,
            'shared' => $shared,
            'cards' => self::filter($own, '', '', '', $status),
            'shared_cards' => self::filter($foreign, '', '', '', $status),
            'tags' => array_values($tags),
            'q' => $search,
            'tag' => $tag,
            'category' => $category,
            'status' => $status,
            'categories' => $categories,
            'statuses' => $statuses,
            'filtered' => $search !== '' || $tag !== '' || $category !== '' || $status !== '',
            'total' => count($cards) + count($sharedCards),
            'label_colors' => ServiceLabels::COLOR_NAMES,
        ];
    }

    /** Status filter of the service list: key => label and the service statuses it covers. */
    public const STATUS_FILTERS = [
        'active' => ['label' => 'Active', 'statuses' => [Service::STATUS_ACTIVE]],
        'suspended' => ['label' => 'Suspended', 'statuses' => [Service::STATUS_SUSPENDED]],
        'pending' => ['label' => 'Pending', 'statuses' => [Service::STATUS_PENDING, Service::STATUS_PROVISIONING, Service::STATUS_FAILED]],
        'cancelled' => ['label' => 'Ended', 'statuses' => [Service::STATUS_CANCELLED, Service::STATUS_TERMINATED]],
    ];

    /**
     * @param list<array<string, mixed>> $cards
     * @param string $category ServiceCategories key ('' = all)
     * @param string $status STATUS_FILTERS key ('' = all)
     * @return list<array<string, mixed>>
     */
    public static function filter(array $cards, string $search, string $tag, string $category = '', string $status = ''): array
    {
        $needle = mb_strtolower(trim($search));
        $statuses = self::STATUS_FILTERS[$status]['statuses'] ?? null;

        return array_values(array_filter($cards, static function (array $card) use ($needle, $tag, $category, $statuses): bool {
            if ($tag !== '' && !in_array(mb_strtolower($tag), array_map('mb_strtolower', $card['tags']), true)) {
                return false;
            }
            if ($category !== '' && ServiceCategories::keyOf((string) $card['category']) !== $category) {
                return false;
            }
            if ($statuses !== null && !in_array($card['service']->status, $statuses, true)) {
                return false;
            }

            return $needle === '' || str_contains((string) $card['search'], $needle);
        }));
    }

    /**
     * @param list<Service> $services
     * @param array<int, array{owner: string, permissions: list<string>}> $shared service ID => owner name and team permissions
     * @return list<array<string, mixed>>
     */
    public function build(array $services, array $shared = [], ?User $viewer = null): array
    {
        if ($services === []) {
            return [];
        }
        $games = $this->games($services);
        $templates = $this->templates($services);
        $labels = $this->labels->forServices(array_map(static fn (Service $s): int => $s->id, $services));
        $voiceHosts = [];

        $cards = [];
        foreach ($services as $service) {
            $live = in_array($service->status, [Service::STATUS_ACTIVE, Service::STATUS_SUSPENDED], true);
            $game = $games[(int) ($service->attributes['game_id'] ?? 0)] ?? null;
            $label = $labels[$service->id] ?? ['nickname' => null, 'color' => null, 'tags' => []];
            $sharedWith = $shared[$service->id] ?? null;
            // Owner and team members with the manage permission: labels, bulk actions, console (the server checks again on every request).
            $canManage = $sharedWith === null || in_array('services.manage', $sharedWith['permissions'], true);
            $card = [
                'id' => $service->id,
                'service' => $service,
                // The customer's nickname replaces the product name; the product name stays visible.
                'name' => $label['nickname'] ?? $service->name,
                'product_name' => $service->name,
                'nickname' => $label['nickname'],
                'color' => $label['color'],
                'tags' => $label['tags'],
                'can_label' => $canManage,
                // Offered for bulk start/stop/restart (checked again in full by BulkActions).
                'selectable' => $canManage && $service->isActive() && $this->provisioners->supportsService($service) && $this->groupAllows($service, $viewer),
                // Entries of the row action menu.
                'console' => $canManage && $this->consoles->supports($service) && $this->groupAllows($service, $viewer),
                'credentials' => $service->hasCredentials && $live && ($sharedWith === null || in_array('services.credentials', $sharedWith['permissions'], true)),
                'category' => $service->category,
                'group' => ProductCategory::groupOf($service->category),
                'icon' => ServiceCategories::TILES[ServiceCategories::keyOf($service->category)]['icon'],
                'game_name' => $service->attributes['game_name'] ?? null,
                'cover' => $game !== null && $game['image'] !== null ? '/media/games/' . $game['image'] : null,
                'os' => null,
                'os_name' => null,
                'addresses' => [],
                'ssh' => null,
                'domain' => null,
                'live' => $live,
                'shared' => $sharedWith,
                // Mini graphs (loaded per visible card) and, for game servers, the address found by them.
                'sparkline' => $this->sparklines->available($service),
                'address_pending' => false,
            ];

            if (in_array($service->category, self::SERVERS, true)) {
                $templateName = $templates[(int) ($service->remote['template_id'] ?? 0)] ?? null;
                $os = OsLogo::detect([$templateName, $this->reinstallLabel($service), self::string($service->remote['template'] ?? null), self::string($service->config('ostemplate'))]);
                $card['os'] = $os;
                $card['os_name'] = $templateName ?? (OsLogo::NAMES[$os] ?? null);
                if ($live) {
                    $ipv4 = self::address($service->remote['ipv4'] ?? $service->remote['server_ip'] ?? null);
                    $ipv6 = self::address($service->remote['ipv6'] ?? null);
                    $hostname = self::string($service->option('hostname'));
                    if ($ipv4 !== null) {
                        $card['addresses'][] = ['label' => 'IPv4', 'value' => $ipv4];
                    }
                    if ($ipv6 !== null) {
                        $card['addresses'][] = ['label' => 'IPv6', 'value' => $ipv6];
                    }
                    if ($hostname !== null && preg_match('/^[A-Za-z0-9.-]{1,253}$/', $hostname) === 1) {
                        $card['addresses'][] = ['label' => 'Hostname', 'value' => $hostname];
                    }
                    if ($ipv4 !== null && $os !== 'windows') {
                        $card['ssh'] = 'ssh ' . $this->sshUser($service, $templates) . '@' . $ipv4;
                    }
                }
            } elseif ($service->category === ProductCategory::MINECRAFT && $live) {
                // Primary allocation of the game server, stored once it is known (see Sparklines).
                $address = self::string($service->remote['address'] ?? null);
                if ($address !== null && preg_match('/^[A-Za-z0-9.:\[\]-]{1,120}:\d{1,5}$/', $address) === 1) {
                    $card['addresses'][] = ['label' => 'Address', 'value' => $address];
                } else {
                    $card['address_pending'] = true;
                }
            } elseif ($service->category === ProductCategory::TEAMSPEAK && $live && isset($service->remote['port']) && $service->integrationId !== null) {
                $voiceHosts[$service->integrationId] ??= self::string($this->integrations->find($service->integrationId)?->config('voice_host'));
                if ($voiceHosts[$service->integrationId] !== null) {
                    $card['addresses'][] = ['label' => 'Address', 'value' => $voiceHosts[$service->integrationId] . ':' . (int) $service->remote['port']];
                }
            } elseif ($service->category === ProductCategory::DOMAIN) {
                $card['domain'] = $this->domain($service);
            }
            $card['search'] = mb_strtolower(implode(' ', array_filter([
                '#' . $service->id, $service->name, $label['nickname'], $card['game_name'], $card['os_name'], $sharedWith['owner'] ?? null,
                implode(' ', $label['tags']), implode(' ', array_column($card['addresses'], 'value')), $card['domain']['name'] ?? null,
            ], static fn (mixed $v): bool => is_string($v) && $v !== '')));
            $cards[] = $card;
        }

        return $cards;
    }

    /**
     * Cards of the services shared with the user (team access).
     *
     * @param list<array{service: Service, owner: string, permissions: list<string>}> $shared
     * @return list<array<string, mixed>>
     */
    public function buildShared(array $shared, ?User $viewer = null): array
    {
        $map = [];
        foreach ($shared as $entry) {
            $map[$entry['service']->id] = ['owner' => $entry['owner'], 'permissions' => $entry['permissions']];
        }

        return $this->build(array_map(static fn (array $entry): Service => $entry['service'], $shared), $map, $viewer);
    }

    /**
     * @return array{name: string, expires_at: string|null, days: int|null, warning: bool}
     */
    private function domain(Service $service): array
    {
        $name = self::string($service->option('domain')) ?? $service->name;
        // The end of the paid term; a scheduled cancellation ends it earlier.
        $expires = self::string($service->attributes['cancel_at'] ?? null) ?? $service->nextDueAt;
        $days = null;
        if ($expires !== null && in_array($service->status, [Service::STATUS_ACTIVE, Service::STATUS_SUSPENDED], true)) {
            $today = $this->clock->now()->setTime(0, 0);
            $days = (int) $today->diff(new DateTimeImmutable(substr($expires, 0, 10)))->format('%r%a');
        }

        return ['name' => $name, 'expires_at' => $expires, 'days' => $days, 'warning' => $days !== null && $days <= self::DOMAIN_WARNING_DAYS];
    }

    /**
     * Name and cover image of the games of the services (active games only:
     * covers of inactive games are not public).
     *
     * @param list<Service> $services
     * @return array<int, array{name: string, image: string|null}>
     */
    private function games(array $services): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (Service $s): int => (int) ($s->attributes['game_id'] ?? 0), $services))));
        if ($ids === []) {
            return [];
        }
        $games = [];
        foreach ($this->db->fetchAll('SELECT `id`, `name`, `image`, `is_active` FROM `nx_games` WHERE `id` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $row) {
            $image = (int) $row['is_active'] === 1 && is_string($row['image']) && preg_match('/^[a-f0-9]{32}\.(?:png|jpg)$/', $row['image']) === 1 ? $row['image'] : null;
            $games[(int) $row['id']] = ['name' => (string) $row['name'], 'image' => $image];
        }

        return $games;
    }

    /**
     * Server templates of the services: ID => name (and the cloud-init user).
     *
     * @param list<Service> $services
     * @return array<int|string, string>
     */
    private function templates(array $services): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (Service $s): int => (int) ($s->remote['template_id'] ?? 0), $services))));
        if ($ids === []) {
            return [];
        }
        $templates = [];
        foreach ($this->db->fetchAll('SELECT `id`, `name`, `type`, `cloud_init_user` FROM `nx_server_templates` WHERE `id` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids) as $row) {
            $templates[(int) $row['id']] = (string) $row['name'];
            $user = trim((string) ($row['cloud_init_user'] ?? ''));
            if ($row['type'] === 'kvm' && preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $user) === 1) {
                $templates['user:' . (int) $row['id']] = $user;
            }
        }

        return $templates;
    }

    /**
     * The login user of the SSH command: the cloud-init user of the server's
     * template (KVM), otherwise root.
     *
     * @param array<int|string, string> $templates
     */
    private function sshUser(Service $service, array $templates): string
    {
        return $templates['user:' . (int) ($service->remote['template_id'] ?? 0)] ?? 'root';
    }

    /** Label of the image in the product's reinstall list ("9001|Ubuntu 24.04"). */
    private function reinstallLabel(Service $service): ?string
    {
        $current = self::string($service->remote['template'] ?? null) ?? self::string((string) $service->config('template_vmid', '')) ?? self::string($service->config('ostemplate'));
        if ($current === null) {
            return null;
        }
        foreach (preg_split('/\R/', (string) $service->config('reinstall_templates', '')) ?: [] as $line) {
            $parts = explode('|', $line, 2);
            if (count($parts) === 2 && trim($parts[0]) === $current) {
                return trim($parts[1]);
            }
        }

        return null;
    }

    /** An IP address without the prefix length ("203.0.113.10/24"). */
    private static function address(mixed $value): ?string
    {
        $address = self::string($value);
        if ($address === null) {
            return null;
        }
        $address = explode('/', $address, 2)[0];

        return filter_var($address, FILTER_VALIDATE_IP) !== false ? $address : null;
    }

    private static function string(mixed $value): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
    }
}
