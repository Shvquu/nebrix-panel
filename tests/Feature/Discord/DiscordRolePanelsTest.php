<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Discord;

use DateTimeImmutable;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Nebrix\Auth\Role;
use Nebrix\Discord\Bot\DiscordMessenger;
use Nebrix\Discord\Gateway\GatewayRunner;
use Nebrix\Discord\Gateway\GatewaySession;
use Nebrix\Discord\Roles\RolePanelJob;
use Nebrix\Discord\Roles\RolePanelService;
use Nebrix\Provisioning\RetryLaterException;
use Nebrix\Security\ValidationException;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\DiscordBotFixtures;

/**
 * Role panels: role safety check when saving, buttons, select menus,
 * unique mode, reaction roles through the gateway handler, rate limits and
 * the cached role check – against the fake Discord API.
 */
final class DiscordRolePanelsTest extends FeatureTestCase
{
    use DiscordBotFixtures;

    private const BOT_USER = '413456789012345678';
    private const BOT_ROLE = '313456789012345601';
    private const GAMER = '313456789012345602';
    private const NEWS = '313456789012345603';
    private const MODERATOR = '313456789012345604';
    private const HIGH = '313456789012345605';
    private const ADMINS = '313456789012345606';
    private const BOOSTER = '313456789012345607';
    private const UNRELATED = '313456789012345608';
    private const NEWS_EMOJI = '513456789012345678';

    /** @var array<string, array<string, mixed>> */
    private array $guildRoles = [];

    /** @var list<string> "PUT role" / "DELETE role" per role change */
    private array $roleChanges = [];

    private RolePanelService $panels;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 12:00:00'));
        $this->setUpDiscordBot();
        $this->app->container()->get(SettingsRepository::class)->set('general.default_language', 'de');
        $this->panels = $this->app->container()->get(RolePanelService::class);

        foreach ([
            [self::BOT_GUILD, '@everyone', 0, '1024', false],
            [self::BOT_ROLE, 'Nebrix Bot', 10, '268435456', true],
            [self::GAMER, 'Gamer', 3, '0', false],
            [self::NEWS, 'News', 2, '0', false],
            [self::MODERATOR, 'Moderator', 5, (string) (1 << 13), false],
            [self::HIGH, 'Above the bot', 12, '0', false],
            [self::ADMINS, 'Admins', 4, '8', false],
            [self::BOOSTER, 'Server Booster', 1, '0', true],
            [self::UNRELATED, 'Unrelated', 1, '0', false],
        ] as [$id, $name, $position, $permissions, $managed]) {
            $this->guildRoles[$id] = ['id' => $id, 'name' => $name, 'position' => $position, 'permissions' => $permissions, 'managed' => $managed];
        }
        $guild = '/api/v10/guilds/' . self::BOT_GUILD;
        $this->discordHttp
            ->on('GET', $guild . '/roles', fn (): Psr7Response => new Psr7Response(200, [], (string) json_encode(array_values($this->guildRoles))))
            ->on('GET', '/api/v10/users/@me', ['id' => self::BOT_USER, 'username' => 'NebrixBot', 'bot' => true])
            ->on('GET', $guild . '/members/' . self::BOT_USER, ['user' => ['id' => self::BOT_USER], 'roles' => [self::BOT_ROLE]])
            ->on('PUT', $guild . '/members/(?<user>\d+)/roles/(?<role>\d+)', function ($request, array $m): Psr7Response {
                $this->roleChanges[] = 'PUT ' . $m['role'];

                return new Psr7Response(204);
            })
            ->on('DELETE', $guild . '/members/(?<user>\d+)/roles/(?<role>\d+)', function ($request, array $m): Psr7Response {
                $this->roleChanges[] = 'DELETE ' . $m['role'];

                return new Psr7Response(204);
            })
            ->on('PUT', '/api/v10/channels/\d+/messages/\d+/reactions/[^/]+/@me', static fn (): Psr7Response => new Psr7Response(204))
            ->on('DELETE', '/api/v10/channels/\d+/messages/\d+/reactions/[^/]+/\d+', static fn (): Psr7Response => new Psr7Response(204));
    }

    /**
     * @param list<array{0: string, 1: string, 2?: string}> $roles role ID, label, emoji
     * @param array<string, mixed> $panel
     */
    private function panel(array $roles, array $panel = []): int
    {
        $rows = array_map(static fn (array $r): array => ['role_id' => $r[0], 'label' => $r[1], 'emoji' => $r[2] ?? '', 'description' => ''], $roles);

        return $this->panels->save(null, $panel + ['title' => 'Pick your roles', 'channel_id' => self::BOT_CHANNEL, 'mode' => 'buttons'], $rows, null);
    }

    /**
     * @param list<string> $roles
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private function clickWithRoles(string $customId, array $roles, array $values = []): array
    {
        return $this->click($customId, $values, null, ['member' => ['user' => ['id' => self::BOT_MEMBER, 'username' => 'ada'], 'roles' => $roles, 'permissions' => '0']]);
    }

    /** Runs the queued role panel jobs like the worker. */
    private function runRoleJobs(): int
    {
        $handler = $this->app->container()->get(RolePanelJob::class);
        $count = 0;
        foreach ($this->db->fetchAll("SELECT `id`, `payload` FROM `nx_jobs` WHERE `type` = ? AND `status` = 'pending' ORDER BY `id`", [RolePanelService::JOB]) as $job) {
            $this->db->run('DELETE FROM `nx_jobs` WHERE `id` = ?', [$job['id']]);
            $handler->handle((array) json_decode((string) $job['payload'], true));
            $count++;
        }

        return $count;
    }

    private function panelMessageId(int $panelId): string
    {
        $row = $this->app->container()->get(DiscordMessenger::class)->row(RolePanelService::KIND, (string) $panelId, self::BOT_CHANNEL);
        self::assertNotNull($row);

        return (string) $row['message_id'];
    }

    private function rolesRequests(): int
    {
        return count($this->discordHttp->requests('GET', '/api/v10/guilds/\d+/roles'));
    }

    public function testSavingChecksEveryRoleWithDiscord(): void
    {
        $this->actingAs($this->createUser(Role::CUSTOMER));
        self::assertNotSame(200, $this->get('/admin/discord/role-panels')->status());

        $this->actingAs($this->createUser(Role::ADMIN));
        $form = $this->get('/admin/discord/role-panels/create');
        self::assertSame(200, $form->status());
        self::assertStringContainsString('Gamer (' . self::GAMER . ')', $form->body(), 'Roles are offered as a select.');
        self::assertMatchesRegularExpression('/value="' . self::MODERATOR . '" disabled/', $form->body(), 'Unsafe roles cannot be picked.');

        foreach ([
            self::MODERATOR => 'Die Rolle Moderator hat gefährliche Berechtigungen',
            self::ADMINS => 'Die Rolle Admins hat gefährliche Berechtigungen',
            self::HIGH => 'Die Rolle Above the bot liegt nicht unter der höchsten Rolle des Bots',
            self::BOT_ROLE => 'Die Rolle Nebrix Bot wird von einer Integration oder einem Bot verwaltet',
            self::BOOSTER => 'Die Rolle Server Booster wird von einer Integration oder einem Bot verwaltet',
            self::BOT_GUILD => '@everyone kann nicht vergeben werden.',
            '399456789012345678' => 'Die Rolle 399456789012345678 gibt es auf dem Server nicht',
        ] as $role => $error) {
            $this->post('/admin/discord/role-panels', ['title' => 'Roles', 'channel_id' => self::BOT_CHANNEL, 'mode' => 'buttons', 'roles' => [['role_id' => self::GAMER, 'label' => 'Gamer'], ['role_id' => (string) $role, 'label' => 'Bad']]]);
            $page = $this->get('/admin/discord/role-panels/create');
            self::assertStringContainsString($error, $page->body(), 'Role ' . $role);
            self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_discord_role_panels`'));
        }

        $response = $this->post('/admin/discord/role-panels', ['title' => 'Roles', 'channel_id' => self::BOT_CHANNEL, 'mode' => 'select', 'max_roles' => '2', 'roles' => [
            ['role_id' => self::GAMER, 'label' => 'Gamer', 'emoji' => '🎮', 'description' => 'Game nights'],
            ['role_id' => self::NEWS, 'label' => 'News', 'emoji' => '<:news:' . self::NEWS_EMOJI . '>'],
            ['role_id' => '', 'label' => '', 'emoji' => ''],
        ]]);
        $id = (int) $this->db->fetchValue('SELECT MAX(`id`) FROM `nx_discord_role_panels`');
        $this->assertRedirect($response, '/admin/discord/role-panels/' . $id);
        self::assertSame([self::GAMER, self::NEWS], array_column($this->panels->roles($id), 'role_id'));
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_audit_log` WHERE `action` = 'discord.role_panel_created'"));
        self::assertSame(200, $this->get('/admin/discord/role-panels/' . $id)->status());

        // Discord unreachable: role ID inputs in the form, saving is refused (no unchecked roles).
        $this->discordHttp->on('GET', '/api/v10/guilds/\d+/roles', static fn (): Psr7Response => new Psr7Response(502, [], '{}'));
        $form = $this->get('/admin/discord/role-panels/' . $id);
        self::assertStringContainsString('name="roles[0][role_id]" value="' . self::GAMER . '"', $form->body());
        $this->post('/admin/discord/role-panels/' . $id, ['title' => 'Changed', 'channel_id' => self::BOT_CHANNEL, 'mode' => 'select', 'roles' => [['role_id' => self::GAMER, 'label' => 'Gamer']]]);
        self::assertSame('Roles', $this->panels->find($id)['title'] ?? null);
    }

    public function testInputValidation(): void
    {
        $invalid = [
            [[], 'buttons'],
            [[['role_id' => 'abc', 'label' => 'x']], 'buttons'],
            [[['role_id' => self::GAMER, 'label' => '']], 'buttons'],
            [[['role_id' => self::GAMER, 'label' => 'x', 'emoji' => 'not an emoji']], 'buttons'],
            [[['role_id' => self::GAMER, 'label' => 'x']], 'reactions'],
            [[['role_id' => self::GAMER, 'label' => 'x', 'emoji' => '🎮'], ['role_id' => self::NEWS, 'label' => 'y', 'emoji' => "🎮\u{FE0F}"]], 'reactions'],
        ];
        foreach ($invalid as $i => [$rows, $mode]) {
            try {
                $this->panels->save(null, ['title' => 'x', 'channel_id' => self::BOT_CHANNEL, 'mode' => $mode], $rows, null);
                self::fail('Case ' . $i . ' must be refused.');
            } catch (ValidationException $exception) {
                self::assertArrayHasKey('roles', $exception->errors(), 'Case ' . $i);
            }
        }
        self::assertSame(0, $this->rolesRequests(), 'Invalid input is refused before asking Discord.');
        self::assertTrue(RolePanelService::validEmoji('1️⃣'));
        self::assertTrue(RolePanelService::validEmoji('<a:party:' . self::NEWS_EMOJI . '>'));
        self::assertFalse(RolePanelService::validEmoji('<:bad name:1>'));
    }

    public function testButtonsToggleOnlyRolesOfThePanel(): void
    {
        $id = $this->panel([[self::GAMER, 'Gamer', '🎮'], [self::NEWS, 'News']]);
        $this->panels->publish($id, null);
        $this->deliverDiscordMessages();
        $message = $this->discordPosted[$this->panelMessageId($id)];
        self::assertSame(['rolepanel:' . $id . ':' . self::GAMER, 'rolepanel:' . $id . ':' . self::NEWS], array_column($message['components'][0]['components'], 'custom_id'));
        self::assertSame(['name' => '🎮'], $message['components'][0]['components'][0]['emoji']);
        self::assertStringContainsString('<@&' . self::GAMER . '>', $message['embeds'][0]['description']);
        self::assertSame(['parse' => []], $message['allowed_mentions'], 'Role mentions in the panel never ping.');

        $answer = $this->clickWithRoles('rolepanel:' . $id . ':' . self::GAMER, []);
        self::assertSame(64, $answer['data']['flags']);
        self::assertSame('Hinzugefügt: <@&' . self::GAMER . '>', $answer['data']['content']);
        self::assertSame(['PUT ' . self::GAMER], $this->roleChanges);
        $put = $this->discordHttp->requests('PUT', '/api/v10/guilds/\d+/members/' . self::BOT_MEMBER . '/roles/' . self::GAMER)[0];
        self::assertSame(rawurlencode('Role panel #' . $id . ' (self-service)'), $put->getHeaderLine('X-Audit-Log-Reason'));

        self::assertSame('Entfernt: <@&' . self::GAMER . '>', $this->clickWithRoles('rolepanel:' . $id . ':' . self::GAMER, [self::GAMER])['data']['content']);
        self::assertSame(['PUT ' . self::GAMER, 'DELETE ' . self::GAMER], $this->roleChanges);

        // A role ID that is not on this panel (forged custom_id) is refused – even a safe one.
        self::assertSame('Diese Rolle wird in diesem Panel nicht angeboten.', $this->clickWithRoles('rolepanel:' . $id . ':' . self::UNRELATED, [])['data']['content']);
        self::assertSame('Diese Rolle wird in diesem Panel nicht angeboten.', $this->clickWithRoles('rolepanel:' . $id . ':' . self::ADMINS, [])['data']['content']);
        self::assertSame('Dieses Rollen-Panel gibt es nicht mehr.', $this->clickWithRoles('rolepanel:999999:' . self::GAMER, [])['data']['content']);
        self::assertSame('Diese Aktion ist nicht verfügbar.', $this->clickWithRoles('rolepanel:' . $id . ':x', [])['data']['content']);
        self::assertCount(2, $this->roleChanges);

        // Clicks from another server never reach the panel.
        $foreign = $this->click('rolepanel:' . $id . ':' . self::GAMER, [], null, ['guild_id' => '999456789012345678']);
        self::assertSame('Dieser Bot funktioniert nur auf unserem Discord-Server.', $foreign['data']['content']);
        self::assertCount(2, $this->roleChanges);
    }

    public function testUniqueModeKeepsOneRoleOfThePanel(): void
    {
        $id = $this->panel([[self::GAMER, 'Gamer'], [self::NEWS, 'News']], ['unique_mode' => true]);
        $answer = $this->clickWithRoles('rolepanel:' . $id . ':' . self::GAMER, [self::NEWS, self::UNRELATED]);
        self::assertSame(['DELETE ' . self::NEWS, 'PUT ' . self::GAMER], $this->roleChanges, 'Other roles of the panel go, unrelated roles stay.');
        self::assertStringContainsString('Entfernt: <@&' . self::NEWS . '>', $answer['data']['content']);
    }

    public function testSelectMenuSetsTheRolesOfThePanel(): void
    {
        $id = $this->panel([[self::GAMER, 'Gamer', '🎮'], [self::NEWS, 'News', '<:news:' . self::NEWS_EMOJI . '>']], ['mode' => 'select', 'max_roles' => '1']);
        $this->panels->publish($id, null);
        $this->deliverDiscordMessages();
        $select = $this->discordPosted[$this->panelMessageId($id)]['components'][0]['components'][0];
        self::assertSame(['rolepanel:' . $id, 0, 1], [$select['custom_id'], $select['min_values'], $select['max_values']]);
        self::assertSame(['id' => self::NEWS_EMOJI, 'name' => 'news', 'animated' => false], $select['options'][1]['emoji']);

        $this->clickWithRoles('rolepanel:' . $id, [self::NEWS, self::UNRELATED], [self::GAMER]);
        self::assertSame(['DELETE ' . self::NEWS, 'PUT ' . self::GAMER], $this->roleChanges);

        $this->roleChanges = [];
        self::assertSame('Nichts geändert.', $this->clickWithRoles('rolepanel:' . $id, [self::GAMER], [self::GAMER])['data']['content']);
        self::assertStringContainsString('höchstens 1 Rollen', $this->clickWithRoles('rolepanel:' . $id, [], [self::GAMER, self::NEWS])['data']['content']);
        self::assertSame('Diese Rolle wird in diesem Panel nicht angeboten.', $this->clickWithRoles('rolepanel:' . $id, [], [self::ADMINS])['data']['content']);
        $this->clickWithRoles('rolepanel:' . $id, [self::GAMER, self::UNRELATED], []);
        self::assertSame(['DELETE ' . self::GAMER], $this->roleChanges, 'An empty selection removes only the panel roles.');
    }

    public function testRoleCheckIsCachedAndRecheckedForEveryRole(): void
    {
        $id = $this->panel([[self::GAMER, 'Gamer'], [self::NEWS, 'News']]);
        $checks = $this->rolesRequests();
        $this->clickWithRoles('rolepanel:' . $id . ':' . self::GAMER, []);
        $this->clickWithRoles('rolepanel:' . $id . ':' . self::NEWS, []);
        self::assertSame($checks, $this->rolesRequests(), 'Clicks use the cached check.');

        // Somebody gives the role "Manage Roles" in Discord: after the cache time, clicks are refused.
        $this->guildRoles[self::GAMER]['permissions'] = (string) (1 << 28);
        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 12:06:00'));
        $this->roleChanges = [];
        self::assertStringContainsString('kann diese Rolle im Moment nicht vergeben', $this->clickWithRoles('rolepanel:' . $id . ':' . self::GAMER, [])['data']['content']);
        self::assertStringContainsString('kann diese Rolle im Moment nicht vergeben', $this->clickWithRoles('rolepanel:' . $id . ':' . self::GAMER, [self::GAMER])['data']['content'], 'Not taken away either.');
        self::assertSame([], $this->roleChanges);
        self::assertSame($checks + 1, $this->rolesRequests());

        // A failed change (e.g. the bot's role was moved) forgets the cache, the next click checks again.
        $this->discordHttp->on('PUT', '/api/v10/guilds/\d+/members/\d+/roles/' . self::NEWS, static fn (): Psr7Response => new Psr7Response(403, [], '{"message":"Missing Permissions","code":50013}'));
        self::assertStringContainsString('konnten nicht geändert werden', $this->clickWithRoles('rolepanel:' . $id . ':' . self::NEWS, [])['data']['content']);
        $this->clickWithRoles('rolepanel:' . $id . ':' . self::NEWS, []);
        self::assertSame($checks + 2, $this->rolesRequests());
    }

    public function testRateLimitsPerMemberAndFromDiscord(): void
    {
        $this->app->container()->get(SettingsRepository::class)->set('discord.role_changes_per_minute', 2);
        $id = $this->panel([[self::GAMER, 'Gamer']]);
        $this->clickWithRoles('rolepanel:' . $id . ':' . self::GAMER, []);
        $this->clickWithRoles('rolepanel:' . $id . ':' . self::GAMER, [self::GAMER]);
        self::assertSame('Zu viele Rollenänderungen. Bitte warten Sie eine Minute.', $this->clickWithRoles('rolepanel:' . $id . ':' . self::GAMER, [])['data']['content']);
        self::assertCount(2, $this->roleChanges);

        // Discord's own rate limit: the change is queued and retried after the time Discord asks for.
        $this->app->container()->get(SettingsRepository::class)->set('discord.role_changes_per_minute', 10);
        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 12:02:00'));
        $this->discordHttp->on('PUT', '/api/v10/guilds/\d+/members/\d+/roles/\d+', static fn (): Psr7Response => new Psr7Response(429, [], '{"message":"You are being rate limited.","retry_after":2.5}'));
        self::assertStringContainsString('gleich aktualisiert', $this->clickWithRoles('rolepanel:' . $id . ':' . self::GAMER, [])['data']['content']);
        $job = $this->db->fetchOne('SELECT `payload`, `available_at` FROM `nx_jobs` WHERE `type` = ?', [RolePanelService::JOB]);
        self::assertSame('2026-12-07 12:02:03', $job['available_at'] ?? null);
        try {
            $this->runRoleJobs();
            self::fail('Still limited: retried later.');
        } catch (RetryLaterException $exception) {
            self::assertSame(3, $exception->delaySeconds);
        }
    }

    public function testReactionRolesThroughTheGateway(): void
    {
        $runner = $this->app->container()->get(GatewayRunner::class);
        self::assertSame(GatewaySession::INTENT_GUILD_MESSAGE_REACTIONS, $runner->intents() & GatewaySession::INTENT_GUILD_MESSAGE_REACTIONS);

        $id = $this->panel([[self::GAMER, 'Gamer', '🎮'], [self::NEWS, 'News', '<:news:' . self::NEWS_EMOJI . '>']], ['mode' => 'reactions', 'unique_mode' => true]);
        $this->panels->publish($id, null);
        self::assertSame(0, $this->countRoleJobsRunWithRetry(), 'The emojis wait until the message is posted.');
        $this->deliverDiscordMessages();
        self::assertSame(1, $this->runRoleJobs());
        $messageId = $this->panelMessageId($id);
        $reactions = array_map(static fn ($r): string => $r->getUri()->getPath(), $this->discordHttp->requests('PUT', '/api/v10/channels/\d+/messages/\d+/reactions/[^/]+/@me'));
        self::assertSame([
            '/api/v10/channels/' . self::BOT_CHANNEL . '/messages/' . $messageId . '/reactions/' . rawurlencode('🎮') . '/@me',
            '/api/v10/channels/' . self::BOT_CHANNEL . '/messages/' . $messageId . '/reactions/news%3A' . self::NEWS_EMOJI . '/@me',
        ], $reactions);
        self::assertSame([], $this->discordPosted[$messageId]['components'], 'No buttons in reaction mode.');

        $event = fn (string $type, array $emoji, array $extra = []): array => $extra + [
            'guild_id' => self::BOT_GUILD, 'channel_id' => self::BOT_CHANNEL, 'message_id' => $messageId, 'user_id' => self::BOT_MEMBER,
            'emoji' => $emoji, 'member' => ['user' => ['id' => self::BOT_MEMBER, 'username' => 'ada'], 'roles' => [self::NEWS]],
        ];

        $runner->dispatch('MESSAGE_REACTION_ADD', $event('add', ['id' => null, 'name' => "🎮\u{FE0F}"]));
        $this->runRoleJobs();
        self::assertSame(['DELETE ' . self::NEWS, 'PUT ' . self::GAMER], $this->roleChanges, 'Unique mode: the other panel role goes.');

        $this->roleChanges = [];
        $runner->dispatch('MESSAGE_REACTION_REMOVE', ['guild_id' => self::BOT_GUILD, 'channel_id' => self::BOT_CHANNEL, 'message_id' => $messageId, 'user_id' => self::BOT_MEMBER, 'emoji' => ['id' => self::NEWS_EMOJI, 'name' => 'news']]);
        $this->runRoleJobs();
        self::assertSame(['DELETE ' . self::NEWS], $this->roleChanges);

        // Ignored: bots, the bot itself, other servers, other messages.
        $this->roleChanges = [];
        $runner->dispatch('MESSAGE_REACTION_ADD', $event('add', ['id' => null, 'name' => '🎮'], ['member' => ['user' => ['id' => self::BOT_MEMBER, 'bot' => true], 'roles' => []]]));
        $runner->dispatch('MESSAGE_REACTION_REMOVE', ['guild_id' => self::BOT_GUILD, 'channel_id' => self::BOT_CHANNEL, 'message_id' => $messageId, 'user_id' => self::BOT_USER, 'emoji' => ['id' => null, 'name' => '🎮']]);
        $runner->dispatch('MESSAGE_REACTION_ADD', $event('add', ['id' => null, 'name' => '🎮'], ['guild_id' => '999456789012345678']));
        $runner->dispatch('MESSAGE_REACTION_ADD', $event('add', ['id' => null, 'name' => '🎮'], ['message_id' => '733456789012340001']));
        self::assertSame(0, $this->runRoleJobs());
        self::assertSame([], $this->roleChanges);

        // An emoji that is not on the panel is taken off again; no role changes.
        $runner->dispatch('MESSAGE_REACTION_ADD', $event('add', ['id' => null, 'name' => '🍕']));
        self::assertSame(1, $this->runRoleJobs());
        self::assertSame([], $this->roleChanges);
        self::assertCount(1, $this->discordHttp->requests('DELETE', '/api/v10/channels/' . self::BOT_CHANNEL . '/messages/' . $messageId . '/reactions/' . rawurlencode('🍕') . '/' . self::BOT_MEMBER));

        // A role that became unsafe is not handed out by the queued job either.
        $this->guildRoles[self::GAMER]['permissions'] = '8';
        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 12:10:00'));
        $runner->dispatch('MESSAGE_REACTION_ADD', $event('add', ['id' => null, 'name' => '🎮']));
        $this->runRoleJobs();
        self::assertSame(['DELETE ' . self::NEWS], $this->roleChanges, 'Only the safe role is touched.');
    }

    public function testDeletingAPanelRemovesItsMessage(): void
    {
        $id = $this->panel([[self::GAMER, 'Gamer']]);
        $this->actingAs($this->createUser(Role::ADMIN));
        $this->assertRedirect($this->post('/admin/discord/role-panels/' . $id . '/publish'), '/admin/discord/role-panels/' . $id);
        $this->deliverDiscordMessages();
        $messageId = $this->panelMessageId($id);
        self::assertArrayHasKey($messageId, $this->discordPosted);
        self::assertStringContainsString('gepostet', $this->get('/admin/discord/role-panels')->body());

        // Changing a posted panel updates the message in place.
        $this->post('/admin/discord/role-panels/' . $id, ['title' => 'Renamed', 'channel_id' => self::BOT_CHANNEL, 'mode' => 'buttons', 'roles' => [['role_id' => self::GAMER, 'label' => 'Gamer'], ['role_id' => self::NEWS, 'label' => 'News']]]);
        $this->deliverDiscordMessages();
        self::assertSame('Renamed', $this->discordPosted[$messageId]['embeds'][0]['title']);
        self::assertCount(2, $this->discordPosted[$messageId]['components'][0]['components']);

        $this->assertRedirect($this->post('/admin/discord/role-panels/' . $id . '/delete'), '/admin/discord/role-panels');
        $this->deliverDiscordMessages();
        self::assertArrayNotHasKey($messageId, $this->discordPosted);
        self::assertNull($this->panels->find($id));
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_discord_role_panel_roles` WHERE `panel_id` = ?', [$id]));
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_audit_log` WHERE `action` = 'discord.role_panel_deleted'"));
    }

    /** Runs the pending role jobs; a job that asks to be retried later counts as not run. */
    private function countRoleJobsRunWithRetry(): int
    {
        try {
            return $this->runRoleJobs();
        } catch (RetryLaterException) {
            // Put it back like the worker does.
            $this->panels->publish((int) $this->db->fetchValue('SELECT MAX(`id`) FROM `nx_discord_role_panels`'), null);

            return 0;
        }
    }
}
