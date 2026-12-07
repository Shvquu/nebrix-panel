<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use DateTimeImmutable;
use DateTimeZone;
use Nebrix\Auth\Role;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;

/**
 * Changelog: admin CRUD with permissions and audit log, the public page
 * (drafts and scheduled entries hidden, escaping, pagination).
 */
final class ChangelogTest extends FeatureTestCase
{
    private SettingsRepository $settings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 12:00:00', new DateTimeZone('UTC')));
        $this->settings = $this->app->container()->get(SettingsRepository::class);
        $this->settings->set('changelog.enabled', true);
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function form(array $overrides = []): array
    {
        return $overrides + [
            'title' => 'Neue Backups',
            'version' => '2.4.0',
            'category' => 'new',
            'body' => "Tägliche **Backups** für alle Server.\n\n- automatisch\n- 7 Tage",
            'status' => 'published',
            'published_at' => '',
        ];
    }

    private function local(string $modify): string
    {
        return $this->clock()->now()->modify($modify)->setTimezone(new DateTimeZone($this->settings->string('general.timezone') ?: 'UTC'))->format('Y-m-d\TH:i');
    }

    private function entryId(string $title): int
    {
        return (int) $this->db->fetchValue('SELECT id FROM nx_changelog_entries WHERE title = ?', [$title]);
    }

    public function testAdminManagesEntriesAndThePublicPageShowsOnlyPublicOnes(): void
    {
        $admin = $this->createUser(Role::ADMIN);
        $this->actingAs($admin);
        self::assertSame(200, $this->get('/admin/changelog/create')->status());
        $this->assertRedirect($this->post('/admin/changelog', $this->form()), '/admin/changelog/' . $this->entryId('Neue Backups'));
        $this->post('/admin/changelog', $this->form(['title' => 'Geplante <b>Funktion</b>', 'version' => '', 'category' => 'improved', 'published_at' => $this->local('+2 days')]));
        $this->post('/admin/changelog', $this->form(['title' => 'Geheimer Entwurf', 'status' => 'draft']));
        $this->post('/admin/changelog', $this->form(['title' => 'XSS', 'category' => 'security', 'body' => '<script>alert(1)</script> [x](javascript:alert(1))']));

        self::assertSame(4, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_changelog_entries'));
        self::assertSame(4, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'changelog.created'"));
        self::assertSame('2026-12-09 12:00:00', $this->db->fetchValue('SELECT published_at FROM nx_changelog_entries WHERE id = ?', [$this->entryId('Geplante <b>Funktion</b>')]), 'Stored in UTC.');
        self::assertNull($this->db->fetchValue('SELECT version FROM nx_changelog_entries WHERE id = ?', [$this->entryId('Geplante <b>Funktion</b>')]), 'An empty version is stored as NULL.');
        $index = $this->get('/admin/changelog')->body();
        self::assertStringContainsString('Geplante &lt;b&gt;Funktion&lt;/b&gt;', $index);
        self::assertStringContainsString('scheduled', $index);

        // Invalid input is refused.
        $this->post('/admin/changelog', $this->form(['title' => 'Kaputt', 'category' => 'marketing']));
        $this->post('/admin/changelog', $this->form(['title' => 'Kaputt', 'published_at' => 'morgen']));
        self::assertSame(0, $this->entryId('Kaputt'));

        $this->cookies = [];
        $page = $this->get('/changelog');
        self::assertSame(200, $page->status());
        $body = $page->body();
        self::assertStringContainsString('Neue Backups', $body);
        self::assertStringContainsString('<strong>Backups</strong>', $body, 'Markdown is rendered.');
        self::assertStringContainsString('id="entry-' . $this->entryId('Neue Backups') . '"', $body);
        self::assertStringContainsString('2.4.0', $body);
        self::assertStringNotContainsString('Geplante', $body, 'Scheduled.');
        self::assertStringNotContainsString('Geheimer Entwurf', $body, 'Draft.');
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $body);
        self::assertStringNotContainsString('<script>alert(1)', $body);
        self::assertStringNotContainsString('href="javascript:', $body, 'Unsafe links are not linked.');
        self::assertStringContainsString('href="/changelog"', $body, 'Footer link.');

        // The publication date arrives.
        $this->clock()->freeze(new DateTimeImmutable('2026-12-09 12:00:01', new DateTimeZone('UTC')));
        self::assertStringContainsString('Geplante &lt;b&gt;Funktion&lt;/b&gt;', $this->get('/changelog')->body());

        // Edit, back to draft, delete.
        $this->actingAs($admin);
        $id = $this->entryId('Neue Backups');
        $this->post('/admin/changelog/' . $id, $this->form(['title' => 'Neue Backups (stündlich)']));
        self::assertSame('Neue Backups (stündlich)', $this->db->fetchValue('SELECT title FROM nx_changelog_entries WHERE id = ?', [$id]));
        $this->post('/admin/changelog/' . $id, $this->form(['title' => 'Neue Backups (stündlich)', 'status' => 'draft']));
        $this->cookies = [];
        self::assertStringNotContainsString('Neue Backups', $this->get('/changelog')->body());
        $this->actingAs($admin);
        $this->post('/admin/changelog/' . $id . '/delete');
        self::assertNull($this->db->fetchOne('SELECT id FROM nx_changelog_entries WHERE id = ?', [$id]));
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'changelog.deleted'"));
        self::assertSame(2, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'changelog.updated'"));

        // Switched off: the page and the footer link are gone.
        $this->settings->set('changelog.enabled', false);
        $this->cookies = [];
        self::assertSame(404, $this->get('/changelog')->status());
        self::assertStringNotContainsString('href="/changelog"', $this->get('/blog')->body() . $this->get('/')->body());
    }

    public function testPublicPageIsPaginated(): void
    {
        $this->settings->set('changelog.per_page', 5);
        for ($n = 1; $n <= 7; $n++) {
            $this->db->insert('nx_changelog_entries', [
                'title' => 'Eintrag ' . $n, 'body' => 'Text ' . $n, 'category' => 'fixed', 'status' => 'published',
                'published_at' => $this->clock()->now()->modify('-' . (10 - $n) . ' days')->format('Y-m-d H:i:s'),
                'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00',
            ]);
        }
        $first = $this->get('/changelog')->body();
        self::assertSame(5, substr_count($first, 'class="site-changelog-entry"'));
        self::assertLessThan(strpos($first, 'Eintrag 6'), strpos($first, 'Eintrag 7'), 'Newest first.');
        self::assertStringContainsString('href="/changelog?page=2"', $first);
        $second = $this->get('/changelog', ['page' => '2'])->body();
        self::assertSame(2, substr_count($second, 'class="site-changelog-entry"'));
        self::assertStringContainsString('Eintrag 1', $second);
        self::assertSame(404, $this->get('/changelog', ['page' => '3'])->status());
    }

    public function testOnlyContentStaffMayManageTheChangelog(): void
    {
        $this->actingAs($this->createUser(Role::CUSTOMER));
        self::assertSame(403, $this->get('/admin/changelog')->status());
        self::assertSame(403, $this->post('/admin/changelog', $this->form())->status());

        $this->actingAs($this->createUser(Role::SUPPORT));
        self::assertSame(403, $this->get('/admin/changelog')->status());
        self::assertSame(403, $this->post('/admin/changelog', $this->form())->status());
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_changelog_entries'));

        // content.view without content.manage: may look, not change.
        $roleId = $this->db->insert('nx_roles', ['slug' => 'editor-viewer', 'name' => 'Viewer', 'is_staff' => 1, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        foreach (['admin.access', 'content.view'] as $permission) {
            $this->db->insert('nx_role_permissions', ['role_id' => $roleId, 'permission' => $permission]);
        }
        $this->db->insert('nx_changelog_entries', ['title' => 'Vorhanden', 'body' => 'Text', 'category' => 'new', 'status' => 'draft', 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00']);
        $id = $this->entryId('Vorhanden');
        $this->actingAs($this->createUser('editor-viewer'));
        self::assertSame(200, $this->get('/admin/changelog')->status());
        self::assertSame(200, $this->get('/admin/changelog/' . $id)->status());
        self::assertSame(403, $this->get('/admin/changelog/create')->status());
        self::assertSame(403, $this->post('/admin/changelog/' . $id, $this->form())->status());
        self::assertSame(403, $this->post('/admin/changelog/' . $id . '/delete')->status());
        self::assertSame('Vorhanden', $this->db->fetchValue('SELECT title FROM nx_changelog_entries WHERE id = ?', [$id]));
    }
}
