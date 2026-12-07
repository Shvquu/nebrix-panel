<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Discord;

use DateTimeImmutable;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Nebrix\Auth\Role;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\BotState;
use Nebrix\Discord\Bot\CommandRegistrar;
use Nebrix\Discord\Bot\DiscordMessenger;
use Nebrix\Discord\Bot\InteractionVerifier;
use Nebrix\Provisioning\RetryLaterException;
use Nebrix\Queue\PermanentJobFailure;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\DiscordBotFixtures;

/**
 * Discord bot foundation: signed interactions endpoint, customer commands,
 * command registration, queued channel messages and the admin page – all
 * against a fake Discord API.
 */
final class DiscordBotTest extends FeatureTestCase
{
    use DiscordBotFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 12:00:00'));
        $this->setUpDiscordBot();
    }

    public function testPingIsAnsweredOnlyWithAValidFreshSignature(): void
    {
        self::assertSame(['type' => 1], $this->decodeInteraction($this->interact(['type' => 1])));

        // Discord probes the endpoint with forged signatures: 401.
        $body = (string) json_encode(['id' => '823456789012349999', 'type' => 1]);
        $time = (string) $this->clock()->now()->getTimestamp();
        self::assertSame(401, $this->postRaw('/discord/interactions', $body, ['X-Signature-Ed25519' => str_repeat('ab', 64), 'X-Signature-Timestamp' => $time])->status());
        self::assertSame(401, $this->postRaw('/discord/interactions', $body)->status());

        // A captured request is useless later: too old and answered once.
        self::assertSame(401, $this->interact(['type' => 1], $this->clock()->now()->getTimestamp() - 301)->status());
        $command = ['type' => 2, 'id' => '823456789012340001', 'data' => ['name' => 'help']];
        self::assertSame(200, $this->interact($command)->status());
        self::assertSame(409, $this->interact($command)->status(), 'A command is answered once.');
    }

    public function testVerifierRejectsTamperingAndBadInput(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $public = bin2hex(sodium_crypto_sign_publickey($pair));
        $signature = bin2hex(sodium_crypto_sign_detached('1000{"a":1}', sodium_crypto_sign_secretkey($pair)));

        self::assertTrue(InteractionVerifier::verify($public, $signature, '1000', '{"a":1}', 1000));
        self::assertFalse(InteractionVerifier::verify($public, $signature, '1000', '{"a":2}', 1000), 'changed body');
        self::assertFalse(InteractionVerifier::verify($public, $signature, '1001', '{"a":1}', 1001), 'changed timestamp');
        self::assertFalse(InteractionVerifier::verify($public, $signature, '1000', '{"a":1}', 1400), 'too old');
        self::assertFalse(InteractionVerifier::verify('zz', $signature, '1000', '{"a":1}', 1000), 'invalid key');
        self::assertFalse(InteractionVerifier::verify($public, 'abc', '1000', '{"a":1}', 1000), 'invalid signature');
        self::assertFalse(InteractionVerifier::verify($public, null, null, '{"a":1}', 1000), 'missing headers');
    }

    public function testTheDeveloperPortalCheckWorksBeforeTheCommandsAreSwitchedOn(): void
    {
        $settings = $this->app->container()->get(SettingsRepository::class);
        $settings->set('discord.commands_enabled', false);

        // Discord sends a signed PING and a forged request when the URL is saved.
        self::assertSame(['type' => 1], $this->decodeInteraction($this->interact(['type' => 1, 'id' => '823456789012349990'])));
        self::assertSame(['type' => 1], $this->decodeInteraction($this->interact(['type' => 1, 'id' => '823456789012349990'])), 'The check may be repeated.');
        $body = (string) json_encode(['id' => '823456789012349999', 'type' => 1]);
        // Forged requests are always refused with 401 – also after many of them (no 429 instead).
        for ($i = 0; $i < 40; $i++) {
            self::assertSame(401, $this->postRaw('/discord/interactions', $body, ['X-Signature-Ed25519' => str_repeat('ab', 64), 'X-Signature-Timestamp' => (string) $this->clock()->now()->getTimestamp()])->status());
        }
        self::assertSame(['type' => 1], $this->decodeInteraction($this->interact(['type' => 1])), 'Valid requests still pass.');

        // Commands are answered with a hint while switched off.
        $answer = $this->decodeInteraction($this->interact(['type' => 2, 'data' => ['name' => 'account']]));
        self::assertSame('Die Bot-Befehle sind derzeit ausgeschaltet.', $answer['data']['content'] ?? null);

        // The admin page shows what arrived.
        $this->actingAs($this->createUser(Role::ADMIN));
        $page = $this->get('/admin/discord')->body();
        self::assertStringContainsString('signature does not match the public key', $page);
        self::assertStringNotContainsString('none yet', $page);

        // Without a public key the endpoint does not exist.
        $settings->set('discord.public_key', '');
        self::assertSame(404, $this->interact(['type' => 1])->status());
    }

    public function testTheEndpointStaysReachableInMaintenanceMode(): void
    {
        $this->app->container()->get(SettingsRepository::class)->set('system.maintenance_mode', true);
        self::assertSame(['type' => 1], $this->decodeInteraction($this->interact(['type' => 1])));
        $answer = $this->decodeInteraction($this->interact(['type' => 2, 'data' => ['name' => 'account']]));
        self::assertStringContainsString('Wartungsmodus', (string) ($answer['data']['content'] ?? ''));
    }

    public function testInteractionsFromOtherServersAndDirectMessagesAreRefused(): void
    {
        $answer = $this->slash('account', [], ['guild_id' => '999456789012345678']);
        self::assertSame(64, $answer['data']['flags']);
        self::assertSame('Dieser Bot funktioniert nur auf unserem Discord-Server.', $answer['data']['content']);

        $direct = $this->decodeInteraction($this->interact(['type' => 2, 'data' => ['name' => 'account'], 'guild_id' => null, 'member' => null, 'user' => ['id' => self::BOT_MEMBER]]));
        self::assertSame('Dieser Bot funktioniert nur auf unserem Discord-Server.', $direct['data']['content']);
    }

    public function testUnlinkedMembersAreSentToTheAccountLink(): void
    {
        $answer = $this->slash('account');
        self::assertSame(4, $answer['type']);
        self::assertSame(64, $answer['data']['flags'], 'Only the member sees the answer.');
        self::assertStringContainsString('noch nicht mit einem Kundenkonto verknüpft', $answer['data']['content']);
        self::assertStringContainsString('<http://localhost/account/communication>', $answer['data']['content']);
        self::assertSame(['parse' => []], $answer['data']['allowed_mentions']);

        $english = $this->slash('link', [], ['locale' => 'en-US']);
        self::assertStringContainsString('Sign in to the customer area', $english['data']['content']);
    }

    public function testLinkedCustomerSeesOnlyTheirOwnAccount(): void
    {
        $customer = $this->createUser(Role::CUSTOMER);
        $this->linkDiscord($customer);
        $other = $this->createUser(Role::CUSTOMER);
        $services = $this->app->container()->get(ServiceRepository::class);
        foreach ([[$customer->id, 'web **bold** @everyone', Service::STATUS_ACTIVE], [$customer->id, 'db', Service::STATUS_SUSPENDED], [$other->id, 'secret-of-other', Service::STATUS_ACTIVE]] as [$owner, $name, $status]) {
            $services->create([
                'user_id' => $owner, 'category' => 'lxc', 'name' => $name, 'status' => $status, 'billing_cycle' => 'monthly',
                'recurring_amount' => 500, 'tax_rate_bp' => 1900, 'currency' => 'EUR', 'config' => [], 'next_due_at' => '2026-12-20 00:00:00',
            ]);
        }

        $account = self::answerText($this->slash('account'));
        self::assertStringContainsString('Ihr Kundenkonto', $account);
        self::assertStringContainsString('Aktive Dienste: 1 · 1 gesperrt', $account);

        $list = self::answerText($this->slash('services'));
        self::assertStringContainsString('web \*\*bold\*\* @everyone', $list, 'Names are escaped Markdown.');
        self::assertStringNotContainsString('secret-of-other', $list);
        self::assertStringContainsString('<t:' . (new DateTimeImmutable('2026-12-20 00:00:00', new \DateTimeZone('UTC')))->getTimestamp() . ':d>', $list);

        self::assertStringContainsString('Alle Rechnungen sind bezahlt.', self::answerText($this->slash('invoices')));

        self::assertStringContainsString('ist mit Ihrem Kundenkonto verknüpft', self::answerText($this->slash('link')));

        // A blocked account is treated as not linked.
        $this->db->update('nx_users', ['status' => 'suspended'], ['id' => $customer->id]);
        self::assertStringContainsString('noch nicht mit einem Kundenkonto verknüpft', self::answerText($this->slash('account')));
    }

    public function testHelpListsTheCommandsAndUnknownCommandsFailSoftly(): void
    {
        $help = self::answerText($this->slash('help'));
        self::assertStringContainsString('`/konto`', $help);
        self::assertStringContainsString('`/rechnungen`', $help);

        self::assertSame('Dieser Befehl ist nicht verfügbar.', $this->slash('does-not-exist')['data']['content']);
        self::assertSame('Diese Aktion ist nicht verfügbar.', $this->click('unknown:1')['data']['content']);
    }

    public function testCommandsAreRegisteredOnTheGuild(): void
    {
        $this->discordHttp->on('PUT', '/api/v10/applications/' . self::BOT_APP . '/guilds/' . self::BOT_GUILD . '/commands', static fn ($request): Psr7Response => new Psr7Response(200, [], (string) $request->getBody()));

        $names = $this->app->container()->get(CommandRegistrar::class)->register();
        self::assertContains('account', $names);
        self::assertContains('help', $names);
        $sent = json_decode((string) $this->discordHttp->requests('PUT', '/api/v10/applications/\d+/guilds/\d+/commands')[0]->getBody(), true);
        self::assertIsArray($sent);
        foreach ($sent as $command) {
            self::assertFalse($command['dm_permission'], 'Commands are only offered on the server.');
            self::assertMatchesRegularExpression('/^[a-z0-9_-]{1,32}$/', $command['name']);
            self::assertLessThanOrEqual(100, mb_strlen($command['description']));
        }
        self::assertNotNull($this->app->container()->get(BotState::class)->get('commands.registered'));
    }

    public function testMessagesArePostedEditedRepostedAndDeletedThroughTheQueue(): void
    {
        $messenger = $this->app->container()->get(DiscordMessenger::class);
        $id = $messenger->publish('test', 'one', self::BOT_CHANNEL, ['content' => 'Hello @everyone', 'allowed_mentions' => ['parse' => ['everyone'], 'roles' => ['123', '323456789012345678']]]);
        $this->deliverDiscordMessages();
        $row = $messenger->row('test', 'one', self::BOT_CHANNEL);
        self::assertNotNull($row);
        self::assertSame('sent', $row['status']);
        $messageId = (string) $row['message_id'];
        self::assertSame(['parse' => [], 'roles' => ['323456789012345678']], $this->discordPosted[$messageId]['allowed_mentions'], 'No mass mentions, only valid listed roles.');

        // Unchanged content: nothing is queued.
        self::assertSame($id, $messenger->publish('test', 'one', self::BOT_CHANNEL, ['content' => 'Hello @everyone', 'allowed_mentions' => ['parse' => ['everyone'], 'roles' => ['123', '323456789012345678']]]));
        self::assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_jobs` WHERE `type` = ? AND `status` = 'pending'", [DiscordMessenger::JOB]));

        // A change edits the message in place.
        $messenger->publish('test', 'one', self::BOT_CHANNEL, ['content' => 'Updated']);
        $this->deliverDiscordMessages();
        self::assertSame('Updated', $this->discordPosted[$messageId]['content']);
        self::assertCount(1, $this->discordHttp->requests('POST', '/api/v10/channels/\d+/messages'));

        // Deleted by hand in Discord: the next change posts it again.
        unset($this->discordPosted[$messageId]);
        $messenger->publish('test', 'one', self::BOT_CHANNEL, ['content' => 'Again']);
        $this->deliverDiscordMessages();
        $row = $messenger->row('test', 'one', self::BOT_CHANNEL);
        self::assertNotNull($row);
        self::assertNotSame($messageId, $row['message_id']);
        self::assertSame('Again', $this->discordPosted[(string) $row['message_id']]['content']);
        self::assertSame($row, $messenger->byMessageId((string) $row['message_id']));

        $messenger->remove('test', 'one');
        $this->deliverDiscordMessages();
        self::assertSame([], $this->discordPosted);
        self::assertSame('deleted', $messenger->row('test', 'one', self::BOT_CHANNEL)['status'] ?? null);
        self::assertNull($messenger->byMessageId((string) $row['message_id']));
    }

    public function testDeliveryWaitsOnRateLimitsAndStopsOnRefusals(): void
    {
        $messenger = $this->app->container()->get(DiscordMessenger::class);
        $this->discordHttp->on('POST', '/api/v10/channels/723456789012340000/messages', static fn (): Psr7Response => new Psr7Response(429, [], '{"message":"You are being rate limited.","retry_after":3.2}'));
        $this->discordHttp->on('POST', '/api/v10/channels/733456789012340000/messages', static fn (): Psr7Response => new Psr7Response(403, [], '{"message":"Missing Access","code":50001}'));

        $limited = $messenger->publish('test', 'limited', '723456789012340000', ['content' => 'x']);
        try {
            $messenger->deliver($limited);
            self::fail('A rate limit is retried later.');
        } catch (RetryLaterException $exception) {
            self::assertSame(4, $exception->delaySeconds);
        }
        self::assertSame('pending', $this->db->fetchValue('SELECT `status` FROM `nx_discord_messages` WHERE `id` = ?', [$limited]));

        $refused = $messenger->publish('test', 'refused', '733456789012340000', ['content' => 'x']);
        try {
            $messenger->deliver($refused);
            self::fail('Missing access is not retried.');
        } catch (PermanentJobFailure) {
        }
        $row = $this->db->fetchOne('SELECT `status`, `last_error` FROM `nx_discord_messages` WHERE `id` = ?', [$refused]);
        self::assertSame('failed', $row['status'] ?? null);
        self::assertStringContainsString('Missing Access', (string) ($row['last_error'] ?? ''));

        $this->expectException(\Nebrix\Integration\IntegrationException::class);
        $messenger->publish('test', 'bad', 'not-a-channel', ['content' => 'x']);
    }

    public function testEscapeNeutralisesMarkdownAndMentions(): void
    {
        self::assertSame('\*\*a\*\* \_b\_ \`c\` \<@123\> \[x\]\(y\)', BotContext::escape('**a** _b_ `c` <@123> [x](y)'));
        self::assertSame("\\# Title\n\\> quote\n\\- item", BotContext::escape("# Title\n> quote\n- item"));
    }

    public function testAdminPageNeedsTheDiscordPermission(): void
    {
        $this->actingAs($this->createUser(Role::CUSTOMER));
        self::assertNotSame(200, $this->get('/admin/discord')->status());

        $this->actingAs($this->createUser(Role::ADMIN));
        $page = $this->get('/admin/discord');
        self::assertSame(200, $page->status());
        self::assertStringContainsString('http://localhost/discord/interactions', $page->body());
        self::assertStringContainsString('Discord bot', $page->body());
        self::assertStringContainsString('scope=bot%20applications.commands', $page->body());
        self::assertStringContainsString('bin/nebrix discord:gateway --max-time=3600', $page->body(), 'The scheduled task for Plesk.');
        self::assertStringNotContainsString('no worker has been connected', $page->body());
        $this->app->container()->get(SettingsRepository::class)->set('discord.gateway_enabled', true);
        self::assertStringContainsString('no worker has been connected', $this->get('/admin/discord')->body(), 'Switched on, but no worker runs.');
        $this->app->container()->get(\Nebrix\Discord\Bot\BotState::class)->set('gateway.heartbeat_at', '2026-12-07 12:00:00');
        self::assertStringNotContainsString('no worker has been connected', $this->get('/admin/discord')->body());

        $settings = $this->get('/admin/settings/discord');
        self::assertSame(200, $settings->status());
        self::assertStringContainsString('name="discord__public_key"', $settings->body());
        self::assertStringContainsString('/account/discord/callback', $settings->body());

        $this->discordHttp->on('PUT', '/api/v10/applications/\d+/guilds/\d+/commands', static fn ($request): Psr7Response => new Psr7Response(200, [], (string) $request->getBody()));
        $this->assertRedirect($this->post('/admin/discord/commands'), '/admin/discord');
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_audit_log` WHERE `action` = 'discord.commands_registered'"));
    }
}
