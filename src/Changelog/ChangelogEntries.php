<?php

declare(strict_types=1);

namespace Nebrix\Changelog;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;

/**
 * Changelog of the product and the panel (Marketing → Changelog, public at
 * /changelog). An entry is public when it is published and its publication
 * date has been reached – a date in the future schedules it.
 */
class ChangelogEntries
{
    public const DRAFT = 'draft';
    public const PUBLISHED = 'published';

    /** Categories with their English label (translated in the views). */
    public const CATEGORIES = ['new' => 'New', 'improved' => 'Improved', 'fixed' => 'Fixed', 'security' => 'Security'];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * All entries for the administration, newest first.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function all(int $page, int $perPage = 25): array
    {
        return [
            'rows' => $this->db->fetchAll('SELECT * FROM `nx_changelog_entries` ORDER BY COALESCE(`published_at`, `created_at`) DESC, `id` DESC LIMIT ' . max(1, $perPage) . ' OFFSET ' . (max(1, $page) - 1) * $perPage),
            'total' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_changelog_entries`'),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        return $this->db->fetchOne('SELECT * FROM `nx_changelog_entries` WHERE `id` = ?', [$id]);
    }

    /**
     * Public entries, newest first.
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function publicPage(int $page, int $perPage): array
    {
        $now = $this->clock->nowString();

        return [
            'rows' => $this->db->fetchAll(
                'SELECT * FROM `nx_changelog_entries` WHERE `status` = ? AND `published_at` <= ? ORDER BY `published_at` DESC, `id` DESC LIMIT ' . max(1, $perPage) . ' OFFSET ' . (max(1, $page) - 1) * max(1, $perPage),
                [self::PUBLISHED, $now],
            ),
            'total' => (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_changelog_entries` WHERE `status` = ? AND `published_at` <= ?', [self::PUBLISHED, $now]),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function latest(int $limit): array
    {
        return $limit > 0 ? $this->publicPage(1, min($limit, 50))['rows'] : [];
    }

    /**
     * Public entries published since $since (UTC), for the Discord channel.
     *
     * @return list<array<string, mixed>>
     */
    public function publishedSince(string $since): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM `nx_changelog_entries` WHERE `status` = ? AND `published_at` <= ? AND `published_at` >= ? ORDER BY `published_at`, `id` LIMIT 200',
            [self::PUBLISHED, $this->clock->nowString(), $since],
        );
    }

    /**
     * @param array<string, mixed> $entry
     */
    public function isPublic(array $entry): bool
    {
        return $entry['status'] === self::PUBLISHED && $entry['published_at'] !== null && (string) $entry['published_at'] <= $this->clock->nowString();
    }

    /**
     * @param array{version: ?string, title: string, body: string, category: string, status: string, published_at: ?string} $data
     */
    public function save(?int $id, array $data, int $actorId): int
    {
        $now = $this->clock->nowString();
        // Publishing without a date publishes now.
        if ($data['status'] === self::PUBLISHED && $data['published_at'] === null) {
            $data['published_at'] = $now;
        }
        if (!array_key_exists($data['category'], self::CATEGORIES)) {
            throw new \InvalidArgumentException('Unknown changelog category.');
        }
        $row = $data + ['updated_by' => $actorId, 'updated_at' => $now];
        if ($id === null) {
            return $this->db->insert('nx_changelog_entries', $row + ['created_by' => $actorId, 'created_at' => $now]);
        }
        $this->db->update('nx_changelog_entries', $row, ['id' => $id]);

        return $id;
    }

    public function delete(int $id): void
    {
        $this->db->delete('nx_changelog_entries', ['id' => $id]);
    }
}
