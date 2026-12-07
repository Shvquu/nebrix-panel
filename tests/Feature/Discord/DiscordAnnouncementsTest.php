<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Discord;

use DateTimeImmutable;
use DateTimeZone;
use Nebrix\Auth\Role;
use Nebrix\Auth\User;
use Nebrix\Discord\Announce\AnnounceTasks;
use Nebrix\Discord\Announce\NewsAnnouncer;
use Nebrix\Discord\Announce\StatusAnnouncer;
use Nebrix\Discord\Announce\StatusPresence;
use Nebrix\Discord\Bot\DiscordMessenger;
use Nebrix\Discord\Gateway\GatewayRunner;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\DiscordBotFixtures;

/**
 * Announcements in Discord against the fake Discord API: blog posts and
 * changelog entries (posted once, edited, removed), scheduled entries,
 * role mentions, manual announcements with their permission, the status
 * board, incident messages, the bot status and /status, /changelog.
 */
final class DiscordAnnouncementsTest extends FeatureTestCase
{
    use DiscordBotFixtures;

    private const BLOG_CHANNEL = '633456789012345678';
    private const CHANGELOG_CHANNEL = '643456789012345678';
    private const ANNOUNCE_CHANNEL = '653456789012345678';
    private const STATUS_CHANNEL = '663456789012345678';
    private const ROLE = '673456789012345678';

    private const MESSAGES = '/api/v10/channels/\d+/messages';

    private SettingsRepository $settings;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 12:00:00', new DateTimeZone('UTC')));
        $this->setUpDiscordBot();
        $this->settings = $this->app->container()->get(SettingsRepository::class);
        foreach ([
            'general.default_language' => 'de', 'blog.enabled' => true, 'changelog.enabled' => true,
            'discord_announce.blog_enabled' => true, 'discord_announce.blog_channel' => self::BLOG_CHANNEL, 'discord_announce.blog_role' => self::ROLE,
            'discord_announce.changelog_enabled' => true, 'discord_announce.changelog_channel' => self::CHANGELOG_CHANNEL,
            'discord_announce.announcement_channel' => self::ANNOUNCE_CHANNEL,
            'discord_status.enabled' => true, 'discord_status.channel' => self::STATUS_CHANNEL, 'discord_status.incident_role' => self::ROLE,
        ] as $key => $value) {
            $this->settings->set($key, $value);
        }
        $this->admin = $this->createUser(Role::ADMIN);
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function blogForm(array $overrides = []): array
    {
        return $overrides + [
            'title' => 'Neues **Rechenzentrum**', 'slug' => 'neues-rechenzentrum', 'teaser' => 'Wir sind umgezogen @everyone.',
            'body' => 'Mehr Leistung.', 'author_name' => 'Erika', 'status' => 'published', 'published_at' => '',
        ];
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function changelogForm(array $overrides = []): array
    {
        return $overrides + ['title' => 'Backups', 'version' => '2.4.0', 'category' => 'new', 'body' => 'Tägliche Backups.', 'status' => 'published', 'published_at' => ''];
    }

    /**
     * Messages the fake API holds in a channel.
     *
     * @return list<array<string, mixed>>
     */
    private function inChannel(string $channel): array
    {
        return array_values(array_filter($this->discordPosted, static fn (array $m): bool => $m['channel'] === $channel));
    }

    private function pendingDeliveries(): int
    {
        return (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_jobs` WHERE `type` = ? AND `status` = 'pending'", [DiscordMessenger::JOB]);
    }

    private function local(string $modify): string
    {
        return $this->clock()->now()->modify($modify)->setTimezone(new DateTimeZone($this->settings->string('general.timezone') ?: 'UTC'))->format('Y-m-d\TH:i');
    }

    public function testBlogPostIsPostedOnceEditedAndRemoved(): void
    {
        $this->actingAs($this->admin);
        $this->post('/admin/blog', $this->blogForm());
        $id = (int) $this->db->fetchValue('SELECT id FROM nx_blog_posts');
        $this->deliverDiscordMessages();

        $posted = $this->inChannel(self::BLOG_CHANNEL);
        self::assertCount(1, $posted);
        $embed = $posted[0]['embeds'][0];
        self::assertSame('Neues \*\*Rechenzentrum\*\*', $embed['title'], 'Markdown of the title is shown literally.');
        self::assertSame('http://localhost/blog/neues-rechenzentrum', $embed['url']);
        self::assertSame('Wir sind umgezogen @everyone.', $embed['description']);
        self::assertSame('Erika', $embed['author']['name']);
        self::assertSame('<@&' . self::ROLE . '>', $posted[0]['content']);
        self::assertSame(['parse' => [], 'roles' => [self::ROLE]], $posted[0]['allowed_mentions'], 'Only the configured role can be pinged.');

        // Saving without a change sends nothing; a change edits the message in place.
        $this->post('/admin/blog/' . $id, $this->blogForm());
        self::assertSame(0, $this->pendingDeliveries());
        $this->post('/admin/blog/' . $id, $this->blogForm(['teaser' => 'Jetzt in Frankfurt.']));
        $this->deliverDiscordMessages();
        self::assertCount(1, $this->discordHttp->requests('POST', self::MESSAGES));
        self::assertCount(1, $this->discordHttp->requests('PATCH', self::MESSAGES . '/\d+'));
        self::assertSame('Jetzt in Frankfurt.', $this->inChannel(self::BLOG_CHANNEL)[0]['embeds'][0]['description']);

        // Back to draft: removed. Published again: posted again. Deleted: removed.
        $this->post('/admin/blog/' . $id, $this->blogForm(['status' => 'draft']));
        $this->deliverDiscordMessages();
        self::assertSame([], $this->inChannel(self::BLOG_CHANNEL));
        $this->post('/admin/blog/' . $id, $this->blogForm());
        $this->deliverDiscordMessages();
        self::assertCount(1, $this->inChannel(self::BLOG_CHANNEL));
        $this->post('/admin/blog/' . $id . '/delete');
        $this->deliverDiscordMessages();
        self::assertSame([], $this->inChannel(self::BLOG_CHANNEL));
        self::assertCount(2, $this->discordHttp->requests('DELETE', self::MESSAGES . '/\d+'));
    }

    public function testNothingIsPostedWhileSwitchedOffAndOldPostsAreLeftOut(): void
    {
        $this->settings->set('discord_announce.blog_enabled', false);
        $this->actingAs($this->admin);
        $this->post('/admin/blog', $this->blogForm());
        $this->settings->set('discord_announce.blog_enabled', true);
        $this->db->insert('nx_blog_posts', [
            'slug' => 'alt', 'title' => 'Alter Beitrag', 'body' => 'Alt', 'status' => 'published',
            'published_at' => '2026-10-01 10:00:00', 'created_at' => '2026-10-01 10:00:00', 'updated_at' => '2026-10-01 10:00:00',
        ]);
        $this->app->container()->get(NewsAnnouncer::class)->syncAll();
        $this->deliverDiscordMessages();

        $posted = $this->inChannel(self::BLOG_CHANNEL);
        self::assertCount(1, $posted, 'The recent post is caught up by the scheduler task, the old one never posted.');
        self::assertSame('http://localhost/blog/neues-rechenzentrum', $posted[0]['embeds'][0]['url']);
    }

    public function testScheduledChangelogEntryIsPostedByTheSchedulerOnlyWhenDue(): void
    {
        $this->settings->set('discord_announce.changelog_role', '');
        $this->actingAs($this->admin);
        $this->post('/admin/changelog', $this->changelogForm(['title' => 'Später <b>neu</b>', 'version' => '', 'category' => 'security', 'published_at' => $this->local('+2 hours')]));
        $this->post('/admin/changelog', $this->changelogForm(['title' => 'Entwurf', 'status' => 'draft']));
        $tasks = $this->app->container()->get(AnnounceTasks::class)->tasks();
        ($tasks['discord.news'][1])();
        $this->deliverDiscordMessages();
        self::assertSame([], $this->inChannel(self::CHANGELOG_CHANNEL), 'Scheduled entries and drafts are not posted.');

        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 14:00:30', new DateTimeZone('UTC')));
        ($tasks['discord.news'][1])();
        $this->deliverDiscordMessages();
        $posted = $this->inChannel(self::CHANGELOG_CHANNEL);
        self::assertCount(1, $posted);
        $embed = $posted[0]['embeds'][0];
        self::assertSame('Später <b>neu</b>', str_replace('\\', '', $embed['title']));
        self::assertStringStartsWith('http://localhost/changelog#entry-', $embed['url']);
        self::assertSame('Tägliche Backups.', $embed['description']);
        self::assertSame(['Kategorie: 🔒 Sicherheit'], array_map(static fn (array $f): string => $f['name'] . ': ' . $f['value'], $embed['fields']));
        self::assertSame('', $posted[0]['content']);
        self::assertSame(['parse' => []], $posted[0]['allowed_mentions'], 'Without a role nobody is mentioned.');

        // The next run changes nothing.
        ($tasks['discord.news'][1])();
        self::assertSame(0, $this->pendingDeliveries());

        // Deleting the entry removes the message.
        $id = (int) $this->db->fetchValue("SELECT id FROM nx_changelog_entries WHERE category = 'security'");
        $this->actingAs($this->admin);
        $this->post('/admin/changelog/' . $id . '/delete');
        $this->deliverDiscordMessages();
        self::assertSame([], $this->inChannel(self::CHANGELOG_CHANNEL));
    }

    public function testManualAnnouncementsNeedDiscordManage(): void
    {
        $form = ['channel' => self::ANNOUNCE_CHANNEL, 'custom_channel' => '', 'title' => 'Wartung', 'body' => 'Heute **Nacht**.', 'color' => '', 'role_id' => '', 'action' => 'post'];
        foreach ([Role::CUSTOMER, Role::SUPPORT] as $role) {
            $this->actingAs($this->createUser($role));
            self::assertSame(403, $this->get('/admin/discord/announcements')->status(), $role);
            self::assertSame(403, $this->post('/admin/discord/announcements', $form)->status(), $role);
        }
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_discord_announcements'));

        $this->actingAs($this->admin);
        self::assertSame(200, $this->get('/admin/discord/announcements')->status());

        // Preview: nothing is stored or sent.
        $preview = $this->post('/admin/discord/announcements', ['action' => 'preview', 'color' => '#e74c3c', 'role_id' => self::ROLE] + $form);
        self::assertSame(200, $preview->status());
        self::assertStringContainsString('fill="#E74C3C"', $preview->body());
        self::assertStringContainsString('&lt;@&amp;' . self::ROLE . '&gt;', $preview->body());
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_discord_announcements'));
        self::assertSame(0, $this->pendingDeliveries());

        // Invalid input: the @everyone role, an invalid custom channel.
        $this->post('/admin/discord/announcements', ['role_id' => self::BOT_GUILD] + $form);
        $this->post('/admin/discord/announcements', ['channel' => 'custom', 'custom_channel' => '12345'] + $form);
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_discord_announcements'));

        $this->post('/admin/discord/announcements', ['color' => '#E74C3C', 'role_id' => self::ROLE] + $form);
        $this->deliverDiscordMessages();
        $id = (int) $this->db->fetchValue('SELECT id FROM nx_discord_announcements');
        $posted = $this->inChannel(self::ANNOUNCE_CHANNEL);
        self::assertCount(1, $posted);
        self::assertSame('<@&' . self::ROLE . '>', $posted[0]['content']);
        self::assertSame(['parse' => [], 'roles' => [self::ROLE]], $posted[0]['allowed_mentions']);
        self::assertSame(['title' => 'Wartung', 'description' => 'Heute **Nacht**.', 'color' => 0xE74C3C], array_intersect_key($posted[0]['embeds'][0], ['title' => 1, 'description' => 1, 'color' => 1]));
        self::assertStringContainsString('Gepostet', $this->get('/admin/discord/announcements')->body());

        // Edit: same message, role removed (content cleared); moving to another channel reposts there.
        $this->post('/admin/discord/announcements/' . $id, ['title' => 'Wartung verschoben'] + $form);
        $this->deliverDiscordMessages();
        $posted = $this->inChannel(self::ANNOUNCE_CHANNEL);
        self::assertCount(1, $posted);
        self::assertSame('', $posted[0]['content']);
        self::assertSame('Wartung verschoben', $posted[0]['embeds'][0]['title']);
        self::assertCount(1, $this->discordHttp->requests('POST', self::MESSAGES));
        $this->post('/admin/discord/announcements/' . $id, ['channel' => 'custom', 'custom_channel' => '683456789012345678', 'title' => 'Wartung verschoben'] + $form);
        $this->deliverDiscordMessages();
        self::assertSame([], $this->inChannel(self::ANNOUNCE_CHANNEL));
        self::assertCount(1, $this->inChannel('683456789012345678'));

        $this->post('/admin/discord/announcements/' . $id . '/delete');
        $this->deliverDiscordMessages();
        self::assertSame([], $this->discordPosted);
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_discord_announcements'));
        foreach (['discord.announcement_posted' => 1, 'discord.announcement_updated' => 2, 'discord.announcement_deleted' => 1] as $action => $count) {
            self::assertSame($count, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_audit_log WHERE action = ?', [$action]), $action);
        }
    }

    public function testStatusBoardAndIncidentMessages(): void
    {
        $this->actingAs($this->admin);
        $this->post('/admin/status/components', ['name' => 'Cloud **Server**', 'group_name' => 'Server', 'status' => 'operational', 'is_visible' => '1', 'sort_order' => '1']);
        $this->post('/admin/status/components', ['name' => 'Intern', 'status' => 'operational']);
        $server = (int) $this->db->fetchValue("SELECT id FROM nx_status_components WHERE group_name = 'Server'");
        $this->deliverDiscordMessages();

        $board = $this->inChannel(self::STATUS_CHANNEL);
        self::assertCount(1, $board);
        $embed = $board[0]['embeds'][0];
        self::assertSame('🟢 Alle Systeme funktionieren', $embed['title']);
        self::assertStringContainsString("**Server**\n🟢 Cloud \*\*Server\*\* – Funktioniert", $embed['description']);
        self::assertStringNotContainsString('Intern', $embed['description'], 'Hidden components stay internal.');
        self::assertSame('http://localhost/status', $embed['url']);
        self::assertSame(['parse' => []], $board[0]['allowed_mentions']);
        $updated = end($embed['fields']);
        self::assertSame('Zuletzt aktualisiert', $updated['name']);

        // The scheduler task a minute later: unchanged, nothing is sent (not even the "last updated" time).
        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 12:01:00', new DateTimeZone('UTC')));
        $this->app->container()->get(StatusAnnouncer::class)->sync();
        self::assertSame(0, $this->pendingDeliveries());

        // An incident: its own message with the role mention, the board shows it.
        $this->post('/admin/status/incidents', [
            'type' => 'incident', 'title' => 'Netzwerk <b>Probleme</b>', 'impact' => 'major', 'status' => 'investigating',
            'component_ids' => [(string) $server], 'message' => 'Wir untersuchen Paketverluste.', 'is_published' => '1',
        ]);
        $incident = (int) $this->db->fetchValue('SELECT id FROM nx_status_incidents');
        $this->deliverDiscordMessages();
        $messages = $this->inChannel(self::STATUS_CHANNEL);
        self::assertCount(2, $messages);
        $incidentMessage = $messages[1];
        self::assertSame('<@&' . self::ROLE . '>', $incidentMessage['content']);
        self::assertSame(['parse' => [], 'roles' => [self::ROLE]], $incidentMessage['allowed_mentions']);
        self::assertSame('🟠 Netzwerk \<b\>Probleme\</b\>', $incidentMessage['embeds'][0]['title']);
        self::assertSame('Wir untersuchen Paketverluste.', $incidentMessage['embeds'][0]['description']);
        $fields = array_column($incidentMessage['embeds'][0]['fields'], 'value', 'name');
        self::assertSame('Wird untersucht', $fields['Status']);
        self::assertSame('Cloud \*\*Server\*\*', $fields['Betrifft:']);
        $board = $messages[0]['embeds'][0];
        self::assertSame('🟠 Teilausfall', $board['title']);
        self::assertStringContainsString('🟠 Cloud \*\*Server\*\* – Teilausfall', $board['description']);
        self::assertSame('Aktuelle Störungen', $board['fields'][0]['name']);
        self::assertStringContainsString('Netzwerk \<b\>Probleme\</b\> – Wird untersucht', $board['fields'][0]['value']);

        // Resolved: the incident message is edited, not deleted; the board is green again.
        $this->post('/admin/status/incidents/' . $incident . '/updates', ['status' => 'resolved', 'message' => 'Behoben.']);
        $this->deliverDiscordMessages();
        $messages = $this->inChannel(self::STATUS_CHANNEL);
        self::assertCount(2, $messages);
        self::assertStringStartsWith('✅ ', $messages[1]['embeds'][0]['title']);
        self::assertSame('Behoben.', $messages[1]['embeds'][0]['description']);
        self::assertSame('✅ Behoben', array_column($messages[1]['embeds'][0]['fields'], 'value', 'name')['Status']);
        self::assertSame('🟢 Alle Systeme funktionieren', $messages[0]['embeds'][0]['title']);
        self::assertCount(2, $this->discordHttp->requests('POST', self::MESSAGES), 'Edited in place.');

        // Unpublished: the incident message is removed.
        $this->post('/admin/status/incidents/' . $incident, ['title' => 'Netzwerk', 'impact' => 'major', 'starts_at' => $this->local('-1 hour'), 'ends_at' => '', 'component_ids' => [(string) $server]]);
        $this->deliverDiscordMessages();
        self::assertCount(1, $this->inChannel(self::STATUS_CHANNEL));
    }

    public function testIncidentsResolvedBeforeTheFeatureWasOnAreNotPosted(): void
    {
        $this->settings->set('discord_status.enabled', false);
        $this->actingAs($this->admin);
        $this->post('/admin/status/incidents', ['type' => 'incident', 'title' => 'Alt', 'impact' => 'minor', 'status' => 'resolved', 'message' => 'Erledigt.', 'is_published' => '1']);
        $this->deliverDiscordMessages();
        self::assertSame([], $this->discordPosted);

        $this->settings->set('discord_status.enabled', true);
        $this->app->container()->get(StatusAnnouncer::class)->sync();
        $this->deliverDiscordMessages();
        self::assertCount(1, $this->discordPosted, 'Only the board.');
    }

    public function testPresenceFollowsTheStatusPage(): void
    {
        $presence = $this->app->container()->get(StatusPresence::class);
        self::assertSame(['text' => 'Alle Systeme funktionieren', 'status' => 'online'], $presence->presence());

        $this->actingAs($this->admin);
        $this->post('/admin/status/incidents', ['type' => 'incident', 'title' => 'Langsam', 'impact' => 'minor', 'status' => 'investigating', 'message' => 'Prüfen.', 'is_published' => '1']);
        self::assertSame(['text' => '1 Störung', 'status' => 'idle'], $presence->presence());
        $this->post('/admin/status/incidents', ['type' => 'incident', 'title' => 'Ausfall', 'impact' => 'critical', 'status' => 'identified', 'message' => 'Ursache gefunden.', 'is_published' => '1']);
        self::assertSame(['text' => '2 Störungen', 'status' => 'dnd'], $presence->presence());
        $this->post('/admin/status/incidents', ['type' => 'incident', 'title' => 'Intern', 'impact' => 'critical', 'status' => 'identified', 'message' => 'Nur intern.']);
        self::assertSame('2 Störungen', $presence->presence()['text'] ?? null, 'Unpublished incidents do not count.');

        // The gateway uses it unless a fixed text is set or it is switched off.
        $runner = $this->app->container()->get(GatewayRunner::class);
        self::assertSame(['text' => '2 Störungen', 'status' => 'dnd'], $runner->presence());
        $this->settings->set('discord_status.presence', false);
        self::assertNull($presence->presence());
        self::assertNull($runner->presence());
    }

    public function testSettingsAcceptOnlyDiscordIds(): void
    {
        $this->actingAs($this->admin);
        $page = $this->get('/admin/settings/discord');
        self::assertSame(200, $page->status());
        self::assertStringContainsString('discord_status__channel', $page->body());
        self::assertStringContainsString('discord_announce__blog_role', $page->body());

        $this->post('/admin/settings/discord', ['group' => 'discord_announce', 'discord_announce__changelog_channel' => '#news', 'discord_announce__blog_channel' => self::BLOG_CHANNEL]);
        self::assertSame(self::CHANGELOG_CHANNEL, $this->settings->string('discord_announce.changelog_channel'), 'Invalid IDs are refused.');
        $this->post('/admin/settings/discord', ['group' => 'discord_status', 'discord_status__enabled' => '1', 'discord_status__channel' => '693456789012345678', 'discord_status__incident_role' => '']);
        self::assertSame('693456789012345678', $this->settings->string('discord_status.channel'));
        self::assertSame('', $this->settings->string('discord_status.incident_role'));
    }

    public function testStatusAndChangelogCommands(): void
    {
        $status = $this->slash('status');
        self::assertSame(64, $status['data']['flags'], 'Only the member sees the answer.');
        self::assertStringContainsString('Alle Systeme funktionieren', self::answerText($status));
        self::assertSame('http://localhost/status', $status['data']['components'][0]['components'][0]['url']);

        $this->actingAs($this->admin);
        $this->post('/admin/status/incidents', ['type' => 'incident', 'title' => 'DNS *langsam*', 'impact' => 'minor', 'status' => 'monitoring', 'message' => 'Beobachten.', 'is_published' => '1']);
        $english = self::answerText($this->slash('status', [], ['locale' => 'en-US']));
        self::assertStringContainsString('Some systems are degraded', $english);
        self::assertStringContainsString('DNS \*langsam\* – Monitoring', $english);

        self::assertStringContainsString('noch keine Changelog-Einträge', self::answerText($this->slash('changelog')));
        for ($n = 1; $n <= 6; $n++) {
            $this->db->insert('nx_changelog_entries', [
                'title' => 'Eintrag ' . $n, 'version' => '1.' . $n, 'body' => 'Text **' . $n . '**', 'category' => 'fixed', 'status' => 'published',
                'published_at' => $this->clock()->now()->modify('-' . (10 - $n) . ' days')->format('Y-m-d H:i:s'),
                'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00',
            ]);
        }
        $this->db->insert('nx_changelog_entries', ['title' => 'Entwurf', 'body' => 'x', 'category' => 'new', 'status' => 'draft', 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00']);
        $answer = $this->slash('changelog');
        self::assertSame(64, $answer['data']['flags']);
        $fields = $answer['data']['embeds'][0]['fields'];
        self::assertCount(5, $fields);
        self::assertSame('🐛 1.6 · Eintrag 6', $fields[0]['name']);
        self::assertStringContainsString('Behoben', $fields[0]['value']);
        self::assertStringNotContainsString('Eintrag 1', self::answerText($answer));
        self::assertStringNotContainsString('Entwurf', self::answerText($answer));
        self::assertSame('http://localhost/changelog', $answer['data']['components'][0]['components'][0]['url']);
    }
}
