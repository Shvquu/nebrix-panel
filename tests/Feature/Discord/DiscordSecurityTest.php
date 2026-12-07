<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Discord;

use DateTimeImmutable;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Nebrix\Auth\Role;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\DiscordMessenger;
use Nebrix\Discord\Roles\RoleGuard;
use Nebrix\Discord\Tickets\TicketSync;
use Nebrix\Discord\Tickets\TicketThreads;
use Nebrix\Repository\UserRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Support\TicketRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\DiscordBotFixtures;

/**
 * Regression tests for the security review of the Discord bot: who may
 * change the bot credentials, staff conditions from Discord, reserved
 * roles, message delivery after removal and temporary failures, ticket
 * threads of unlinked accounts.
 */
final class DiscordSecurityTest extends FeatureTestCase
{
    use DiscordBotFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 12:00:00'));
        $this->setUpDiscordBot();
    }

    private function staffRole(string $slug, array $permissions): string
    {
        $roleId = $this->db->insert('nx_roles', ['slug' => $slug, 'name' => $slug, 'is_staff' => 1, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        foreach ($permissions as $permission) {
            $this->db->insert('nx_role_permissions', ['role_id' => $roleId, 'permission' => $permission]);
        }

        return $slug;
    }

    public function testDiscordManagersCannotChangeTheBotCredentials(): void
    {
        $this->actingAs($this->createUser($this->staffRole('discord-manager', ['admin.access', 'discord.manage'])));

        $page = $this->get('/admin/settings/discord');
        self::assertSame(200, $page->status());
        self::assertStringNotContainsString('discord__public_key', $page->body());
        self::assertStringNotContainsString('discord__bot_token', $page->body());
        self::assertStringContainsString('discord__giveaways_enabled', $page->body(), 'The feature settings stay available.');

        $key = $this->app->container()->get(SettingsRepository::class)->string('discord.public_key');
        self::assertSame(403, $this->post('/admin/settings/discord', ['group' => 'discord_bot', 'discord_bot__public_key' => str_repeat('a', 64), 'discord__public_key' => str_repeat('a', 64)])->status());
        self::assertSame(403, $this->post('/admin/settings/discord', ['group' => 'discord', 'discord__guild_id' => '999456789012345678'])->status());
        self::assertSame(403, $this->post('/admin/settings/discord', ['group' => 'discord_tickets', 'discord__tickets_staff_role' => '999456789012345678'])->status(), 'The ticket support role needs tickets.manage.');
        $this->app->container()->get(SettingsRepository::class)->flush();
        self::assertSame($key, $this->app->container()->get(SettingsRepository::class)->string('discord.public_key'));
    }

    public function testStaffActionsFromDiscordNeedAdminAccessAndTheSecondFactor(): void
    {
        $context = $this->app->container()->get(BotContext::class);
        $users = $this->app->container()->get(UserRepository::class);

        $noAccess = $this->createUser($this->staffRole('no-admin-access', ['tickets.reply', 'discord.manage']));
        self::assertFalse($context->isStaffWith($noAccess, 'tickets.reply'), 'admin.access is required like in the admin area.');

        $admin = $this->createUser(Role::ADMIN);
        self::assertTrue($context->isStaffWith($admin, 'discord.manage'));
        $this->app->container()->get(SettingsRepository::class)->set('auth.staff_require_2fa', true);
        self::assertFalse($context->isStaffWith($admin, 'discord.manage'), 'Without the second factor, as in the admin area.');
        $this->db->update('nx_users', ['two_factor_enabled_at' => '2026-01-01 00:00:00'], ['id' => $admin->id]);
        $withTwoFactor = $users->find($admin->id);
        self::assertNotNull($withTwoFactor);
        self::assertTrue($context->isStaffWith($withTwoFactor, 'discord.manage'));

        $customer = $this->createUser(Role::CUSTOMER);
        self::assertFalse($context->isStaffWith($customer, 'discord.manage'));
    }

    public function testRolesUsedByThePanelAndThreadManagersCannotBeHandedOut(): void
    {
        $guild = '/api/v10/guilds/' . self::BOT_GUILD;
        $this->app->container()->get(SettingsRepository::class)->set('discord.tickets_staff_role', '343456789012345678');
        $this->discordHttp
            ->on('GET', '/api/v10/users/@me', ['id' => '413456789012345678', 'username' => 'Bot', 'bot' => true])
            ->on('GET', $guild . '/members/413456789012345678', ['user' => ['id' => '413456789012345678'], 'roles' => ['313456789012345678']])
            ->on('GET', $guild . '/roles', [
                ['id' => self::BOT_GUILD, 'name' => '@everyone', 'position' => 0, 'permissions' => '0'],
                ['id' => '313456789012345678', 'name' => 'Bot', 'position' => 10, 'permissions' => '268435456'],
                ['id' => '323456789012345678', 'name' => 'Gamer', 'position' => 2, 'permissions' => '0'],
                ['id' => '333456789012345678', 'name' => 'Thread mod', 'position' => 3, 'permissions' => (string) (1 << 34)],
                ['id' => '343456789012345678', 'name' => 'Support', 'position' => 4, 'permissions' => '0'],
            ]);

        $problems = $this->app->container()->get(RoleGuard::class)->problems(['323456789012345678', '333456789012345678', '343456789012345678']);
        self::assertSame(['333456789012345678' => 'dangerous', '343456789012345678' => 'reserved'], $problems);
    }

    public function testRemovedMessagesArePostedAgainWithTheSameContent(): void
    {
        $messenger = $this->app->container()->get(DiscordMessenger::class);
        $messenger->publish('test', 'panel', self::BOT_CHANNEL, ['content' => 'Panel']);
        $this->deliverDiscordMessages();
        $messenger->remove('test', 'panel');
        $this->deliverDiscordMessages();
        self::assertSame([], $this->discordPosted);

        $messenger->publish('test', 'panel', self::BOT_CHANNEL, ['content' => 'Panel']);
        $this->deliverDiscordMessages();
        self::assertCount(1, $this->discordPosted);
        self::assertSame('sent', $messenger->row('test', 'panel', self::BOT_CHANNEL)['status'] ?? null);
    }

    public function testDeliveriesThatFailedTemporarilyAreQueuedAgain(): void
    {
        $messenger = $this->app->container()->get(DiscordMessenger::class);
        $down = true;
        $this->discordHttp->on('POST', '/api/v10/channels/743456789012340000/messages', static function () use (&$down): Psr7Response {
            return $down ? new Psr7Response(502, [], '{"message":"Bad gateway"}') : new Psr7Response(200, [], '{"id":"753456789012340000"}');
        });
        $id = $messenger->publish('test', 'flaky', '743456789012340000', ['content' => 'x']);
        $revision = (int) $this->db->fetchValue('SELECT `revision` FROM `nx_discord_messages` WHERE `id` = ?', [$id]);

        // An outdated job does not touch a newer revision.
        $messenger->deliveryFailed($id, $revision - 1, 'old');
        self::assertSame('pending', $this->db->fetchValue('SELECT `status` FROM `nx_discord_messages` WHERE `id` = ?', [$id]));
        // The last attempt failed: failed, and queued again later.
        $messenger->deliveryFailed($id, $revision, 'Discord API error 502: Bad gateway');
        self::assertSame('failed', $this->db->fetchValue('SELECT `status` FROM `nx_discord_messages` WHERE `id` = ?', [$id]));
        $this->db->run('DELETE FROM `nx_jobs`');
        self::assertSame(0, $messenger->retryFailed(), 'Not right away.');

        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 12:20:00'));
        self::assertSame(1, $messenger->retryFailed());
        $down = false;
        $this->deliverDiscordMessages();
        self::assertSame('753456789012340000', $this->db->fetchValue('SELECT `message_id` FROM `nx_discord_messages` WHERE `id` = ?', [$id]));

        // Refusals (4xx) are never retried automatically.
        $this->discordHttp->on('POST', '/api/v10/channels/763456789012340000/messages', static fn (): Psr7Response => new Psr7Response(403, [], '{"message":"Missing Access"}'));
        $refused = $messenger->publish('test', 'refused', '763456789012340000', ['content' => 'x']);
        try {
            $messenger->deliver($refused);
        } catch (\Throwable) {
        }
        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 13:00:00'));
        self::assertSame(0, $messenger->retryFailed());
    }

    public function testThreadsOfUnlinkedAccountsStopAndTheMemberIsRemoved(): void
    {
        $settings = $this->app->container()->get(SettingsRepository::class);
        foreach (['system.tickets_enabled' => true, 'discord.tickets_enabled' => true, 'discord.tickets_panel_channel' => self::BOT_CHANNEL] as $key => $value) {
            $settings->set($key, $value);
        }
        $customer = $this->createUser(Role::CUSTOMER);
        $this->linkDiscord($customer);
        $ticketId = $this->app->container()->get(TicketRepository::class)->create($customer->id, 'Hilfe', 'Bitte helfen', null, 'normal', 'discord');
        $thread = '773456789012345678';
        $this->db->insert('nx_discord_ticket_threads', ['ticket_id' => $ticketId, 'thread_id' => $thread, 'channel_id' => self::BOT_CHANNEL, 'discord_user_id' => self::BOT_MEMBER, 'status' => 'open', 'synced_message_id' => 999999, 'created_at' => '2026-12-07 11:00:00']);
        $this->discordHttp->on('DELETE', '/api/v10/channels/' . $thread . '/thread-members/' . self::BOT_MEMBER, static fn (): Psr7Response => new Psr7Response(204));

        $threads = $this->app->container()->get(TicketThreads::class);
        self::assertSame([], $threads->withUnlinkedMember());

        // The customer unlinks the (stolen) Discord account.
        $this->db->run('DELETE FROM `nx_discord_links` WHERE `user_id` = ?', [$customer->id]);
        self::assertSame([$ticketId], $threads->withUnlinkedMember());

        $this->app->container()->get(TicketRepository::class)->addMessage($ticketId, $this->createUser(Role::ADMIN)->id, true, 'Ihr neues Passwort ist …');
        $this->app->container()->get(TicketSync::class)->sync($ticketId);
        $this->deliverDiscordMessages();

        self::assertCount(1, $this->discordHttp->requests('DELETE', '/api/v10/channels/' . $thread . '/thread-members/\d+'));
        self::assertSame([], array_filter($this->discordPosted, static fn (array $m): bool => $m['channel'] === $thread), 'Nothing is copied into the thread any more.');
        self::assertSame('unlinked', $this->db->fetchValue('SELECT `status` FROM `nx_discord_ticket_threads` WHERE `ticket_id` = ?', [$ticketId]));
        self::assertSame([], $threads->withUnlinkedMember());
    }
}
