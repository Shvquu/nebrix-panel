<?php

declare(strict_types=1);

namespace Nebrix\Dashboard;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Security\ValidationException;

/**
 * Customer-defined labels of services: a nickname (shown instead of the
 * product name), a color from a fixed palette and up to five tags
 * (nx_service_labels). Stored per service, so the owner and the team see
 * the same labels. Who may change them is decided by the controller
 * (owner and team members with "services.manage").
 *
 * Input is normalized: control, format and bidi characters are removed,
 * whitespace collapsed, lengths limited; tags only contain letters,
 * digits, spaces and - _ . # +. Output is escaped by the templates.
 */
class ServiceLabels
{
    public const COLORS = ['red', 'orange', 'amber', 'green', 'teal', 'blue', 'indigo', 'purple', 'pink', 'gray'];

    /** Names of the colors (labels of the color choice). */
    public const COLOR_NAMES = [
        'red' => 'Red', 'orange' => 'Orange', 'amber' => 'Yellow', 'green' => 'Green', 'teal' => 'Teal',
        'blue' => 'Blue', 'indigo' => 'Indigo', 'purple' => 'Purple', 'pink' => 'Pink', 'gray' => 'Gray',
    ];

    public const MAX_TAGS = 5;
    public const TAG_LENGTH = 24;
    public const NICKNAME_LENGTH = 60;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param list<int> $serviceIds
     * @return array<int, array{nickname: string|null, color: string|null, tags: list<string>}>
     */
    public function forServices(array $serviceIds): array
    {
        $serviceIds = array_values(array_unique(array_map('intval', $serviceIds)));
        if ($serviceIds === []) {
            return [];
        }
        $labels = [];
        $rows = $this->db->fetchAll('SELECT `service_id`, `nickname`, `color`, `tags` FROM `nx_service_labels` WHERE `service_id` IN (' . implode(',', array_fill(0, count($serviceIds), '?')) . ')', $serviceIds);
        foreach ($rows as $row) {
            $tags = json_decode((string) ($row['tags'] ?? ''), true);
            $labels[(int) $row['service_id']] = [
                'nickname' => is_string($row['nickname']) && $row['nickname'] !== '' ? $row['nickname'] : null,
                'color' => in_array($row['color'], self::COLORS, true) ? (string) $row['color'] : null,
                'tags' => is_array($tags) ? array_values(array_filter($tags, 'is_string')) : [],
            ];
        }

        return $labels;
    }

    /**
     * Stores the labels of a service (all empty: the row is removed).
     *
     * @param string|list<mixed> $tags comma-separated or a list
     * @return array{nickname: string|null, color: string|null, tags: list<string>}
     *
     * @throws ValidationException
     */
    public function save(int $serviceId, mixed $nickname, mixed $color, string|array $tags, int $actorId): array
    {
        $labels = [
            'nickname' => self::nickname($nickname),
            'color' => self::color($color),
            'tags' => self::tags($tags),
        ];
        if ($labels['nickname'] === null && $labels['color'] === null && $labels['tags'] === []) {
            $this->db->delete('nx_service_labels', ['service_id' => $serviceId]);

            return $labels;
        }
        $now = $this->clock->nowString();
        $tagsJson = $labels['tags'] === [] ? null : json_encode($labels['tags'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->db->run(
            'INSERT INTO `nx_service_labels` (`service_id`, `nickname`, `color`, `tags`, `updated_by`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE `nickname` = VALUES(`nickname`), `color` = VALUES(`color`), `tags` = VALUES(`tags`), `updated_by` = VALUES(`updated_by`), `updated_at` = VALUES(`updated_at`)',
            [$serviceId, $labels['nickname'], $labels['color'], $tagsJson, $actorId, $now, $now],
        );

        return $labels;
    }

    /** @throws ValidationException */
    private static function nickname(mixed $value): ?string
    {
        if ($value !== null && !is_string($value)) {
            throw ValidationException::withMessages(['nickname' => 'Please enter a valid nickname.']);
        }
        $nickname = self::clean((string) $value);
        if (mb_strlen($nickname) > self::NICKNAME_LENGTH) {
            throw ValidationException::withMessages(['nickname' => 'The nickname may have at most 60 characters.']);
        }

        return $nickname === '' ? null : $nickname;
    }

    /** @throws ValidationException */
    private static function color(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || !in_array($value, self::COLORS, true)) {
            throw ValidationException::withMessages(['color' => 'Choose one of the offered colors.']);
        }

        return $value;
    }

    /**
     * @param string|list<mixed> $value
     * @return list<string>
     *
     * @throws ValidationException
     */
    private static function tags(string|array $value): array
    {
        $parts = is_array($value) ? $value : explode(',', $value);
        $tags = [];
        foreach ($parts as $part) {
            if (!is_string($part)) {
                throw ValidationException::withMessages(['tags' => 'Please enter valid tags.']);
            }
            $tag = self::clean($part);
            if ($tag === '') {
                continue;
            }
            if (mb_strlen($tag) > self::TAG_LENGTH) {
                throw ValidationException::withMessages(['tags' => 'A tag may have at most 24 characters.']);
            }
            if (preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._#+-]*$/u', $tag) !== 1) {
                throw ValidationException::withMessages(['tags' => 'Tags may only contain letters, digits, spaces and - _ . # +.']);
            }
            $tags[mb_strtolower($tag)] ??= $tag;
        }
        if (count($tags) > self::MAX_TAGS) {
            throw ValidationException::withMessages(['tags' => 'A service can have at most 5 tags.']);
        }

        return array_values($tags);
    }

    /**
     * Without control, format and bidi characters; whitespace collapsed.
     *
     * @throws ValidationException for invalid UTF-8
     */
    private static function clean(string $value): string
    {
        if (preg_match('//u', $value) !== 1) {
            throw ValidationException::withMessages(['nickname' => 'Please enter valid text.']);
        }
        $value = (string) preg_replace('/[\p{C}]+/u', ' ', $value);

        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }
}
