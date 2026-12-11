<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use Nebrix\Auth\Role;
use Nebrix\Changelog\ChangelogEntries;
use Nebrix\Community\WhatsAppPosts;
use Nebrix\Marketing\BlogPosts;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Status\StatusService;
use Nebrix\Tests\FeatureTestCase;

/**
 * Prepared posts for the WhatsApp channel (Marketing → WhatsApp posts):
 * texts from status updates, blog posts and changelog entries that staff
 * copy and mark as posted. Nothing is sent to WhatsApp.
 */
final class WhatsAppPostsTest extends FeatureTestCase
{
    private const CHANNEL = 'https://whatsapp.com/channel/0029VaAbCdEfGhIjKlMn0P1q';

    private SettingsRepository $settings;
    private WhatsAppPosts $posts;
    private StatusService $status;

    protected function setUp(): void
    {
        parent::setUp();
        $this->settings = $this->app->container()->get(SettingsRepository::class);
        $this->posts = $this->app->container()->get(WhatsAppPosts::class);
        $this->status = $this->app->container()->get(StatusService::class);
        $this->settings->set('whatsapp.invite_url', self::CHANNEL);
        $this->settings->set('general.timezone', 'Europe/Berlin');
    }

    private function maintenance(int $adminId, bool $published = true): int
    {
        $component = $this->db->insert('nx_status_components', ['name' => 'Game servers', 'status' => 'operational', 'is_visible' => 1, 'sort_order' => 1, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $hidden = $this->db->insert('nx_status_components', ['name' => 'Internal backup net', 'status' => 'operational', 'is_visible' => 0, 'sort_order' => 2, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);

        return $this->status->create([
            'type' => StatusService::PLANNED, 'title' => 'Kernel *update* FSN', 'impact' => 'none', 'status' => 'scheduled',
            'starts_at' => '2026-12-20 21:00:00', 'ends_at' => '2026-12-20 23:00:00', 'is_published' => $published,
            'component_ids' => [$component, $hidden], 'message' => 'Short restarts of the game servers.',
        ], $adminId, null, false);
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return $this->db->fetchAll('SELECT * FROM `nx_whatsapp_posts` ORDER BY `id`');
    }

    public function testMaintenanceBecomesAGermanPostAndStaffAreNotified(): void
    {
        $admin = $this->createUser(Role::ADMIN);
        $customer = $this->createUser();
        $this->maintenance($admin->id);

        self::assertSame(['created' => 1, 'updated' => 0, 'removed' => 0], $this->posts->sync());
        self::assertSame(['created' => 0, 'updated' => 0, 'removed' => 0], $this->posts->sync(), 'Idempotent.');

        $row = $this->rows()[0];
        self::assertSame('status', $row['source']);
        self::assertSame('pending', $row['status']);
        self::assertSame('Geplante Wartung: Kernel update FSN', $row['title']);
        self::assertSame(implode("\n", [
            '🔧 *Geplante Wartung: Kernel update FSN*',
            '',
            '🗓 20.12.2026 22:00 CET – 21.12.2026 00:00 CET',
            '📍 Betroffen: Game servers',
            '',
            'Short restarts of the game servers.',
            '',
            'Aktueller Stand: http://localhost/status',
        ]), str_replace(rtrim((string) $this->app->container()->get(\Nebrix\Core\Config::class)->string('app.url'), '/'), 'http://localhost', (string) $row['body']));
        self::assertStringNotContainsString('Internal backup net', (string) $row['body'], 'Hidden components are never named.');

        $notified = array_map('intval', array_column($this->db->fetchAll("SELECT `user_id` FROM `nx_user_notifications` WHERE `type` = 'staff_whatsapp_post'"), 'user_id'));
        self::assertContains($admin->id, $notified);
        self::assertNotContains($customer->id, $notified);
    }

    public function testFollowUpsEnglishLanguageAndAutomaticUpdates(): void
    {
        $this->settings->set('whatsapp.post_language', 'en');
        $admin = $this->createUser(Role::ADMIN);
        $id = $this->maintenance($admin->id);
        $this->status->addUpdate($id, 'in_progress', 'The maintenance has started.', null, null, false);
        $this->posts->sync();

        $rows = $this->rows();
        self::assertCount(2, $rows, 'One text per status update.');
        self::assertStringStartsWith('🔧 *Planned maintenance: Kernel update FSN*', (string) $rows[0]['body']);
        self::assertStringStartsWith('🔧 *Maintenance started: Kernel update FSN*', (string) $rows[1]['body']);
        self::assertStringContainsString("\nThe maintenance has started.\n", (string) $rows[1]['body']);

        $this->settings->set('whatsapp.post_language', 'de');
        $this->posts->sync();
        self::assertStringContainsString("\nDie Wartung hat begonnen.\n", (string) $this->rows()[1]['body'], 'Automatic updates are translated; pending texts follow the settings.');
    }

    public function testUnpublishedOldAndSwitchedOffEntriesGetNoText(): void
    {
        $admin = $this->createUser(Role::ADMIN);
        $hidden = $this->maintenance($admin->id, false);
        $this->posts->sync();
        self::assertSame([], $this->rows(), 'Unpublished entries are not posted.');

        // Published long ago and unchanged since: no backlog when the feature is switched on.
        $this->db->update('nx_status_incidents', ['is_published' => 1, 'updated_at' => '2026-01-01 00:00:00'], ['id' => $hidden]);
        $this->db->run('UPDATE `nx_status_updates` SET `created_at` = ? WHERE `incident_id` = ?', ['2026-01-01 00:00:00', $hidden]);
        $this->posts->sync();
        self::assertSame([], $this->rows());

        $this->settings->set('whatsapp.post_drafts', false);
        $this->maintenance($admin->id);
        self::assertSame(['created' => 0, 'updated' => 0, 'removed' => 0], $this->posts->sync());

        $this->settings->set('whatsapp.post_drafts', true);
        $this->settings->set('whatsapp.invite_url', '');
        $this->posts->sync();
        self::assertSame([], $this->rows(), 'Without a WhatsApp link nothing is prepared.');
    }

    public function testPendingTextFollowsItsSourceButHandledTextsStay(): void
    {
        $admin = $this->createUser(Role::ADMIN);
        $id = $this->maintenance($admin->id);
        $this->posts->sync();

        $this->db->update('nx_status_incidents', ['title' => 'Kernel update NBG'], ['id' => $id]);
        self::assertSame(1, $this->posts->sync()['updated']);
        self::assertStringContainsString('Kernel update NBG', (string) $this->rows()[0]['body']);

        $this->db->update('nx_status_incidents', ['is_published' => 0], ['id' => $id]);
        self::assertSame(1, $this->posts->sync()['removed'], 'Unpublished again: the pending text goes away.');
        self::assertSame([], $this->rows());

        $this->db->update('nx_status_incidents', ['is_published' => 1], ['id' => $id]);
        $this->posts->sync();
        $row = $this->rows()[0];
        self::assertTrue($this->posts->mark((int) $row['id'], WhatsAppPosts::POSTED, $admin->id));
        self::assertFalse($this->posts->mark((int) $row['id'], WhatsAppPosts::SKIPPED, $admin->id), 'Handled once only.');

        $this->db->update('nx_status_incidents', ['title' => 'Renamed later'], ['id' => $id]);
        $this->status->delete($id, $admin->id, null);
        $this->posts->sync();
        $kept = $this->rows()[0];
        self::assertSame('posted', $kept['status']);
        self::assertStringContainsString('Kernel update NBG', (string) $kept['body'], 'A posted text is a record of what was posted.');
    }

    public function testBlogAndChangelogTexts(): void
    {
        $admin = $this->createUser(Role::ADMIN);
        $blog = $this->app->container()->get(BlogPosts::class);
        $changelog = $this->app->container()->get(ChangelogEntries::class);
        $postId = $blog->save(null, ['slug' => 'neue-server', 'title' => 'Neue Server in Helsinki', 'teaser' => 'Ab sofort **auch** in Finnland.', 'body' => 'Text', 'author_name' => null, 'status' => BlogPosts::PUBLISHED, 'published_at' => null], $admin->id);
        $entryId = $changelog->save(null, ['version' => '2.4', 'title' => 'Dark mode', 'body' => 'Das Panel hat jetzt einen dunklen Modus.', 'category' => 'new', 'status' => ChangelogEntries::PUBLISHED, 'published_at' => null], $admin->id);
        $changelog->save(null, ['version' => null, 'title' => 'Draft', 'body' => 'x', 'category' => 'fixed', 'status' => 'draft', 'published_at' => null], $admin->id);

        $this->posts->sync();
        $rows = $this->rows();
        self::assertSame([['changelog', (string) $entryId]], array_map(static fn (array $r): array => [$r['source'], $r['ref']], $rows), 'Blog hidden on the website: no blog text; drafts never.');
        self::assertStringStartsWith("✨ *Neu: 2.4 · Dark mode*\n\nDas Panel hat jetzt einen dunklen Modus.", (string) $rows[0]['body']);
        self::assertStringNotContainsString('/changelog', (string) $rows[0]['body'], 'No link while the changelog page is not public.');

        $this->settings->set('website.enabled', true);
        $this->settings->set('blog.enabled', true);
        $this->settings->set('changelog.enabled', true);
        $this->posts->sync();
        $rows = $this->rows();
        self::assertCount(2, $rows);
        self::assertStringContainsString('/changelog#entry-' . $entryId, (string) $rows[0]['body']);
        $post = $rows[1];
        self::assertSame(['blog', (string) $postId], [$post['source'], $post['ref']]);
        self::assertStringStartsWith("📰 *Neue Server in Helsinki*\n\nAb sofort auch in Finnland.\n\nWeiterlesen: ", (string) $post['body']);
        self::assertStringEndsWith('/blog/neue-server', (string) $post['body']);
    }

    public function testAdminPage(): void
    {
        $admin = $this->createUser(Role::ADMIN);
        $this->maintenance($admin->id);
        $this->actingAs($admin);

        $page = $this->get('/admin/whatsapp');
        self::assertSame(200, $page->status());
        $body = $page->body();
        $id = (int) $this->db->fetchValue('SELECT `id` FROM `nx_whatsapp_posts`');
        self::assertGreaterThan(0, $id, 'Opening the page prepares texts without waiting for the scheduler.');
        self::assertStringContainsString('id="wa-text-' . $id . '"', $body);
        self::assertStringContainsString('data-copy="#wa-text-' . $id . '"', $body);
        self::assertStringContainsString('action="/admin/whatsapp/' . $id . '/posted"', $body);
        self::assertStringContainsString('href="/admin/whatsapp"', $body, 'Navigation entry.');
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>|\sstyle="/i', $body);

        $this->assertRedirect($this->post('/admin/whatsapp/' . $id . '/posted'), '/admin/whatsapp');
        self::assertSame('posted', $this->db->fetchValue('SELECT `status` FROM `nx_whatsapp_posts` WHERE `id` = ?', [$id]));
        self::assertSame((string) $admin->id, (string) $this->db->fetchValue('SELECT `handled_by` FROM `nx_whatsapp_posts` WHERE `id` = ?', [$id]));
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_audit_log` WHERE `action` = 'whatsapp.post_posted'"));
        self::assertStringContainsString('Nothing to post right now.', $this->get('/admin/whatsapp')->body());
    }

    public function testOnlyStaffWithThePermission(): void
    {
        $this->actingAs($this->createUser());
        self::assertNotSame(200, $this->get('/admin/whatsapp')->status());

        $this->actingAs($this->createUser(Role::FINANCE));
        self::assertSame(403, $this->get('/admin/whatsapp')->status());
        self::assertSame(403, $this->post('/admin/whatsapp/1/posted')->status());

        $this->actingAs($this->createUser(Role::SUPPORT));
        self::assertSame(200, $this->get('/admin/whatsapp')->status(), 'Support staff publish status updates.');
    }
}
