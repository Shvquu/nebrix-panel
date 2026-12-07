<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Discord;

use DateTimeImmutable;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Nebrix\Auth\Role;
use Nebrix\Auth\User;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Gateway\GatewayRunner;
use Nebrix\Discord\Gateway\GatewaySession;
use Nebrix\Discord\Tickets\TicketSync;
use Nebrix\Discord\Bot\DiscordMessenger;
use Nebrix\Provisioning\JobRegistry;
use Nebrix\Provisioning\RetryLaterException;
use Nebrix\Queue\FailureAwareJobHandler;
use Nebrix\Queue\JobHandler;
use Nebrix\Queue\PermanentJobFailure;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\DiscordBotFixtures;
use Psr\Http\Message\RequestInterface;

/**
 * Support tickets in Discord: ticket panel, form, private thread, replies
 * in both directions, closing and the gateway mirror – against a fake
 * Discord API.
 */
final class DiscordTicketsTest extends FeatureTestCase
{
    use DiscordBotFixtures;

    private const THREAD = '643456789012345678';
    private const ROLE = '323456789012345678';
    private const LOG = '653456789012345678';
    private const STRANGER = '533456789012345678';
    private const STAFF = '543456789012345678';

    private int $threadSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 12:00:00'));
        $this->setUpDiscordBot();
        $settings = $this->app->container()->get(SettingsRepository::class);
        foreach ([
            'general.default_language' => 'de', 'system.tickets_enabled' => true, 'discord.tickets_enabled' => true,
            'discord.tickets_panel_channel' => self::BOT_CHANNEL, 'discord.tickets_staff_role' => self::ROLE, 'discord.tickets_log_channel' => self::LOG,
        ] as $key => $value) {
            $settings->set($key, $value);
        }

        $this->discordHttp
            ->on('POST', '/api/v10/channels/\d+/threads', function (): Psr7Response {
                $id = $this->threadSeq++ === 0 ? self::THREAD : (string) (643456789012345678 + $this->threadSeq);

                return new Psr7Response(201, [], (string) json_encode(['id' => $id, 'type' => 12]));
            })
            ->on('PUT', '/api/v10/channels/\d+/thread-members/\d+', static fn (): Psr7Response => new Psr7Response(204))
            ->on('PATCH', '/api/v10/channels/(?<id>\d+)', static fn ($request, array $m): Psr7Response => new Psr7Response(200, [], (string) json_encode(['id' => $m['id']])))
            ->on('PATCH', '/api/v10/webhooks/\d+/[^/]+/messages/@original', static fn (): Psr7Response => new Psr7Response(200, [], '{"id":"1"}'))
            ->on('PUT', '/api/v10/channels/\d+/messages/\d+/reactions/[^/]+/@me', static fn (): Psr7Response => new Psr7Response(204));
    }

    public function testPanelIsPostedFromAdminDiscordTickets(): void
    {
        $this->actingAs($this->createUser(Role::CUSTOMER));
        self::assertNotSame(200, $this->get('/admin/discord/tickets')->status());

        $this->actingAs($this->createUser(Role::ADMIN));
        $page = $this->get('/admin/discord/tickets');
        self::assertSame(200, $page->status());
        self::assertStringContainsString('Tickets in Discord', $page->body());
        self::assertStringContainsString('name="discord__tickets_panel_channel"', $this->get('/admin/settings/discord')->body());

        $this->assertRedirect($this->post('/admin/discord/tickets/panel'), '/admin/discord/tickets');
        $this->deliverDiscordMessages();
        $panel = $this->posted(self::BOT_CHANNEL);
        self::assertCount(1, $panel);
        $button = $panel[0]['components'][0]['components'][0];
        self::assertSame('ticket:open', $button['custom_id']);
        self::assertSame('Ticket erstellen', $button['label']);
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_audit_log` WHERE `action` = 'discord.ticket_panel_published'"));

        // Posting again edits the same message instead of posting a second one.
        $this->post('/admin/discord/tickets/panel');
        $this->deliverDiscordMessages();
        self::assertCount(1, $this->discordHttp->requests('POST', '/api/v10/channels/\d+/messages'));

        $this->assertRedirect($this->post('/admin/discord/tickets/panel/remove'), '/admin/discord/tickets');
        $this->deliverDiscordMessages();
        self::assertSame([], $this->posted(self::BOT_CHANNEL));
    }

    public function testUnlinkedMembersGetTheLinkHintAndSwitchedOffTicketsAreRefused(): void
    {
        $answer = $this->click('ticket:open');
        self::assertSame(4, $answer['type']);
        self::assertSame(64, $answer['data']['flags']);
        self::assertStringContainsString('noch nicht mit einem Kundenkonto verknüpft', $answer['data']['content']);

        $this->app->container()->get(SettingsRepository::class)->set('discord.tickets_enabled', false);
        $this->linkDiscord($this->createUser(Role::CUSTOMER));
        self::assertSame('Diese Aktion ist nicht verfügbar.', $this->click('ticket:open')['data']['content']);
    }

    public function testLinkedCustomerOpensATicketInAPrivateThread(): void
    {
        $customer = $this->createUser(Role::CUSTOMER);
        $this->linkDiscord($customer);

        $form = $this->click('ticket:open');
        self::assertSame(9, $form['type']);
        self::assertSame('ticket:create', $form['data']['custom_id']);
        self::assertSame(['subject', 'message'], array_map(static fn (array $row): string => $row['components'][0]['custom_id'], $form['data']['components']));
        self::assertSame(120, $form['data']['components'][0]['components'][0]['max_length']);

        $answer = $this->submitModal('ticket:create', ['subject' => 'Server **down** @everyone', 'message' => "**Help** <@&1> @here\n# my server is down"]);
        self::assertSame(64, $answer['data']['flags']);
        $ticketId = (int) $this->db->fetchValue('SELECT `id` FROM `nx_tickets` WHERE `user_id` = ?', [$customer->id]);
        self::assertGreaterThan(0, $ticketId);
        self::assertStringContainsString('Ticket #' . $ticketId . ' wurde erstellt', $answer['data']['content']);
        self::assertSame('http://localhost/tickets/' . $ticketId, $answer['data']['components'][0]['components'][0]['url']);

        $ticket = $this->db->fetchOne('SELECT * FROM `nx_tickets` WHERE `id` = ?', [$ticketId]);
        self::assertSame('Server **down** @everyone', $ticket['subject'] ?? null);
        self::assertSame('open', $ticket['status'] ?? null);
        $first = $this->db->fetchOne('SELECT * FROM `nx_ticket_messages` WHERE `ticket_id` = ?', [$ticketId]);
        self::assertSame('discord', $first['source'] ?? null);
        self::assertSame(0, (int) ($first['is_staff'] ?? 1));
        $mapping = $this->db->fetchOne('SELECT * FROM `nx_discord_ticket_threads` WHERE `ticket_id` = ?', [$ticketId]);
        self::assertSame('pending', $mapping['status'] ?? null);
        self::assertNotNull($mapping['interaction_token'] ?? null);

        $this->runDiscordJobs();

        $thread = $this->discordHttp->requests('POST', '/api/v10/channels/' . self::BOT_CHANNEL . '/threads');
        self::assertCount(1, $thread);
        $body = json_decode((string) $thread[0]->getBody(), true);
        self::assertSame(['name' => 'ticket-' . $ticketId, 'type' => 12, 'invitable' => false, 'auto_archive_duration' => 10080], $body);
        self::assertCount(1, $this->discordHttp->requests('PUT', '/api/v10/channels/' . self::THREAD . '/thread-members/' . self::BOT_MEMBER));

        $header = $this->posted(self::THREAD);
        self::assertCount(1, $header);
        self::assertSame('<@' . self::BOT_MEMBER . '> <@&' . self::ROLE . '>', $header[0]['content']);
        self::assertSame(['parse' => [], 'users' => [self::BOT_MEMBER], 'roles' => [self::ROLE]], $header[0]['allowed_mentions'], 'Only the member and the support role are notified, never @everyone.');
        $embed = $header[0]['embeds'][0];
        self::assertStringContainsString('Server \*\*down\*\* @everyone', $embed['title']);
        self::assertSame("\\*\\*Help\\*\\* \\<@&1\\> @here\n\\# my server is down", $embed['description']);
        self::assertSame(['ticket:reply:' . $ticketId, 'ticket:close:' . $ticketId], array_values(array_filter(array_column($header[0]['components'][0]['components'], 'custom_id'))));
        self::assertSame(['Antworten', 'Schließen', 'Im Kundenbereich öffnen'], array_column($header[0]['components'][0]['components'], 'label'));

        $log = $this->posted(self::LOG);
        self::assertCount(1, $log);
        self::assertStringContainsString('Ticket #' . $ticketId . ' in Discord eröffnet: Server \*\*down\*\* @everyone', $log[0]['content']);
        self::assertSame(['parse' => []], $log[0]['allowed_mentions']);

        // The member's private answer now points to the thread; the token is gone.
        $edit = $this->discordHttp->requests('PATCH', '/api/v10/webhooks/' . self::BOT_APP . '/[^/]+/messages/@original');
        self::assertCount(1, $edit);
        self::assertStringContainsString('<#' . self::THREAD . '>', (string) $edit[0]->getBody());
        $mapping = $this->db->fetchOne('SELECT * FROM `nx_discord_ticket_threads` WHERE `ticket_id` = ?', [$ticketId]);
        self::assertSame('open', $mapping['status'] ?? null);
        self::assertSame(self::THREAD, $mapping['thread_id'] ?? null);
        self::assertNull($mapping['interaction_token']);

        // Admin ticket view shows where the message came from.
        $this->actingAs($this->createUser(Role::ADMIN));
        self::assertStringContainsString('über Discord', $this->get('/admin/tickets/' . $ticketId)->body());
    }

    public function testInvalidFormsAndTheFloodLimitAreRefused(): void
    {
        $customer = $this->createUser(Role::CUSTOMER);
        $this->linkDiscord($customer);

        self::assertStringContainsString('Bitte geben Sie einen Betreff', $this->submitModal('ticket:create', ['subject' => 'ab', 'message' => 'long enough message'])['data']['content']);
        self::assertStringContainsString('Bitte geben Sie einen Betreff', $this->submitModal('ticket:create', ['subject' => 'Subject', 'message' => str_repeat('x', 2001)])['data']['content']);

        for ($i = 0; $i < 5; $i++) {
            self::assertStringContainsString('wurde erstellt', $this->submitModal('ticket:create', ['subject' => 'Ticket ' . $i, 'message' => 'Please help me with this.'])['data']['content']);
        }
        // Same limit as the ticket form in the customer area (5 per hour).
        self::assertStringContainsString('mehrere Tickets erstellt', $this->submitModal('ticket:create', ['subject' => 'Ticket 6', 'message' => 'Please help me with this.'])['data']['content']);
        self::assertStringContainsString('mehrere Tickets erstellt', $this->click('ticket:open')['data']['content'], 'No form while the limit is reached.');
        self::assertSame(5, (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_tickets` WHERE `user_id` = ?', [$customer->id]));
    }

    public function testOwnerRepliesAndOthersAreRefused(): void
    {
        $ticketId = $this->openTicket($this->createUser(Role::CUSTOMER));

        $form = $this->click('ticket:reply:' . $ticketId);
        self::assertSame(9, $form['type']);
        self::assertSame('ticket:answer:' . $ticketId, $form['data']['custom_id']);

        $answer = $this->submitModal('ticket:answer:' . $ticketId, ['message' => 'Still broken _after_ restart']);
        self::assertStringContainsString('Ihre Antwort wurde zu Ticket #' . $ticketId . ' hinzugefügt', $answer['data']['content']);
        $message = $this->db->fetchOne('SELECT * FROM `nx_ticket_messages` WHERE `ticket_id` = ? ORDER BY `id` DESC LIMIT 1', [$ticketId]);
        self::assertSame('Still broken _after_ restart', $message['message'] ?? null);
        self::assertSame('discord', $message['source'] ?? null);
        self::assertSame(0, (int) ($message['is_staff'] ?? 1));
        self::assertSame('customer_reply', $this->db->fetchValue('SELECT `status` FROM `nx_tickets` WHERE `id` = ?', [$ticketId]));

        $this->runDiscordJobs();
        $echo = $this->posted(self::THREAD);
        self::assertCount(2, $echo, 'Header and the reply.');
        self::assertSame('Kunde', $echo[1]['embeds'][0]['author']['name']);
        self::assertSame('Still broken \_after\_ restart', $echo[1]['embeds'][0]['description']);

        // Another linked customer and an unlinked member may not answer or close.
        $other = $this->createUser(Role::CUSTOMER);
        $this->linkDiscord($other, self::STRANGER);
        foreach ([self::STRANGER, '553456789012345678'] as $member) {
            $as = ['member' => ['user' => ['id' => $member, 'username' => 'eve'], 'roles' => [self::ROLE], 'permissions' => '8']];
            self::assertStringContainsString('Nur der Kunde dieses Tickets', $this->click('ticket:reply:' . $ticketId, [], null, $as)['data']['content']);
            self::assertStringContainsString('Nur der Kunde dieses Tickets', $this->submitModal('ticket:answer:' . $ticketId, ['message' => 'injected'], $as)['data']['content']);
            self::assertStringContainsString('Nur der Kunde dieses Tickets', $this->click('ticket:closeok:' . $ticketId, [], null, $as)['data']['content']);
        }
        self::assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_ticket_messages` WHERE `message` = 'injected'"));
        self::assertNotSame('closed', $this->db->fetchValue('SELECT `status` FROM `nx_tickets` WHERE `id` = ?', [$ticketId]));
        self::assertSame('Diese Aktion ist nicht verfügbar.', $this->click('ticket:reply:abc')['data']['content']);
    }

    public function testStaffAnswersFromThePanelAndFromDiscord(): void
    {
        $customer = $this->createUser(Role::CUSTOMER);
        $ticketId = $this->openTicket($customer);
        $admin = $this->createUser(Role::ADMIN, ['first_name' => 'Grace', 'last_name' => 'Hopper']);

        $this->actingAs($admin);
        $this->assertRedirect($this->post('/admin/tickets/' . $ticketId . '/reply', ['message' => 'Please try **again** @everyone']), '/admin/tickets/' . $ticketId);
        self::assertTrue($this->mailQueued('ticket_reply'), 'The e-mail to the customer is unchanged.');
        // Changing priority or assignment is internal and posts nothing.
        $this->post('/admin/tickets/' . $ticketId, ['status' => 'answered', 'priority' => 'high', 'assigned_to' => (string) $admin->id]);
        $this->runDiscordJobs();

        $thread = $this->posted(self::THREAD);
        self::assertCount(2, $thread);
        $embed = $thread[1]['embeds'][0];
        $support = $this->app->container()->get(BotContext::class)->brand() . ' Support';
        self::assertSame($support, $embed['author']['name'], 'Staff appear as the support team, like in the customer area.');
        self::assertStringNotContainsString('Hopper', (string) json_encode($thread[1]));
        self::assertSame('Please try \*\*again\*\* @everyone', $embed['description']);
        self::assertSame(['parse' => []], $thread[1]['allowed_mentions']);

        // Linked staff answer with the Reply button as staff.
        $this->linkDiscord($admin, self::STAFF);
        $as = ['member' => ['user' => ['id' => self::STAFF, 'username' => 'grace'], 'roles' => [], 'permissions' => '0']];
        self::assertSame(9, $this->click('ticket:reply:' . $ticketId, [], null, $as)['type']);
        $this->submitModal('ticket:answer:' . $ticketId, ['message' => 'Fixed on our side.'], $as);
        $message = $this->db->fetchOne('SELECT * FROM `nx_ticket_messages` WHERE `ticket_id` = ? ORDER BY `id` DESC LIMIT 1', [$ticketId]);
        self::assertSame(1, (int) ($message['is_staff'] ?? 0));
        self::assertSame($admin->id, (int) ($message['user_id'] ?? 0));
        self::assertSame('answered', $this->db->fetchValue('SELECT `status` FROM `nx_tickets` WHERE `id` = ?', [$ticketId]));
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_audit_log` WHERE `action` = 'ticket.replied' AND `target_id` = ? AND `details` LIKE '%discord%'", [(string) $ticketId]));
        $this->runDiscordJobs();
        self::assertSame($support, $this->posted(self::THREAD)[2]['embeds'][0]['author']['name']);

        // A staff account without tickets.reply is refused.
        $finance = $this->createUser(Role::FINANCE);
        $this->linkDiscord($finance, '563456789012345678');
        self::assertStringContainsString('Nur der Kunde dieses Tickets', $this->click('ticket:reply:' . $ticketId, [], null, ['member' => ['user' => ['id' => '563456789012345678', 'username' => 'f'], 'roles' => [], 'permissions' => '8']])['data']['content']);
    }

    public function testClosingInDiscordArchivesTheThread(): void
    {
        $ticketId = $this->openTicket($this->createUser(Role::CUSTOMER));

        $confirm = $this->click('ticket:close:' . $ticketId);
        self::assertSame(64, $confirm['data']['flags']);
        self::assertSame('ticket:closeok:' . $ticketId, $confirm['data']['components'][0]['components'][0]['custom_id']);
        self::assertNotSame('closed', $this->db->fetchValue('SELECT `status` FROM `nx_tickets` WHERE `id` = ?', [$ticketId]), 'Nothing happens before the confirmation.');

        $closed = $this->click('ticket:closeok:' . $ticketId);
        self::assertSame(7, $closed['type']);
        self::assertSame('Ticket #' . $ticketId . ' wurde geschlossen.', $closed['data']['content']);
        self::assertSame('closed', $this->db->fetchValue('SELECT `status` FROM `nx_tickets` WHERE `id` = ?', [$ticketId]));

        $this->runDiscordJobs();
        $patch = $this->threadPatches();
        self::assertSame([['archived' => true, 'locked' => true]], $patch);
        $thread = $this->posted(self::THREAD);
        self::assertSame(['Im Kundenbereich öffnen'], array_column($thread[0]['components'][0]['components'], 'label'), 'The header loses its buttons.');
        self::assertStringContainsString('Dieses Ticket wurde geschlossen', (string) end($thread)['embeds'][0]['description']);
        self::assertNotNull($this->db->fetchValue('SELECT `closed_at` FROM `nx_discord_ticket_threads` WHERE `ticket_id` = ?', [$ticketId]));
        // The closing note was posted before the thread was locked.
        $order = array_values(array_filter(array_map(static fn (array $entry): string => $entry['request']->getMethod() . ' ' . $entry['request']->getUri()->getPath(), $this->discordHttp->history), static fn (string $line): bool => str_contains($line, self::THREAD)));
        self::assertSame('PATCH /api/v10/channels/' . self::THREAD, end($order));

        self::assertSame('Dieses Ticket ist bereits geschlossen.', $this->click('ticket:close:' . $ticketId)['data']['content']);
    }

    public function testClosingAndAnsweringInThePanelArchiveAndReopenTheThread(): void
    {
        $customer = $this->createUser(Role::CUSTOMER);
        $ticketId = $this->openTicket($customer);
        $this->actingAs($this->createUser(Role::ADMIN));

        $this->post('/admin/tickets/' . $ticketId, ['status' => 'closed', 'priority' => 'normal', 'assigned_to' => '']);
        self::assertTrue($this->mailQueued('ticket_closed'));
        $this->runDiscordJobs();
        self::assertSame([['archived' => true, 'locked' => true]], $this->threadPatches());

        // A staff answer reopens the ticket (like before) and the thread.
        $this->post('/admin/tickets/' . $ticketId . '/reply', ['message' => 'One more thing.']);
        $this->runDiscordJobs();
        self::assertSame([['archived' => true, 'locked' => true], ['archived' => false, 'locked' => false]], $this->threadPatches());
        $thread = $this->posted(self::THREAD);
        self::assertSame(['Antworten', 'Schließen', 'Im Kundenbereich öffnen'], array_column($thread[0]['components'][0]['components'], 'label'));
        $texts = array_map(static fn (array $message): string => (string) ($message['embeds'][0]['description'] ?? ''), $thread);
        self::assertContains('🔓 Dieses Ticket wurde wieder geöffnet.', $texts);
        self::assertContains('One more thing.', $texts);
        self::assertNull($this->db->fetchValue('SELECT `closed_at` FROM `nx_discord_ticket_threads` WHERE `ticket_id` = ?', [$ticketId]));

        // A customer closing on the web is picked up by the scheduler task.
        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 12:10:00'));
        $this->actingAs($customer);
        $this->post('/tickets/' . $ticketId . '/close');
        self::assertSame('closed', $this->db->fetchValue('SELECT `status` FROM `nx_tickets` WHERE `id` = ?', [$ticketId]));
        $task = $this->app->container()->get(TicketSync::class)->tasks()['discord.ticket_threads'][1];
        self::assertStringStartsWith('1 ticket thread(s) checked', $task());
        $this->runDiscordJobs();
        self::assertCount(3, $this->threadPatches());
    }

    public function testGatewayMessagesAreAddedOnlyWithMessageContentAndOnlyForOwnerAndStaff(): void
    {
        $customer = $this->createUser(Role::CUSTOMER);
        $ticketId = $this->openTicket($customer);
        $runner = $this->app->container()->get(GatewayRunner::class);
        $count = fn (): int => (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_ticket_messages` WHERE `ticket_id` = ?', [$ticketId]);
        $event = fn (string $id, string $author, string $content, array $extra = []): array => $extra + [
            'guild_id' => self::BOT_GUILD, 'channel_id' => self::THREAD, 'id' => $id, 'type' => 0,
            'author' => ['id' => $author, 'username' => 'x'], 'content' => $content, 'attachments' => [],
        ];

        self::assertSame(0, $runner->intents() & GatewaySession::INTENT_GUILD_MESSAGES, 'No message events without message content.');
        $runner->dispatch('MESSAGE_CREATE', $event('753456789012345001', self::BOT_MEMBER, 'Hello'));
        self::assertSame(1, $count());

        $settings = $this->app->container()->get(SettingsRepository::class);
        $settings->set('discord.message_content', true);
        self::assertSame(GatewaySession::INTENT_GUILD_MESSAGES | GatewaySession::INTENT_MESSAGE_CONTENT, $runner->intents() & (GatewaySession::INTENT_GUILD_MESSAGES | GatewaySession::INTENT_MESSAGE_CONTENT));

        $runner->dispatch('MESSAGE_CREATE', $event('753456789012345002', self::BOT_MEMBER, 'Hello @everyone', ['attachments' => [
            ['filename' => 'log.txt', 'url' => 'https://cdn.discordapp.com/attachments/1/2/log.txt?ex=1'],
            ['filename' => 'evil', 'url' => 'https://evil.example/x'],
        ]]));
        self::assertSame(2, $count());
        $message = $this->db->fetchOne('SELECT * FROM `nx_ticket_messages` WHERE `ticket_id` = ? ORDER BY `id` DESC LIMIT 1', [$ticketId]);
        self::assertSame('discord', $message['source'] ?? null);
        self::assertSame(0, (int) ($message['is_staff'] ?? 1));
        self::assertStringStartsWith('Hello @everyone', (string) ($message['message'] ?? ''));
        self::assertStringContainsString('- log.txt: https://cdn.discordapp.com/attachments/1/2/log.txt?ex=1', (string) $message['message']);
        self::assertStringNotContainsString('evil.example', (string) $message['message']);

        // Delivered twice (gateway resume): added once.
        $runner->dispatch('MESSAGE_CREATE', $event('753456789012345002', self::BOT_MEMBER, 'Hello @everyone'));
        self::assertSame(2, $count());

        // Bots, webhooks, system messages, strangers and other servers are ignored.
        $other = $this->createUser(Role::CUSTOMER);
        $this->linkDiscord($other, self::STRANGER);
        $runner->dispatch('MESSAGE_CREATE', $event('753456789012345003', self::BOT_MEMBER, 'bot', ['author' => ['id' => self::BOT_MEMBER, 'bot' => true]]));
        $runner->dispatch('MESSAGE_CREATE', $event('753456789012345004', self::BOT_MEMBER, 'hook', ['webhook_id' => '763456789012345678']));
        $runner->dispatch('MESSAGE_CREATE', $event('753456789012345005', self::BOT_MEMBER, 'pin', ['type' => 6]));
        $runner->dispatch('MESSAGE_CREATE', $event('753456789012345006', self::STRANGER, 'not mine'));
        $runner->dispatch('MESSAGE_CREATE', $event('753456789012345007', self::BOT_MEMBER, 'elsewhere', ['guild_id' => '999456789012345678']));
        $runner->dispatch('MESSAGE_CREATE', $event('753456789012345008', self::BOT_MEMBER, 'other channel', ['channel_id' => '663456789012345678']));
        self::assertSame(2, $count());

        // Linked staff with tickets.reply answer as staff (with the e-mail to the customer).
        $staff = $this->createUser(Role::SUPPORT);
        $this->linkDiscord($staff, self::STAFF);
        $runner->dispatch('MESSAGE_CREATE', $event('753456789012345009', self::STAFF, 'We are on it.'));
        self::assertSame(3, $count());
        self::assertSame(1, (int) $this->db->fetchValue('SELECT `is_staff` FROM `nx_ticket_messages` WHERE `ticket_id` = ? ORDER BY `id` DESC LIMIT 1', [$ticketId]));
        self::assertTrue($this->mailQueued('ticket_reply'));

        // Too long: not added, the bot answers in the thread.
        $runner->dispatch('MESSAGE_CREATE', $event('753456789012345010', self::BOT_MEMBER, str_repeat('a', 4001)));
        self::assertSame(3, $count());

        $this->runDiscordJobs();
        self::assertCount(2, $this->discordHttp->requests('PUT', '/api/v10/channels/' . self::THREAD . '/messages/75345678901234500[29]/reactions/%E2%9C%85/@me'));
        $thread = array_filter($this->posted(self::THREAD), static fn (array $message): bool => !isset($message['message_reference']));
        self::assertCount(1, $thread, 'Messages written in the thread are not echoed back.');
        $notice = array_values(array_filter($this->discordPosted, static fn (array $message): bool => isset($message['message_reference'])));
        self::assertCount(1, $notice);
        self::assertSame('753456789012345010', $notice[0]['message_reference']['message_id']);
        self::assertStringContainsString('zu lang', $notice[0]['content']);
    }

    public function testFailedThreadCreationIsVisibleToTheMemberAndInTheAdminArea(): void
    {
        $this->discordHttp->on('POST', '/api/v10/channels/\d+/threads', static fn (): Psr7Response => new Psr7Response(403, [], '{"message":"Missing Access","code":50001}'));
        $ticketId = $this->openTicket($this->createUser(Role::CUSTOMER), false);

        $mapping = $this->db->fetchOne('SELECT * FROM `nx_discord_ticket_threads` WHERE `ticket_id` = ?', [$ticketId]);
        self::assertSame('failed', $mapping['status'] ?? null);
        self::assertStringContainsString('Missing Access', (string) ($mapping['last_error'] ?? ''));
        self::assertNull($mapping['interaction_token']);
        $edit = $this->discordHttp->requests('PATCH', '/api/v10/webhooks/' . self::BOT_APP . '/[^/]+/messages/@original');
        self::assertCount(1, $edit);
        self::assertStringContainsString('konnte aber nicht ge', (string) $edit[0]->getBody());
        self::assertSame('open', $this->db->fetchValue('SELECT `status` FROM `nx_tickets` WHERE `id` = ?', [$ticketId]), 'The ticket itself exists.');

        $this->actingAs($this->createUser(Role::ADMIN));
        $page = $this->get('/admin/discord/tickets')->body();
        self::assertStringContainsString('Missing Access', $page);
        self::assertStringContainsString('1 ohne Thread', $page);
    }

    /**
     * Opens a ticket through the panel button and form and runs the jobs.
     */
    private function openTicket(User $customer, bool $expectThread = true): int
    {
        $this->linkDiscord($customer);
        $this->submitModal('ticket:create', ['subject' => 'Server down', 'message' => 'My server does not start.']);
        $ticketId = (int) $this->db->fetchValue('SELECT MAX(`id`) FROM `nx_tickets` WHERE `user_id` = ?', [$customer->id]);
        $this->runDiscordJobs();
        if ($expectThread) {
            self::assertSame(self::THREAD, $this->db->fetchValue('SELECT `thread_id` FROM `nx_discord_ticket_threads` WHERE `ticket_id` = ?', [$ticketId]));
        }

        return $ticketId;
    }

    /**
     * Runs the queued Discord jobs like the worker (retry-later jobs run
     * again after the others, final failures call the failure hook).
     */
    private function runDiscordJobs(): void
    {
        $handlers = JobRegistry::handlers();
        for ($round = 0; $round < 10; $round++) {
            $jobs = $this->db->fetchAll("SELECT `id`, `type`, `payload` FROM `nx_jobs` WHERE `type` IN (?, ?) AND `status` = 'pending' ORDER BY `id`", [TicketSync::JOB, DiscordMessenger::JOB]);
            if ($jobs === []) {
                return;
            }
            foreach ($jobs as $job) {
                $this->db->update('nx_jobs', ['status' => 'completed'], ['id' => $job['id']]);
                $handler = $this->app->container()->get($handlers[(string) $job['type']]);
                self::assertInstanceOf(JobHandler::class, $handler);
                $payload = (array) json_decode((string) $job['payload'], true);
                try {
                    $handler->handle($payload);
                } catch (RetryLaterException) {
                    $this->db->update('nx_jobs', ['status' => 'pending'], ['id' => $job['id']]);
                } catch (PermanentJobFailure $failure) {
                    $this->db->update('nx_jobs', ['status' => 'failed'], ['id' => $job['id']]);
                    if ($handler instanceof FailureAwareJobHandler) {
                        $handler->failed($payload, $failure->getMessage());
                    }
                }
            }
        }
        self::fail('The Discord jobs did not finish.');
    }

    /**
     * Messages currently "in" a channel of the fake API, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    private function posted(string $channel): array
    {
        ksort($this->discordPosted);

        return array_values(array_filter($this->discordPosted, static fn (array $message): bool => $message['channel'] === $channel));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function threadPatches(): array
    {
        return array_map(static fn (RequestInterface $request): array => (array) json_decode((string) $request->getBody(), true), $this->discordHttp->requests('PATCH', '/api/v10/channels/' . self::THREAD));
    }
}
