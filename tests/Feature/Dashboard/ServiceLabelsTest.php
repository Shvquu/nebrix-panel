<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Dashboard;

use Nebrix\Security\RateLimiter;
use Nebrix\Tests\FeatureTestCase;

/**
 * Nicknames, colors and tags of services: owner and team members with the
 * manage permission only, validated and escaped everywhere, search and tag
 * filter of the service list.
 */
final class ServiceLabelsTest extends FeatureTestCase
{
    use DashboardHelpers;

    /** @return array<string, mixed>|null */
    private function labels(int $serviceId): ?array
    {
        return $this->db->fetchOne('SELECT nickname, color, tags, updated_by FROM nx_service_labels WHERE service_id = ?', [$serviceId]);
    }

    public function testTheOwnerLabelsAServiceAndSeesItEverywhere(): void
    {
        $owner = $this->createUser();
        $id = $this->service($owner, ['name' => 'VPS M'], ['ipv4' => '203.0.113.10/24']);
        $this->actingAs($owner);

        $response = $this->post('/services/' . $id . '/labels', ['nickname' => "  Web\u{202E}shop  \n live ", 'color' => 'blue', 'tags' => 'Production, web, production, ', 'return_to' => '/dashboard']);
        $this->assertRedirect($response, '/dashboard');
        self::assertSame(['nickname' => 'Web shop live', 'color' => 'blue', 'tags' => '["Production","web"]', 'updated_by' => $owner->id], $this->labels($id), 'Normalized: bidi characters, whitespace and duplicates removed.');
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM nx_audit_log WHERE action = 'service.labels_updated' AND target_id = ?", [(string) $id]));
        self::assertStringContainsString('The label of the service has been saved.', $this->get('/dashboard')->body());

        $list = $this->get('/services')->body();
        self::assertStringContainsString('>Web shop live</a>', $list, 'Nickname instead of the product name.');
        self::assertStringContainsString('VPS M · ', $list, 'The product name stays visible.');
        self::assertStringContainsString('dash-color-blue', $list);
        self::assertStringContainsString('href="/services?tag=Production"', $list);
        self::assertStringContainsString('data-tags="Production, web"', $list);
        self::assertStringContainsString('<option value="web">web</option>', $list, 'Tag filter.');
        self::assertStringContainsString('Web shop live', $this->get('/dashboard')->body());

        // Removing everything deletes the row.
        $this->post('/services/' . $id . '/labels', ['nickname' => '', 'color' => '', 'tags' => '']);
        self::assertNull($this->labels($id));
    }

    public function testLabelsAreEscaped(): void
    {
        $owner = $this->createUser();
        $id = $this->service($owner);
        $this->actingAs($owner);
        $this->post('/services/' . $id . '/labels', ['nickname' => '<script>alert(1)</script>"\'', 'color' => 'red', 'tags' => 'web']);

        foreach (['/services', '/dashboard'] as $page) {
            $body = $this->get($page)->body();
            self::assertStringNotContainsString('<script>alert(1)</script>', $body, $page);
            self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;&quot;&#039;', $body, $page);
            self::assertNoInlineCode($body);
        }
    }

    public function testInvalidLabelsAreRejected(): void
    {
        $owner = $this->createUser();
        $id = $this->service($owner);
        $this->actingAs($owner);

        $cases = [
            [['nickname' => str_repeat('n', 61)], 'The nickname may have at most 60 characters.'],
            [['color' => 'url(evil)'], 'Choose one of the offered colors.'],
            [['tags' => 'a, b, c, d, e, f'], 'A service can have at most 5 tags.'],
            [['tags' => str_repeat('t', 25)], 'A tag may have at most 24 characters.'],
            [['tags' => '<b>bold</b>'], 'Tags may only contain letters, digits, spaces and - _ . # +.'],
            [['nickname' => ['array']], 'Please enter a valid nickname.'],
            [['tags' => ['ok', ['nested']]], 'Please enter valid tags.'],
        ];
        foreach ($cases as [$input, $message]) {
            $response = $this->post('/services/' . $id . '/labels', $input);
            $this->assertRedirect($response, '/services');
            self::assertStringContainsString($message, $this->get('/services')->body());
            self::assertNull($this->labels($id), $message);
        }

        // A list of tags (several fields) is accepted as well; umlauts are letters.
        $this->post('/services/' . $id . '/labels', ['tags' => ['Größe', 'v1.2-beta', 'C#']]);
        self::assertSame('["Größe","v1.2-beta","C#"]', $this->labels($id)['tags'] ?? null);
    }

    public function testOnlyTheOwnerAndManagingMembersMayChangeLabels(): void
    {
        $owner = $this->createUser();
        $shared = $this->service($owner, ['name' => 'Shared']);
        $private = $this->service($owner, ['name' => 'Private']);

        $this->actingAs($this->createUser());
        self::assertSame(404, $this->post('/services/' . $shared . '/labels', ['nickname' => 'hijack'])->status(), 'Other customers.');
        self::assertSame(404, $this->post('/services/999999/labels', ['nickname' => 'x'])->status());

        $viewer = $this->createUser();
        $this->member($owner, $viewer, ['services.view'], [$shared]);
        $this->actingAs($viewer);
        self::assertSame(403, $this->post('/services/' . $shared . '/labels', ['nickname' => 'viewer'])->status(), 'View permission only.');
        self::assertStringNotContainsString('data-label-edit', $this->get('/services')->body(), 'No edit button without the permission.');

        $manager = $this->createUser();
        $this->member($owner, $manager, ['services.view', 'services.manage'], [$shared]);
        $this->actingAs($manager);
        self::assertSame(404, $this->post('/services/' . $private . '/labels', ['nickname' => 'x'])->status(), 'Service not shared.');
        $this->assertRedirect($this->post('/services/' . $shared . '/labels', ['nickname' => 'Team name', 'return_to' => 'https://evil.example/']), '/services');
        self::assertSame('Team name', $this->labels($shared)['nickname'] ?? null);
        self::assertSame($manager->id, $this->labels($shared)['updated_by'] ?? null);
        self::assertNull($this->labels($private));

        // The owner and the viewer see the label of the team member.
        $this->actingAs($viewer);
        self::assertStringContainsString('Team name', $this->get('/services')->body());
        $this->actingAs($owner);
        self::assertStringContainsString('Team name', $this->get('/services')->body());
    }

    public function testCsrfAndRateLimit(): void
    {
        $owner = $this->createUser();
        $id = $this->service($owner);
        $this->actingAs($owner);

        self::assertSame(419, $this->post('/services/' . $id . '/labels', ['nickname' => 'x'], false)->status());
        self::assertNull($this->labels($id));

        $limiter = $this->app->container()->get(RateLimiter::class);
        for ($i = 0; $i < 60; $i++) {
            $limiter->hit('dash-labels:' . $owner->id, 600);
        }
        $this->post('/services/' . $id . '/labels', ['nickname' => 'late']);
        self::assertNull($this->labels($id));
        self::assertStringContainsString('Too many changes.', $this->get('/services')->body());
    }

    public function testSearchAndTagFilter(): void
    {
        $owner = $this->createUser();
        $web = $this->service($owner, ['name' => 'VPS M'], ['ipv4' => '203.0.113.10/24']);
        $db = $this->service($owner, ['name' => 'LXC S', 'category' => 'lxc'], ['ipv4' => '203.0.113.11/24']);
        $game = $this->service($owner, ['name' => 'Minecraft', 'category' => 'minecraft', 'game_name' => 'Minecraft']);
        $this->actingAs($owner);
        $this->post('/services/' . $web . '/labels', ['nickname' => 'Shop', 'tags' => 'prod, web']);
        $this->post('/services/' . $db . '/labels', ['tags' => 'Prod']);

        $cards = static fn (string $body): array => preg_match_all('/data-service-card="(\d+)"/', $body, $m) > 0 ? array_map('intval', $m[1]) : [];

        self::assertEqualsCanonicalizing([$web, $db], $cards($this->get('/services', ['tag' => 'PROD'])->body()), 'Tags match case-insensitively.');
        self::assertSame([$web], $cards($this->get('/services', ['tag' => 'web'])->body()));
        self::assertCount(3, $cards($this->get('/services', ['tag' => 'unknown'])->body()), 'Unknown tags are ignored.');
        self::assertSame([$web], $cards($this->get('/services', ['q' => 'shop'])->body()), 'Search by nickname.');
        self::assertSame([$db], $cards($this->get('/services', ['q' => '203.0.113.11'])->body()), 'Search by address.');
        self::assertSame([$game], $cards($this->get('/services', ['q' => 'minecraft'])->body()));
        self::assertSame([$db], $cards($this->get('/services', ['q' => '#' . $db])->body()), 'Search by number.');
        $none = $this->get('/services', ['q' => 'nothing-matches']);
        self::assertSame([], $cards($none->body()));
        self::assertStringContainsString('No services match your search.', $none->body());
        self::assertSame(200, $this->get('/services', ['q' => ['array']])->status(), 'Invalid input is ignored.');
    }
}
