<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Discord;

use DateTimeImmutable;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Nebrix\Auth\Role;
use Nebrix\Discord\Bot\BotTokenStatus;
use Nebrix\Discord\Bot\DiscordMessenger;
use Nebrix\Discord\DiscordService;
use Nebrix\Discord\DiscordSyncJob;
use Nebrix\Queue\PermanentJobFailure;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\DiscordBotFixtures;

/**
 * A bot token that Discord refuses (401) pauses role syncs and messages
 * instead of retrying them every 30 minutes (log from a Plesk installation:
 * "Job failed … discord.sync … 401: Unauthorized" five times per job, all day).
 */
final class DiscordTokenRefusedTest extends FeatureTestCase
{
    use DiscordBotFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 12:00:00'));
        $this->setUpDiscordBot();
        $settings = $this->app->container()->get(SettingsRepository::class);
        $settings->set('discord.role_linked', '553456789012345678');
        $this->discordHttp->on('GET', '/api/v10/guilds/' . self::BOT_GUILD . '/members/\d+', static fn (): Psr7Response => new Psr7Response(401, [], '{"message":"401: Unauthorized","code":0}'));
    }

    public function testARefusedTokenPausesRoleSyncAndMessagesUntilItIsReplaced(): void
    {
        $customer = $this->createUser(Role::CUSTOMER);
        $this->linkDiscord($customer);
        $service = $this->app->container()->get(DiscordService::class);
        $status = $this->app->container()->get(BotTokenStatus::class);
        $messenger = $this->app->container()->get(DiscordMessenger::class);
        self::assertTrue($service->canManageServer());

        try {
            $this->app->container()->get(DiscordSyncJob::class)->handle(['user_id' => $customer->id]);
            self::fail('A refused token is not retried.');
        } catch (PermanentJobFailure $failure) {
            self::assertStringContainsString('401', $failure->getMessage());
        }
        self::assertTrue($status->isRefused());
        self::assertFalse($service->canManageServer());
        $this->db->run('DELETE FROM `nx_jobs`');
        self::assertSame(0, $service->syncAll(), 'No new sync jobs every 30 minutes.');
        $service->queueSync($customer->id);
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_jobs`'));

        // Messages wait without calling Discord.
        $id = $messenger->publish('test', 'paused', self::BOT_CHANNEL, ['content' => 'Hallo']);
        $this->deliverDiscordMessages();
        self::assertSame([], $this->discordPosted);
        self::assertSame('failed', $this->db->fetchValue('SELECT `status` FROM `nx_discord_messages` WHERE `id` = ?', [$id]));
        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 12:30:00'));
        self::assertSame(0, $messenger->retryFailed());

        // Admin → Discord shows it.
        $this->actingAs($this->createUser(Role::ADMIN));
        self::assertStringContainsString('Discord refuses the bot token.', $this->get('/admin/discord')->body());

        // A new token: everything continues, the waiting message is delivered.
        $this->app->container()->get(SettingsRepository::class)->set('discord.bot_token', 'new-bot-token');
        self::assertFalse($status->isRefused());
        self::assertTrue($service->canManageServer());
        self::assertSame(1, $messenger->retryFailed());
        $this->deliverDiscordMessages();
        self::assertCount(1, $this->discordPosted);
        self::assertStringNotContainsString('Discord refuses the bot token.', $this->get('/admin/discord')->body());
    }

    public function testTheCheckInTheAdminAreaClearsARefusal(): void
    {
        $status = $this->app->container()->get(BotTokenStatus::class);
        $status->refused('role sync');
        self::assertTrue($status->isRefused());
        $this->actingAs($this->createUser(Role::ADMIN));

        $this->discordHttp->on('GET', '/api/v10/users/@me', static fn (): Psr7Response => new Psr7Response(401, [], '{"message":"401: Unauthorized"}'));
        self::assertSame(302, $this->post('/admin/discord/token-check')->status());
        self::assertTrue($status->isRefused());

        $this->discordHttp->on('GET', '/api/v10/users/@me', static fn (): Psr7Response => new Psr7Response(200, [], '{"id":"413456789012345678","username":"Bot","bot":true}'));
        $this->post('/admin/discord/token-check');
        self::assertFalse($status->isRefused());
    }

    public function testOtherRefusalsAreNotedAtTheLinkAndNotRetried(): void
    {
        $customer = $this->createUser(Role::CUSTOMER);
        $this->linkDiscord($customer);
        $this->discordHttp->on('GET', '/api/v10/guilds/' . self::BOT_GUILD . '/members/\d+', static fn (): Psr7Response => new Psr7Response(200, [], '{"roles":[]}'));
        $this->discordHttp->on('PUT', '/api/v10/guilds/' . self::BOT_GUILD . '/members/\d+/roles/\d+', static fn (): Psr7Response => new Psr7Response(403, [], '{"message":"Missing Permissions","code":50013}'));

        try {
            $this->app->container()->get(DiscordSyncJob::class)->handle(['user_id' => $customer->id]);
            self::fail('Missing permissions are not retried.');
        } catch (PermanentJobFailure) {
        }
        self::assertStringContainsString('Missing Permissions', (string) $this->db->fetchValue('SELECT `sync_error` FROM `nx_discord_links` WHERE `user_id` = ?', [$customer->id]));
        self::assertFalse($this->app->container()->get(BotTokenStatus::class)->isRefused(), 'Only 401 means the token.');
    }
}
