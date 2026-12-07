<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Discord;

use DateTimeImmutable;
use Nebrix\Auth\Role;
use Nebrix\Auth\User;
use Nebrix\Discord\Bot\DiscordMessenger;
use Nebrix\Discord\Giveaways\GiveawayCommand;
use Nebrix\Discord\Giveaways\GiveawayService;
use Nebrix\Discord\Giveaways\GiveawayTasks;
use Nebrix\Security\ValidationException;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\DiscordBotFixtures;

/**
 * Giveaways: admin page and /giveaway (linked staff only), entering and
 * leaving with the buttons, requirements, the throttled entry counter, the
 * one-time draw, rerolls and cancelling – against the fake Discord API.
 */
final class DiscordGiveawaysTest extends FeatureTestCase
{
    use DiscordBotFixtures;

    private const OTHER_CHANNEL = '633456789012345678';
    private const ROLE = '343456789012345678';

    private GiveawayService $giveaways;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 12:00:00'));
        $this->setUpDiscordBot();
        $settings = $this->app->container()->get(SettingsRepository::class);
        $settings->set('discord.giveaways_enabled', true);
        $settings->set('general.timezone', 'UTC');
        $settings->set('general.default_language', 'de');
        $this->giveaways = $this->app->container()->get(GiveawayService::class);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function giveaway(array $overrides = []): int
    {
        return $this->giveaways->create($overrides + [
            'prize' => 'VPS **M** for a year',
            'channel_id' => self::BOT_CHANNEL,
            'winners_count' => 1,
            'ends_at' => '2026-12-08 12:00:00',
            'requirement' => 'none',
        ], null);
    }

    /**
     * /giveaway <sub> with options (sub-command payload like Discord sends it).
     *
     * @param array<string, string|int> $options
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function giveawayCommand(string $sub, array $options = [], array $extra = []): array
    {
        $list = [];
        foreach ($options as $name => $value) {
            $list[] = ['name' => $name, 'type' => is_int($value) ? 4 : 3, 'value' => $value];
        }

        return $this->decodeInteraction($this->interact(['type' => 2, 'data' => ['id' => '923456789012345679', 'name' => 'giveaway', 'type' => 1, 'options' => [['name' => $sub, 'type' => 1, 'options' => $list]]]] + $extra));
    }

    /**
     * @param list<string> $roles
     * @return array<string, mixed>
     */
    private function clickAs(string $customId, string $member, array $roles = []): array
    {
        return $this->click($customId, [], null, ['member' => ['user' => ['id' => $member, 'username' => 'm'], 'roles' => $roles, 'permissions' => '0']]);
    }

    private function staff(string $role = Role::ADMIN): User
    {
        $user = $this->createUser($role);
        $this->linkDiscord($user);

        return $user;
    }

    /**
     * @return array<string, mixed> the posted giveaway message
     */
    private function postedGiveaway(int $id): array
    {
        $row = $this->app->container()->get(DiscordMessenger::class)->row(GiveawayService::KIND, (string) $id, self::BOT_CHANNEL);
        self::assertNotNull($row);
        self::assertArrayHasKey((string) $row['message_id'], $this->discordPosted);

        return $this->discordPosted[(string) $row['message_id']];
    }

    private static function member(int $n): string
    {
        return (string) (543456789012345000 + $n);
    }

    private function pendingMessageJobs(): int
    {
        return (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_jobs` WHERE `type` = ? AND `status` = 'pending'", [DiscordMessenger::JOB]);
    }

    public function testAdminCreatesAGiveawayAndTheMessageIsPosted(): void
    {
        $this->actingAs($this->createUser(Role::CUSTOMER));
        self::assertNotSame(200, $this->get('/admin/discord/giveaways')->status());

        $admin = $this->createUser(Role::ADMIN);
        $this->actingAs($admin);
        self::assertSame(200, $this->get('/admin/discord/giveaways')->status());
        self::assertSame(200, $this->get('/admin/discord/giveaways/create')->status());

        // More than 30 days: refused, nothing stored.
        $this->post('/admin/discord/giveaways', ['prize' => 'Too long', 'channel_id' => self::BOT_CHANNEL, 'winners_count' => '1', 'ends_at' => '2027-01-10T12:00', 'requirement' => 'none']);
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_discord_giveaways`'));

        $response = $this->post('/admin/discord/giveaways', [
            'prize' => 'Game server <@&1> @everyone', 'description' => 'Christmas!', 'channel_id' => self::BOT_CHANNEL,
            'winners_count' => '2', 'ends_at' => '2026-12-10T18:00', 'requirement' => 'linked',
        ]);
        $id = (int) $this->db->fetchValue('SELECT MAX(`id`) FROM `nx_discord_giveaways`');
        $this->assertRedirect($response, '/admin/discord/giveaways/' . $id);
        $giveaway = $this->giveaways->find($id);
        self::assertSame('running', $giveaway['status'] ?? null);
        self::assertSame('2026-12-10 18:00:00', $giveaway['ends_at']);
        self::assertSame($admin->id, (int) $giveaway['created_by']);
        self::assertSame(1, (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_audit_log` WHERE `action` = 'discord.giveaway_created' AND `target_id` = ?", [$id]));

        $this->deliverDiscordMessages();
        $message = $this->postedGiveaway($id);
        $embed = $message['embeds'][0];
        self::assertStringContainsString('Game server \<@&1\> @everyone', $embed['description'], 'Admin text is escaped.');
        self::assertStringContainsString('<t:' . (new DateTimeImmutable('2026-12-10 18:00:00 UTC'))->getTimestamp() . ':R>', $embed['description']);
        self::assertSame(['parse' => []], $message['allowed_mentions']);
        self::assertSame(['giveaway:enter:' . $id, 'giveaway:leave:' . $id], array_column($message['components'][0]['components'], 'custom_id'));
        self::assertSame('Teilnehmen', $message['components'][0]['components'][0]['label']);
        self::assertContains('Verknüpftes Kundenkonto', array_column($embed['fields'], 'value'));

        $page = $this->get('/admin/discord/giveaways/' . $id);
        self::assertSame(200, $page->status());
        self::assertStringContainsString('Game server', $page->body());

        // A scheduled giveaway is only posted when it starts.
        $this->post('/admin/discord/giveaways', ['prize' => 'Later', 'channel_id' => self::BOT_CHANNEL, 'winners_count' => '1', 'starts_at' => '2026-12-08T10:00', 'ends_at' => '2026-12-09T10:00', 'requirement' => 'none']);
        $later = (int) $this->db->fetchValue('SELECT MAX(`id`) FROM `nx_discord_giveaways`');
        self::assertSame('scheduled', $this->giveaways->find($later)['status'] ?? null);
        self::assertNull($this->app->container()->get(DiscordMessenger::class)->row(GiveawayService::KIND, (string) $later, self::BOT_CHANNEL));
        $this->clock()->freeze(new DateTimeImmutable('2026-12-08 10:00:30'));
        self::assertSame(1, $this->giveaways->tick()['started']);
        self::assertSame('running', $this->giveaways->find($later)['status'] ?? null);
        self::assertNotNull($this->app->container()->get(DiscordMessenger::class)->row(GiveawayService::KIND, (string) $later, self::BOT_CHANNEL));
        self::assertArrayHasKey('discord.giveaways', $this->app->container()->get(GiveawayTasks::class)->tasks());
    }

    public function testSlashCommandOnlyWorksForLinkedStaffWithThePermission(): void
    {
        $definition = $this->app->container()->get(GiveawayCommand::class)->definition();
        self::assertSame('32', $definition['default_member_permissions']);
        self::assertFalse($definition['dm_permission']);

        $refused = 'Nur verknüpfte Team-Konten mit der Panel-Berechtigung „discord.manage“ können Gewinnspiele verwalten.';
        // Not linked: even a member with Discord admin rights is refused.
        self::assertSame($refused, $this->giveawayCommand('start', ['prize' => 'x', 'duration' => '1d'], ['member' => ['user' => ['id' => self::BOT_MEMBER], 'roles' => [], 'permissions' => '8']])['data']['content']);

        $customer = $this->createUser(Role::CUSTOMER);
        $this->linkDiscord($customer);
        self::assertSame($refused, $this->giveawayCommand('start', ['prize' => 'x', 'duration' => '1d'])['data']['content']);

        $this->db->run('DELETE FROM `nx_discord_links`');
        $this->staff(Role::SUPPORT);
        self::assertSame($refused, $this->giveawayCommand('start', ['prize' => 'x', 'duration' => '1d'])['data']['content'], 'Support has no discord.manage.');
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_discord_giveaways`'));

        $this->db->run('DELETE FROM `nx_discord_links`');
        $admin = $this->staff();
        self::assertStringContainsString('Dauer', $this->giveawayCommand('start', ['prize' => 'x', 'duration' => 'forever'])['data']['content']);
        self::assertStringContainsString('Dauer', $this->giveawayCommand('start', ['prize' => 'x', 'duration' => '31d'])['data']['content']);

        $answer = $this->giveawayCommand('start', ['prize' => 'Nitro', 'duration' => '1d 2h', 'winners' => 3, 'channel' => self::OTHER_CHANNEL]);
        self::assertSame(64, $answer['data']['flags']);
        $id = (int) $this->db->fetchValue('SELECT MAX(`id`) FROM `nx_discord_giveaways`');
        self::assertStringContainsString('Gewinnspiel #' . $id . ' wurde in <#' . self::OTHER_CHANNEL . '> gestartet', $answer['data']['content']);
        $giveaway = $this->giveaways->find($id);
        self::assertSame(['Nitro', self::OTHER_CHANNEL, 3, '2026-12-08 14:00:00', $admin->id], [$giveaway['prize'], $giveaway['channel_id'], (int) $giveaway['winners_count'], $giveaway['ends_at'], (int) $giveaway['created_by']]);
        self::assertSame('{"prize":"Nitro","channel":"' . self::OTHER_CHANNEL . '","ends_at":"2026-12-08 14:00:00","via":"discord"}', $this->db->fetchValue("SELECT `details` FROM `nx_audit_log` WHERE `action` = 'discord.giveaway_created'"));

        // Default channel: where the command was used; role option sets the requirement.
        $this->giveawayCommand('start', ['prize' => 'Role prize', 'duration' => '30m', 'role' => self::ROLE]);
        $second = $this->giveaways->find((int) $this->db->fetchValue('SELECT MAX(`id`) FROM `nx_discord_giveaways`'));
        self::assertSame([self::BOT_CHANNEL, 'role', self::ROLE], [$second['channel_id'] ?? null, $second['requirement'] ?? null, $second['requirement_role_id'] ?? null]);

        // Switched off: the command is not offered.
        $this->app->container()->get(SettingsRepository::class)->set('discord.giveaways_enabled', false);
        self::assertSame('Dieser Befehl ist nicht verfügbar.', $this->giveawayCommand('end', ['id' => $id])['data']['content']);
    }

    public function testEnterLeaveAndRequirements(): void
    {
        $open = $this->giveaway();
        self::assertStringContainsString('Sie nehmen am Gewinnspiel', $this->clickAs('giveaway:enter:' . $open, self::member(1))['data']['content']);
        self::assertStringContainsString('bereits', $this->clickAs('giveaway:enter:' . $open, self::member(1))['data']['content']);
        self::assertSame(1, $this->giveaways->entriesCount($open));
        self::assertStringContainsString('zurückgezogen', $this->clickAs('giveaway:leave:' . $open, self::member(1))['data']['content']);
        self::assertStringContainsString('nehmen nicht', $this->clickAs('giveaway:leave:' . $open, self::member(1))['data']['content']);
        self::assertSame(0, $this->giveaways->entriesCount($open));

        $linked = $this->giveaway(['requirement' => 'linked']);
        $answer = $this->clickAs('giveaway:enter:' . $linked, self::BOT_MEMBER);
        self::assertSame(64, $answer['data']['flags']);
        self::assertStringContainsString('verknüpften Kundenkonto', $answer['data']['content']);
        self::assertStringContainsString('/account/communication', $answer['data']['content']);
        $customer = $this->createUser(Role::CUSTOMER);
        $this->linkDiscord($customer);
        self::assertStringContainsString('Sie nehmen am Gewinnspiel', $this->clickAs('giveaway:enter:' . $linked, self::BOT_MEMBER)['data']['content']);
        self::assertSame((string) $customer->id, (string) $this->db->fetchValue('SELECT `user_id` FROM `nx_discord_giveaway_entries` WHERE `giveaway_id` = ?', [$linked]));

        $service = $this->giveaway(['requirement' => 'active_service']);
        self::assertStringContainsString('aktiven Dienst', $this->clickAs('giveaway:enter:' . $service, self::BOT_MEMBER)['data']['content']);
        $this->activeService($customer);
        self::assertStringContainsString('Sie nehmen am Gewinnspiel', $this->clickAs('giveaway:enter:' . $service, self::BOT_MEMBER)['data']['content']);

        $role = $this->giveaway(['requirement' => 'role', 'requirement_role_id' => self::ROLE]);
        self::assertStringContainsString('<@&' . self::ROLE . '>', $this->clickAs('giveaway:enter:' . $role, self::member(2))['data']['content']);
        self::assertSame(0, $this->giveaways->entriesCount($role));
        self::assertStringContainsString('Sie nehmen am Gewinnspiel', $this->clickAs('giveaway:enter:' . $role, self::member(2), [self::ROLE])['data']['content']);

        // Ended, cancelled, unknown or forged IDs.
        $this->giveaways->cancel($open, null);
        self::assertSame('Dieses Gewinnspiel ist beendet.', $this->clickAs('giveaway:enter:' . $open, self::member(3))['data']['content']);
        self::assertSame('Dieses Gewinnspiel ist beendet.', $this->clickAs('giveaway:enter:999999', self::member(3))['data']['content']);
        self::assertSame('Diese Aktion ist nicht verfügbar.', $this->clickAs('giveaway:enter:1 OR 1=1', self::member(3))['data']['content']);
        $this->clock()->freeze(new DateTimeImmutable('2026-12-08 12:00:01'));
        self::assertSame('Dieses Gewinnspiel ist beendet.', $this->clickAs('giveaway:enter:' . $linked, self::member(4))['data']['content'], 'Past the end, before the draw.');
    }

    public function testTheEntryCounterIsUpdatedAtMostEvery30Seconds(): void
    {
        $id = $this->giveaway();
        $this->deliverDiscordMessages();
        self::assertSame('0', $this->postedGiveaway($id)['embeds'][0]['fields'][0]['value']);

        foreach ([1, 2, 3] as $n) {
            $this->clickAs('giveaway:enter:' . $id, self::member($n));
        }
        self::assertSame(0, $this->pendingMessageJobs(), 'Clicks right after posting do not edit the message.');

        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 12:00:31'));
        $this->clickAs('giveaway:enter:' . $id, self::member(4));
        self::assertSame(1, $this->pendingMessageJobs());
        $this->deliverDiscordMessages();
        self::assertSame('4', $this->postedGiveaway($id)['embeds'][0]['fields'][0]['value']);

        $this->clickAs('giveaway:enter:' . $id, self::member(5));
        self::assertSame(0, $this->pendingMessageJobs());
        // The scheduler catches up once the 30 seconds have passed.
        self::assertSame(0, $this->giveaways->tick()['refreshed']);
        $this->clock()->freeze(new DateTimeImmutable('2026-12-07 12:01:05'));
        self::assertSame(1, $this->giveaways->tick()['refreshed']);
        $this->deliverDiscordMessages();
        self::assertSame('5', $this->postedGiveaway($id)['embeds'][0]['fields'][0]['value']);
        self::assertCount(1, $this->discordHttp->requests('POST', '/api/v10/channels/\d+/messages'), 'Edited in place, never posted twice.');
    }

    public function testTheDrawPicksUniqueValidWinnersExactlyOnce(): void
    {
        $id = $this->giveaway(['winners_count' => 3, 'requirement' => 'linked']);
        $linked = [];
        for ($n = 1; $n <= 5; $n++) {
            $user = $this->createUser(Role::CUSTOMER);
            $this->linkDiscord($user, self::member($n));
            $linked[] = self::member($n);
            $this->clickAs('giveaway:enter:' . $id, self::member($n));
        }
        // Entries whose link was removed (or whose account was blocked) before the draw cannot win.
        $blocked = $this->db->fetchValue('SELECT `user_id` FROM `nx_discord_links` WHERE `discord_id` = ?', [self::member(5)]);
        $this->db->update('nx_users', ['status' => 'suspended'], ['id' => (int) $blocked]);
        $this->db->run('DELETE FROM `nx_discord_links` WHERE `discord_id` = ?', [self::member(4)]);
        $valid = array_slice($linked, 0, 3);
        self::assertSame(5, $this->giveaways->entriesCount($id));

        $this->deliverDiscordMessages();
        self::assertSame(0, $this->giveaways->tick()['drawn'], 'Not before the end.');
        $this->clock()->freeze(new DateTimeImmutable('2026-12-08 12:00:00'));
        self::assertSame(1, $this->giveaways->tick()['drawn']);
        self::assertNull($this->giveaways->draw($id), 'A second run does not draw again.');
        self::assertSame(0, $this->giveaways->tick()['drawn']);

        $winners = array_column($this->giveaways->winners($id), 'discord_user_id');
        sort($winners);
        self::assertSame($valid, $winners, 'All three valid entries win, the others never.');
        self::assertSame('ended', $this->giveaways->find($id)['status'] ?? null);

        $this->deliverDiscordMessages();
        $message = $this->postedGiveaway($id);
        self::assertSame([], $message['components'], 'No more buttons.');
        foreach ($valid as $winner) {
            self::assertStringContainsString('<@' . $winner . '>', $message['embeds'][0]['description']);
        }
        self::assertSame(['parse' => []], $message['allowed_mentions'], 'The edited message pings nobody.');
        $announcement = $this->announcement($id, 1);
        self::assertStringContainsString('Herzlichen Glückwunsch', $announcement['content']);
        self::assertSame(['parse', 'users'], array_keys($announcement['allowed_mentions']));
        self::assertSame([], $announcement['allowed_mentions']['parse']);
        $mentioned = $announcement['allowed_mentions']['users'];
        sort($mentioned);
        self::assertSame($valid, $mentioned, 'The announcement pings exactly the winners.');
    }

    public function testDrawIsFairAndDeterministicInCount(): void
    {
        self::assertSame([], GiveawayService::pick([], 3));
        $picked = GiveawayService::pick(['a', 'b', 'c', 'a'], 5);
        sort($picked);
        self::assertSame(['a', 'b', 'c'], $picked, 'No duplicates, never more than the entries.');

        $counts = ['a' => 0, 'b' => 0, 'c' => 0, 'd' => 0];
        for ($i = 0; $i < 2000; $i++) {
            foreach (GiveawayService::pick(['a', 'b', 'c', 'd'], 2) as $winner) {
                $counts[$winner]++;
            }
        }
        foreach ($counts as $count) {
            self::assertGreaterThan(800, $count, 'Each entry wins about half of the time.');
            self::assertLessThan(1200, $count);
        }

        self::assertSame(93600, GiveawayService::parseDuration('1d 2h'));
        self::assertSame(1800, GiveawayService::parseDuration('30m'));
        self::assertSame(604800 + 600, GiveawayService::parseDuration('1W 10min'));
        self::assertNull(GiveawayService::parseDuration('forever'));
        self::assertNull(GiveawayService::parseDuration('0m'));
        self::assertNull(GiveawayService::parseDuration('1d; DROP'));
    }

    public function testRerollEndAndCancel(): void
    {
        $id = $this->giveaway(['winners_count' => 1]);
        $this->clickAs('giveaway:enter:' . $id, self::member(1));
        $this->clickAs('giveaway:enter:' . $id, self::member(2));

        try {
            $this->giveaways->reroll($id, null, null);
            self::fail('A running giveaway cannot be rerolled.');
        } catch (ValidationException) {
        }

        $admin = $this->staff();
        $answer = $this->giveawayCommand('end', ['id' => $id]);
        self::assertStringContainsString('Gewinnspiel #' . $id . ' ist beendet. Gewinner: <@', $answer['data']['content']);
        $first = (string) $this->db->fetchValue('SELECT `discord_user_id` FROM `nx_discord_giveaway_winners` WHERE `giveaway_id` = ?', [$id]);
        self::assertContains($first, [self::member(1), self::member(2)]);
        $other = $first === self::member(1) ? self::member(2) : self::member(1);
        self::assertStringContainsString('läuft nicht', $this->giveawayCommand('end', ['id' => $id])['data']['content']);

        // Reroll in the admin area: the winner is replaced by the only other entry.
        $this->actingAs($admin);
        $this->assertRedirect($this->post('/admin/discord/giveaways/' . $id . '/reroll', ['winner' => $first]), '/admin/discord/giveaways/' . $id);
        $current = $this->giveaways->winners($id, false);
        self::assertSame([$other], array_column($current, 'discord_user_id'));
        self::assertSame(2, (int) $current[0]['round']);
        self::assertSame(1, (int) $this->db->fetchValue('SELECT `rerolled` FROM `nx_discord_giveaway_winners` WHERE `giveaway_id` = ? AND `discord_user_id` = ?', [$id, $first]));
        $this->deliverDiscordMessages();
        $announcement = $this->announcement($id, 2);
        self::assertSame(['parse' => [], 'users' => [$other]], $announcement['allowed_mentions']);
        self::assertStringContainsString('Neuer Gewinner', $announcement['content']);

        // Nobody left: nothing happens.
        self::assertStringContainsString('keine Teilnehmer mehr', $this->giveawayCommand('reroll', ['id' => $id])['data']['content']);
        self::assertSame(2, (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_discord_giveaway_winners` WHERE `giveaway_id` = ?', [$id]));
        self::assertStringContainsString('kein aktueller Gewinner', $this->giveawayCommand('reroll', ['id' => $id, 'user' => self::member(9)])['data']['content']);
        self::assertSame(2, (int) $this->db->fetchValue("SELECT COUNT(*) FROM `nx_audit_log` WHERE `action` IN ('discord.giveaway_ended', 'discord.giveaway_rerolled') AND `target_id` = ?", [$id]));

        // Cancel: no winner, buttons gone, the draw does nothing.
        $cancelled = $this->giveaway();
        $this->clickAs('giveaway:enter:' . $cancelled, self::member(1));
        $this->assertRedirect($this->post('/admin/discord/giveaways/' . $cancelled . '/cancel'), '/admin/discord/giveaways/' . $cancelled);
        self::assertSame('cancelled', $this->giveaways->find($cancelled)['status'] ?? null);
        self::assertFalse($this->giveaways->cancel($cancelled, null));
        self::assertNull($this->giveaways->draw($cancelled));
        self::assertNull($this->giveaways->endNow($cancelled, null));
        $this->deliverDiscordMessages();
        $message = $this->postedGiveaway($cancelled);
        self::assertSame([], $message['components']);
        self::assertStringContainsString('abgesagt', $message['embeds'][0]['description']);
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_discord_giveaway_winners` WHERE `giveaway_id` = ?', [$cancelled]));
        self::assertSame(200, $this->get('/admin/discord/giveaways/' . $cancelled)->status());
        self::assertSame(200, $this->get('/admin/discord/giveaways/' . $id)->status());
    }

    public function testRunningGiveawaysCanBeEditedAndMovedButNotAfterTheEnd(): void
    {
        $this->actingAs($this->createUser(Role::ADMIN));
        $id = $this->giveaway();
        $this->deliverDiscordMessages();

        $this->assertRedirect($this->post('/admin/discord/giveaways/' . $id, [
            'prize' => 'Bigger prize', 'channel_id' => self::OTHER_CHANNEL, 'winners_count' => '2', 'ends_at' => '2026-12-09T12:00', 'requirement' => 'none',
        ]), '/admin/discord/giveaways/' . $id);
        $this->deliverDiscordMessages();
        $messenger = $this->app->container()->get(DiscordMessenger::class);
        self::assertSame('deleted', $messenger->row(GiveawayService::KIND, (string) $id, self::BOT_CHANNEL)['status'] ?? null);
        $moved = $messenger->row(GiveawayService::KIND, (string) $id, self::OTHER_CHANNEL);
        self::assertNotNull($moved);
        self::assertStringContainsString('Bigger prize', $this->discordPosted[(string) $moved['message_id']]['embeds'][0]['description']);

        $this->giveaways->endNow($id, null);
        $this->post('/admin/discord/giveaways/' . $id, ['prize' => 'Changed after the end', 'channel_id' => self::OTHER_CHANNEL, 'winners_count' => '2', 'ends_at' => '2026-12-09T12:00', 'requirement' => 'none']);
        self::assertSame('Bigger prize', $this->giveaways->find($id)['prize'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function announcement(int $id, int $round): array
    {
        $row = $this->app->container()->get(DiscordMessenger::class)->row(GiveawayService::KIND_WINNERS, $id . '-' . $round, (string) ($this->giveaways->find($id)['channel_id'] ?? ''));
        self::assertNotNull($row);

        return $this->discordPosted[(string) $row['message_id']];
    }

    private function activeService(User $user): void
    {
        $this->app->container()->get(ServiceRepository::class)->create([
            'user_id' => $user->id, 'category' => 'lxc', 'name' => 'web', 'status' => Service::STATUS_ACTIVE, 'billing_cycle' => 'monthly',
            'recurring_amount' => 500, 'tax_rate_bp' => 1900, 'currency' => 'EUR', 'config' => [], 'next_due_at' => '2026-12-20 00:00:00',
        ]);
    }
}
