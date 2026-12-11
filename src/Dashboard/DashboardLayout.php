<?php

declare(strict_types=1);

namespace Nebrix\Dashboard;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;

/**
 * Widgets of the customer dashboard and the layout each user chose:
 * order and hidden widgets (nx_dashboard_preferences). Users without a
 * stored layout see the default order with every widget. Widgets added in
 * a later version appear at their default position in stored layouts.
 * Which widgets an installation offers (tickets, Discord …) is decided by
 * the caller; unknown IDs are dropped.
 */
class DashboardLayout
{
    /** Widget ID => label and width ("wide" spans both columns), in the default order. */
    public const WIDGETS = [
        'onboarding' => ['label' => 'Getting started', 'size' => 'wide'],
        'kpis' => ['label' => 'At a glance', 'size' => 'wide'],
        'actions' => ['label' => 'Quick actions', 'size' => 'wide'],
        'categories' => ['label' => 'Service categories', 'size' => 'wide'],
        'services' => ['label' => 'Services overview', 'size' => 'wide'],
        'finance' => ['label' => 'Finances', 'size' => 'half'],
        'activity' => ['label' => 'Recent activity', 'size' => 'half'],
        'tickets' => ['label' => 'Support tickets', 'size' => 'half'],
        'status' => ['label' => 'System status', 'size' => 'half'],
        'community' => ['label' => 'Discord community', 'size' => 'wide'],
        'whatsapp' => ['label' => 'WhatsApp community', 'size' => 'half'],
    ];

    /**
     * Widgets of earlier versions in stored layouts: the ID they map onto
     * (null = dropped). A merged widget is hidden only when every one of its
     * predecessors was hidden.
     */
    public const ALIASES = ['invoices' => 'finance', 'payments' => 'finance', 'credit' => 'finance', 'figures' => null, 'news' => 'status'];

    /** @var array{user: int, row: array<string, mixed>|null}|null the preferences row read by preferences(), used once by forUser() */
    private ?array $memo = null;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * The user's preferences row (stored layout JSON and when the onboarding
     * checklist was dismissed), read fresh. The row is kept for the next
     * forUser() of the same user, so a page view reads it once.
     *
     * @return array<string, mixed>|null
     */
    public function preferences(int $userId): ?array
    {
        $row = $this->db->fetchOne('SELECT `layout`, `onboarding_dismissed_at` FROM `nx_dashboard_preferences` WHERE `user_id` = ?', [$userId]);
        $this->memo = ['user' => $userId, 'row' => $row];

        return $row;
    }

    /** Drops the row kept by preferences() (after a change of the table). */
    public function forget(): void
    {
        $this->memo = null;
    }

    /**
     * The user's widgets in their order.
     *
     * @param list<string> $available widget IDs offered to the user
     * @return list<array{id: string, label: string, size: string, visible: bool}>
     */
    public function forUser(int $userId, array $available): array
    {
        $row = $this->memo !== null && $this->memo['user'] === $userId ? $this->memo['row'] : $this->db->fetchOne('SELECT `layout` FROM `nx_dashboard_preferences` WHERE `user_id` = ?', [$userId]);
        $this->memo = null;
        $stored = $this->stored($userId, $row ?? []);
        $order = self::merge($stored['order'] ?? [], array_keys(static::WIDGETS));
        $widgets = [];
        foreach ($order as $id) {
            if (in_array($id, $available, true)) {
                $widgets[] = ['id' => $id, 'label' => static::WIDGETS[$id]['label'], 'size' => static::WIDGETS[$id]['size'], 'visible' => !in_array($id, $stored['hidden'] ?? [], true)];
            }
        }

        return $widgets;
    }

    /**
     * Stores order and visibility. Unknown IDs are dropped; widgets missing
     * from the order keep their default position.
     *
     * @param list<mixed> $order
     * @param list<mixed> $visible
     */
    public function save(int $userId, array $order, array $visible): void
    {
        $known = array_keys(static::WIDGETS);
        $submitted = array_values(array_unique(array_filter($order, static fn (mixed $id): bool => is_string($id) && in_array($id, $known, true))));
        $order = self::merge($submitted, $known);
        $visible = array_filter($visible, 'is_string');
        // Widgets that were not offered in the form (e.g. tickets switched off) keep their previous state.
        $this->memo = null;
        $hidden = array_values(array_unique([...array_diff($submitted, $visible), ...array_diff($this->stored($userId)['hidden'] ?? [], $submitted)]));
        $now = $this->clock->nowString();
        $this->db->run(
            'INSERT INTO `nx_dashboard_preferences` (`user_id`, `layout`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE `layout` = VALUES(`layout`), `updated_at` = VALUES(`updated_at`)',
            [$userId, json_encode(['order' => $order, 'hidden' => $hidden], JSON_THROW_ON_ERROR), $now, $now],
        );
    }

    /** Back to the default layout (a dismissed onboarding checklist stays dismissed). */
    public function reset(int $userId): void
    {
        $this->memo = null;
        $this->db->run('UPDATE `nx_dashboard_preferences` SET `layout` = NULL, `updated_at` = ? WHERE `user_id` = ?', [$this->clock->nowString(), $userId]);
    }

    /**
     * Moves a widget one place up or down in a list of IDs.
     *
     * @param list<string> $order
     * @return list<string>
     */
    public static function move(array $order, string $id, string $direction): array
    {
        $index = array_search($id, $order, true);
        if ($index === false) {
            return $order;
        }
        $target = $direction === 'up' ? $index - 1 : $index + 1;
        if ($target < 0 || $target >= count($order)) {
            return $order;
        }
        [$order[$index], $order[$target]] = [$order[$target], $order[$index]];

        return array_values($order);
    }

    /**
     * @param array<string, mixed>|null $row the preferences row (read when null)
     * @return array{order?: list<string>, hidden?: list<string>}
     */
    private function stored(int $userId, ?array $row = null): array
    {
        $row ??= $this->db->fetchOne('SELECT `layout` FROM `nx_dashboard_preferences` WHERE `user_id` = ?', [$userId]);
        $json = $row['layout'] ?? null;
        $layout = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($layout)) {
            return [];
        }
        $strings = static fn (mixed $list): array => is_array($list) ? array_values(array_filter($list, 'is_string')) : [];

        return self::aliased(['order' => $strings($layout['order'] ?? null), 'hidden' => $strings($layout['hidden'] ?? null)]);
    }

    /**
     * Replaces the IDs of earlier widget versions (ALIASES) in a stored layout.
     *
     * @param array{order: list<string>, hidden: list<string>} $layout
     * @return array{order: list<string>, hidden: list<string>}
     */
    public static function aliased(array $layout): array
    {
        $target = static fn (string $id): ?string => array_key_exists($id, self::ALIASES) ? self::ALIASES[$id] : $id;
        $order = [];
        foreach ($layout['order'] as $id) {
            $to = $target($id);
            if ($to !== null && !in_array($to, $order, true)) {
                $order[] = $to;
            }
        }
        $hidden = [];
        $mentioned = array_unique([...$layout['order'], ...$layout['hidden']]);
        foreach ($layout['hidden'] as $id) {
            $to = $target($id);
            if ($to === null) {
                continue;
            }
            // A merged widget is hidden only when every predecessor the layout mentions was hidden.
            $sources = $to === $id ? [$id] : array_keys(array_filter(self::ALIASES, static fn (?string $t): bool => $t === $to));
            if (array_diff(array_intersect($mentioned, $sources), $layout['hidden']) === [] && !in_array($to, $hidden, true)) {
                $hidden[] = $to;
            }
        }

        return ['order' => $order, 'hidden' => $hidden];
    }

    /**
     * The stored order (known IDs only) with the widgets it lacks inserted
     * after the widget that precedes them in the default order (at the top
     * when they come first).
     *
     * @param list<string> $stored
     * @param list<string> $defaults
     * @return list<string>
     */
    private static function merge(array $stored, array $defaults): array
    {
        $order = array_values(array_unique(array_intersect($stored, $defaults)));
        foreach ($defaults as $position => $id) {
            if (in_array($id, $order, true)) {
                continue;
            }
            $insertAt = 0;
            foreach (array_reverse(array_slice($defaults, 0, $position)) as $previous) {
                $found = array_search($previous, $order, true);
                if ($found !== false) {
                    $insertAt = $found + 1;
                    break;
                }
            }
            array_splice($order, $insertAt, 0, [$id]);
        }

        return $order;
    }
}
