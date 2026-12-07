<?php

declare(strict_types=1);

namespace Nebrix\Discord\Announce;

use Nebrix\Changelog\ChangelogEntries;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Marketing\BlogPosts;
use Nebrix\Marketing\Markdown;
use Nebrix\Marketing\Seo;
use Nebrix\Marketing\SiteContext;
use Nebrix\Settings\SettingsRepository;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Blog posts (kind "blog") and changelog entries (kind "changelog") in
 * their Discord channels: posted once when they become public, edited when
 * they change, removed when they are deleted or set back to draft.
 *
 * The admin controllers call sync…Safely() after every change; the
 * scheduler task syncAll() posts scheduled entries once they are due and
 * catches anything the admin hook missed. DiscordMessenger skips unchanged
 * messages. Only records published within the last RECENT_DAYS are posted
 * for the first time, so switching the feature on does not flood the
 * channel with old posts.
 */
final class NewsAnnouncer
{
    public const RECENT_DAYS = 7;

    public const EXCERPT = 300;

    public const CATEGORY_EMOJI = ['new' => '✨', 'improved' => '⚡', 'fixed' => '🐛', 'security' => '🔒'];

    public function __construct(
        private readonly AnnounceChannels $channels,
        private readonly BotContext $context,
        private readonly BlogPosts $posts,
        private readonly ChangelogEntries $changelog,
        private readonly SiteContext $site,
        private readonly Seo $seo,
        private readonly SettingsRepository $settings,
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function syncBlogPost(int $id): void
    {
        $ref = (string) $id;
        $post = $this->posts->find($id);
        if ($post === null || !$this->posts->isPublic($post)) {
            $this->channels->remove(AnnounceChannels::BLOG, $ref);

            return;
        }
        // The link would lead nowhere while the blog is not shown on the website.
        if (!$this->channels->enabled(AnnounceChannels::BLOG) || !$this->site->blogEnabled()) {
            return;
        }
        if (!$this->channels->posted(AnnounceChannels::BLOG, $ref) && !$this->recent((string) $post['published_at'])) {
            return;
        }
        $this->channels->publish(AnnounceChannels::BLOG, $ref, (string) $this->channels->channel(AnnounceChannels::BLOG), $this->blogMessage($post));
    }

    public function syncChangelogEntry(int $id): void
    {
        $ref = (string) $id;
        $entry = $this->changelog->find($id);
        if ($entry === null || !$this->changelog->isPublic($entry)) {
            $this->channels->remove(AnnounceChannels::CHANGELOG, $ref);

            return;
        }
        if (!$this->channels->enabled(AnnounceChannels::CHANGELOG)) {
            return;
        }
        if (!$this->channels->posted(AnnounceChannels::CHANGELOG, $ref) && !$this->recent((string) $entry['published_at'])) {
            return;
        }
        $this->channels->publish(AnnounceChannels::CHANGELOG, $ref, (string) $this->channels->channel(AnnounceChannels::CHANGELOG), $this->changelogMessage($entry));
    }

    /** For the admin controllers: a failure is logged and never breaks saving. */
    public function syncBlogPostSafely(int $id): void
    {
        try {
            $this->syncBlogPost($id);
        } catch (Throwable $exception) {
            $this->logger->error('Discord blog post sync failed', ['post' => $id, 'message' => $exception->getMessage()]);
        }
    }

    public function syncChangelogEntrySafely(int $id): void
    {
        try {
            $this->syncChangelogEntry($id);
        } catch (Throwable $exception) {
            $this->logger->error('Discord changelog sync failed', ['entry' => $id, 'message' => $exception->getMessage()]);
        }
    }

    /**
     * Scheduler: entries that became public since the last run (scheduled
     * ones), plus every record that already has a message (edited or no
     * longer public).
     *
     * @return array{blog: int, changelog: int}
     */
    public function syncAll(): array
    {
        $since = $this->clock->now()->modify('-' . self::RECENT_DAYS . ' days')->format('Y-m-d H:i:s');
        $now = $this->clock->nowString();
        $counts = ['blog' => 0, 'changelog' => 0];

        $blog = array_map('intval', array_column($this->db->fetchAll(
            'SELECT `id` FROM `nx_blog_posts` WHERE `status` = ? AND `published_at` <= ? AND `published_at` >= ? ORDER BY `published_at`, `id` LIMIT 200',
            [BlogPosts::PUBLISHED, $now, $since],
        ), 'id'));
        foreach (array_unique([...$blog, ...array_map('intval', $this->channels->postedRefs(AnnounceChannels::BLOG))]) as $id) {
            $this->syncBlogPost($id);
            $counts['blog']++;
        }

        $changelog = array_map(static fn (array $entry): int => (int) $entry['id'], $this->changelog->publishedSince($since));
        foreach (array_unique([...$changelog, ...array_map('intval', $this->channels->postedRefs(AnnounceChannels::CHANGELOG))]) as $id) {
            $this->syncChangelogEntry($id);
            $counts['changelog']++;
        }

        return $counts;
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public function blogMessage(array $post): array
    {
        $language = $this->context->channelLanguage();
        $teaser = trim((string) ($post['teaser'] ?? ''));
        $embed = [
            'title' => mb_substr(BotContext::escape((string) $post['title']), 0, 256),
            'url' => $this->seo->url('/blog/' . $post['slug']),
            'description' => BotContext::escape(Markdown::toPlainText($teaser !== '' ? $teaser : (string) $post['body'], self::EXCERPT)),
            'color' => $this->context->color(),
            'footer' => ['text' => mb_substr($this->context->brand() . ' · ' . $this->context->t($language, 'Blog'), 0, 2048)],
            'timestamp' => StatusMessages::iso((string) $post['published_at']),
        ];
        $author = trim((string) ($post['author_name'] ?? ''));
        if ($author !== '') {
            $embed['author'] = ['name' => mb_substr($author, 0, 256)];
        }
        // The cover is public together with the post (MediaController).
        $cover = $this->seo->mediaUrl(isset($post['cover_image']) ? (string) $post['cover_image'] : null);
        if ($cover !== null) {
            $embed['image'] = ['url' => $cover];
        }

        return $this->channels->mention($this->channels->role(AnnounceChannels::BLOG)) + ['embeds' => [$embed]];
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    public function changelogMessage(array $entry): array
    {
        $language = $this->context->channelLanguage();
        $category = (string) $entry['category'];
        $version = trim((string) ($entry['version'] ?? ''));
        $fields = [['name' => $this->context->t($language, 'Category'), 'value' => (self::CATEGORY_EMOJI[$category] ?? '•') . ' ' . $this->context->t($language, ChangelogEntries::CATEGORIES[$category] ?? 'New'), 'inline' => true]];
        if ($version !== '') {
            $fields[] = ['name' => $this->context->t($language, 'Version'), 'value' => BotContext::escape($version), 'inline' => true];
        }
        $title = ($version !== '' ? $version . ' · ' : '') . (string) $entry['title'];
        $embed = [
            'title' => mb_substr(BotContext::escape($title), 0, 256),
            'description' => BotContext::escape(Markdown::toPlainText((string) $entry['body'], self::EXCERPT)),
            'color' => $this->context->color(),
            'fields' => $fields,
            'footer' => ['text' => mb_substr($this->context->brand() . ' · ' . $this->context->t($language, 'Changelog'), 0, 2048)],
            'timestamp' => StatusMessages::iso((string) $entry['published_at']),
        ];
        if ($this->changelogPagePublic()) {
            $embed['url'] = $this->seo->url('/changelog#entry-' . (int) $entry['id']);
        }

        return $this->channels->mention($this->channels->role(AnnounceChannels::CHANGELOG)) + ['embeds' => [$embed]];
    }

    /** /changelog is reachable on the website. */
    public function changelogPagePublic(): bool
    {
        return $this->site->websiteEnabled() && $this->settings->bool('changelog.enabled');
    }

    private function recent(string $publishedAt): bool
    {
        return $publishedAt >= $this->clock->now()->modify('-' . self::RECENT_DAYS . ' days')->format('Y-m-d H:i:s');
    }
}
