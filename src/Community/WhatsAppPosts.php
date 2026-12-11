<?php

declare(strict_types=1);

namespace Nebrix\Community;

use Nebrix\Authorization\Permission;
use Nebrix\Changelog\ChangelogEntries;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Marketing\BlogPosts;
use Nebrix\Marketing\Markdown;
use Nebrix\Marketing\Seo;
use Nebrix\Marketing\SiteContext;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Shell\InAppNotifications;
use Nebrix\Status\StatusService;
use Nebrix\View\Translator;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Ready-to-post texts for the WhatsApp channel or community
 * (DOCUMENTATION/MARKETING.md): one text per published status update
 * (maintenance, incident), blog post and changelog entry.
 *
 * WhatsApp offers no API for posting to channels or communities, so nothing
 * is sent: staff with whatsapp.post get an in-app notification, copy the
 * text in Marketing → WhatsApp posts, post it in WhatsApp and mark it as
 * posted (or skip it).
 *
 * sync() runs every minute (scheduler) and when the admin page is opened.
 * Only recent records get a text, so switching the feature on does not
 * create a backlog: status updates of the last STATUS_HOURS hours, blog
 * posts and changelog entries published within RECENT_DAYS days. Pending
 * texts follow later changes of their source and disappear when it is no
 * longer public; posted and skipped texts are kept unchanged.
 */
final class WhatsAppPosts
{
    public const PENDING = 'pending';
    public const POSTED = 'posted';
    public const SKIPPED = 'skipped';

    public const STATUS_HOURS = 24;
    public const RECENT_DAYS = 7;
    public const EXCERPT = 400;

    /** Headline per entry type and status: emoji and English text with :title. */
    private const HEADLINES = [
        'maintenance' => [
            'scheduled' => ['🔧', 'Planned maintenance: :title'],
            'in_progress' => ['🔧', 'Maintenance started: :title'],
            'completed' => ['✅', 'Maintenance completed: :title'],
        ],
        'incident' => [
            'investigating' => ['⚠️', 'Disruption: :title'],
            'identified' => ['🔎', 'Cause identified: :title'],
            'monitoring' => ['👀', 'Fix applied, we are monitoring: :title'],
            'resolved' => ['✅', 'Resolved: :title'],
        ],
    ];

    private const CATEGORY_EMOJI = ['new' => '✨', 'improved' => '⚡', 'fixed' => '🐛', 'security' => '🔒'];

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly SettingsRepository $settings,
        private readonly Translator $translator,
        private readonly WhatsAppCommunity $community,
        private readonly StatusService $status,
        private readonly BlogPosts $blog,
        private readonly ChangelogEntries $changelog,
        private readonly SiteContext $site,
        private readonly Seo $seo,
        private readonly InAppNotifications $notifications,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** A WhatsApp link is set and preparing posts is switched on. */
    public function enabled(): bool
    {
        return $this->community->enabled() && $this->settings->bool('whatsapp.post_drafts');
    }

    public function language(): string
    {
        $language = $this->settings->string('whatsapp.post_language');

        return in_array($language, ['de', 'en'], true) ? $language : 'de';
    }

    /**
     * Creates texts for new records, refreshes pending ones and removes
     * pending texts whose source is no longer public.
     *
     * @return array{created: int, updated: int, removed: int}
     */
    public function sync(): array
    {
        $result = ['created' => 0, 'updated' => 0, 'removed' => 0];
        if (!$this->enabled()) {
            return $result;
        }

        $wanted = [];
        foreach ($this->recentStatusUpdates() as $id) {
            $wanted[] = ['status', $id];
        }
        $since = $this->clock->now()->modify('-' . self::RECENT_DAYS . ' days')->format('Y-m-d H:i:s');
        if ($this->site->blogEnabled()) {
            foreach ($this->db->fetchAll(
                'SELECT `id` FROM `nx_blog_posts` WHERE `status` = ? AND `published_at` <= ? AND `published_at` >= ? ORDER BY `published_at`, `id` LIMIT 200',
                [BlogPosts::PUBLISHED, $this->clock->nowString(), $since],
            ) as $row) {
                $wanted[] = ['blog', (int) $row['id']];
            }
        }
        foreach ($this->changelog->publishedSince($since) as $entry) {
            $wanted[] = ['changelog', (int) $entry['id']];
        }
        foreach ($this->db->fetchAll('SELECT `source`, `ref` FROM `nx_whatsapp_posts` WHERE `status` = ? ORDER BY `id`', [self::PENDING]) as $row) {
            $wanted[] = [(string) $row['source'], (int) $row['ref']];
        }

        $seen = [];
        foreach ($wanted as [$source, $ref]) {
            if (isset($seen[$source . ':' . $ref])) {
                continue;
            }
            $seen[$source . ':' . $ref] = true;
            $outcome = $this->syncOne($source, $ref);
            if (isset($result[$outcome])) {
                $result[$outcome]++;
            }
        }
        return $result;
    }

    /** sync() for the admin page: a failure is logged and never breaks the page. */
    public function syncSafely(): void
    {
        try {
            $this->sync();
        } catch (Throwable $exception) {
            $this->logger->error('WhatsApp posts could not be prepared', ['message' => $exception->getMessage()]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function pending(): array
    {
        return $this->db->fetchAll('SELECT * FROM `nx_whatsapp_posts` WHERE `status` = ? ORDER BY `created_at`, `id` LIMIT 100', [self::PENDING]);
    }

    public function pendingCount(): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_whatsapp_posts` WHERE `status` = ?', [self::PENDING]);
    }

    /**
     * Posted and skipped texts, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function history(int $limit = 30): array
    {
        return $this->db->fetchAll(
            'SELECT p.*, u.`first_name`, u.`last_name`, u.`email` FROM `nx_whatsapp_posts` p LEFT JOIN `nx_users` u ON u.`id` = p.`handled_by`
              WHERE p.`status` <> ? ORDER BY p.`handled_at` DESC, p.`id` DESC LIMIT ' . max(1, min(200, $limit)),
            [self::PENDING],
        );
    }

    /**
     * Marks a pending text as posted or skipped. Returns false when the text
     * does not exist or was already handled (e.g. by a colleague).
     */
    public function mark(int $id, string $status, int $userId): bool
    {
        if (!in_array($status, [self::POSTED, self::SKIPPED], true)) {
            throw new \InvalidArgumentException('Invalid status.');
        }
        $now = $this->clock->nowString();

        return $this->db->run(
            'UPDATE `nx_whatsapp_posts` SET `status` = ?, `handled_by` = ?, `handled_at` = ?, `updated_at` = ? WHERE `id` = ? AND `status` = ?',
            [$status, $userId, $now, $now, $id, self::PENDING],
        )->rowCount() === 1;
    }

    /**
     * IDs of status updates that get a text: posted within STATUS_HOURS on
     * a published entry, and the latest update of an open entry that was
     * published (changed) within that time.
     *
     * @return list<int>
     */
    private function recentStatusUpdates(): array
    {
        $since = $this->clock->now()->modify('-' . self::STATUS_HOURS . ' hours')->format('Y-m-d H:i:s');

        return array_map('intval', array_column($this->db->fetchAll(
            'SELECT u.`id` FROM `nx_status_updates` u JOIN `nx_status_incidents` i ON i.`id` = u.`incident_id`
              WHERE i.`is_published` = 1 AND (u.`created_at` >= ?
                 OR (i.`updated_at` >= ? AND i.`resolved_at` IS NULL AND u.`id` = (SELECT MAX(l.`id`) FROM `nx_status_updates` l WHERE l.`incident_id` = i.`id`)))
              ORDER BY u.`created_at`, u.`id` LIMIT 200',
            [$since, $since],
        ), 'id'));
    }

    /**
     * @return string created, updated, removed or unchanged
     */
    private function syncOne(string $source, int $ref): string
    {
        $text = match ($source) {
            'status' => $this->statusText($ref),
            'blog' => $this->blogText($ref),
            'changelog' => $this->changelogText($ref),
            default => null,
        };
        $existing = $this->db->fetchOne('SELECT * FROM `nx_whatsapp_posts` WHERE `source` = ? AND `ref` = ?', [$source, (string) $ref]);
        $now = $this->clock->nowString();

        if ($text === null) {
            // No longer public: a pending text goes away, handled ones stay as a record.
            if ($existing !== null && $existing['status'] === self::PENDING) {
                $this->db->run('DELETE FROM `nx_whatsapp_posts` WHERE `id` = ? AND `status` = ?', [(int) $existing['id'], self::PENDING]);

                return 'removed';
            }

            return 'unchanged';
        }
        if ($existing === null) {
            $this->db->run(
                'INSERT IGNORE INTO `nx_whatsapp_posts` (`source`, `ref`, `title`, `body`, `status`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$source, (string) $ref, mb_substr($text['title'], 0, 200), $text['body'], self::PENDING, $now, $now],
            );
            $id = (int) $this->db->fetchValue('SELECT `id` FROM `nx_whatsapp_posts` WHERE `source` = ? AND `ref` = ?', [$source, (string) $ref]);
            $this->notifyStaff($id, $text['title']);

            return 'created';
        }
        if ($existing['status'] === self::PENDING && ($existing['body'] !== $text['body'] || $existing['title'] !== mb_substr($text['title'], 0, 200))) {
            $this->db->update('nx_whatsapp_posts', ['title' => mb_substr($text['title'], 0, 200), 'body' => $text['body'], 'updated_at' => $now], ['id' => (int) $existing['id']]);

            return 'updated';
        }

        return 'unchanged';
    }

    /**
     * @return array{title: string, body: string}|null
     */
    private function statusText(int $updateId): ?array
    {
        $update = $this->db->fetchOne('SELECT * FROM `nx_status_updates` WHERE `id` = ?', [$updateId]);
        if ($update === null) {
            return null;
        }
        $incident = $this->status->findIncident((int) $update['incident_id']);
        if ($incident === null || !(bool) $incident['is_published']) {
            return null;
        }
        $language = $this->language();
        $maintenance = $incident['type'] === StatusService::PLANNED;
        $status = (string) $update['status'];
        [$emoji, $headline] = self::HEADLINES[$maintenance ? 'maintenance' : 'incident'][$status]
            ?? ($maintenance ? ['🔧', 'Maintenance: :title'] : ['⚠️', 'Disruption: :title']);
        $title = $this->t($headline, ['title' => self::plain((string) $incident['title'])]);

        $lines = [$emoji . ' *' . $title . '*', ''];
        if ($maintenance) {
            $window = $this->status->localTime((string) $incident['starts_at'], $language);
            if ($incident['ends_at'] !== null) {
                $window .= ' – ' . $this->status->localTime((string) $incident['ends_at'], $language);
            }
            $lines[] = '🗓 ' . $window;
        } else {
            $lines[] = '🕒 ' . $this->t('Since :time', ['time' => $this->status->localTime((string) $incident['starts_at'], $language)]);
        }
        // Only components shown on the public status page are named.
        $components = array_column($this->db->fetchAll(
            'SELECT c.`name` FROM `nx_status_incident_components` ic JOIN `nx_status_components` c ON c.`id` = ic.`component_id`
              WHERE ic.`incident_id` = ? AND c.`is_visible` = 1 ORDER BY c.`sort_order`, c.`name`',
            [(int) $incident['id']],
        ), 'name');
        if ($components !== []) {
            $lines[] = '📍 ' . $this->t('Affected: :list', ['list' => implode(', ', array_map('strval', $components))]);
        }
        // Automatic updates (start and end of maintenance) are English source texts.
        $message = trim((string) $update['message']);
        if ($message !== '') {
            $lines[] = '';
            $lines[] = $update['created_by'] === null ? $this->t($message) : $message;
        }
        $lines[] = '';
        $lines[] = $this->t('Current status: :url', ['url' => $this->seo->url('/status')]);

        return ['title' => $title, 'body' => implode("\n", $lines)];
    }

    /**
     * @return array{title: string, body: string}|null
     */
    private function blogText(int $id): ?array
    {
        $post = $this->blog->find($id);
        if ($post === null || !$this->blog->isPublic($post) || !$this->site->blogEnabled()) {
            return null;
        }
        $title = self::plain((string) $post['title']);
        $teaser = trim((string) ($post['teaser'] ?? ''));
        $lines = ['📰 *' . $title . '*', '', Markdown::toPlainText($teaser !== '' ? $teaser : (string) $post['body'], self::EXCERPT), ''];
        $lines[] = $this->t('Read more: :url', ['url' => $this->seo->url('/blog/' . $post['slug'])]);

        return ['title' => $title, 'body' => implode("\n", $lines)];
    }

    /**
     * @return array{title: string, body: string}|null
     */
    private function changelogText(int $id): ?array
    {
        $entry = $this->changelog->find($id);
        if ($entry === null || !$this->changelog->isPublic($entry)) {
            return null;
        }
        $category = (string) $entry['category'];
        $version = trim((string) ($entry['version'] ?? ''));
        $title = self::plain(($version !== '' ? $version . ' · ' : '') . (string) $entry['title']);
        $label = $this->t(ChangelogEntries::CATEGORIES[$category] ?? 'New');
        $lines = [(self::CATEGORY_EMOJI[$category] ?? '•') . ' *' . $label . ': ' . $title . '*', '', Markdown::toPlainText((string) $entry['body'], self::EXCERPT)];
        if ($this->site->websiteEnabled() && $this->settings->bool('changelog.enabled')) {
            $lines[] = '';
            $lines[] = $this->t('Details: :url', ['url' => $this->seo->url('/changelog#entry-' . (int) $entry['id'])]);
        }

        return ['title' => $label . ': ' . $title, 'body' => implode("\n", $lines)];
    }

    /** In-app notification for staff who may post (one per text and person). */
    private function notifyStaff(int $id, string $title): void
    {
        if ($id <= 0) {
            return;
        }
        $staff = array_map('intval', array_column($this->db->fetchAll(
            "SELECT u.`id` FROM `nx_users` u JOIN `nx_roles` r ON r.`id` = u.`role_id`
              WHERE u.`status` = 'active' AND r.`is_staff` = 1
                AND (r.`slug` = 'super_admin' OR (
                    EXISTS (SELECT 1 FROM `nx_role_permissions` p WHERE p.`role_id` = r.`id` AND p.`permission` = ?)
                    AND EXISTS (SELECT 1 FROM `nx_role_permissions` a WHERE a.`role_id` = r.`id` AND a.`permission` = ?)))
              ORDER BY u.`id` LIMIT 500",
            [Permission::WHATSAPP_POST, Permission::ADMIN_ACCESS],
        ), 'id'));
        foreach ($staff as $userId) {
            $this->notifications->notify($userId, 'staff_whatsapp_post', ['title' => $title], '/admin/whatsapp#post-' . $id, 'whatsapp_post:' . $id, InAppNotifications::STAFF);
        }
    }

    /** @param array<string, string> $replace */
    private function t(string $message, array $replace = []): string
    {
        return $this->translator->translateTo($this->language(), $message, $replace);
    }

    /** A title inside WhatsApp bold markers: without the formatting characters themselves, on one line. */
    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace(['*', '_', '~', '`'], '', $text)));
    }
}
