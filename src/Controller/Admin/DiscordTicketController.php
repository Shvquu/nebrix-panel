<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Authorization\Permission;
use Nebrix\Database\Connection;
use Nebrix\Discord\Bot\DiscordMessenger;
use Nebrix\Discord\Tickets\TicketSync;
use Nebrix\Discord\Tickets\TicketThreads;
use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Settings\SettingsRepository;

/**
 * Admin → Discord → Tickets: posts or removes the ticket panel (the message
 * with the "Open a ticket" button) and shows the tickets opened in Discord
 * and threads that could not be created.
 */
final class DiscordTicketController extends Controller
{
    private const KIND = 'ticket_panel';
    private const REF = 'panel';

    public function __construct(
        private readonly TicketThreads $threads,
        private readonly TicketSync $sync,
        private readonly DiscordMessenger $messenger,
        private readonly SettingsRepository $settings,
        private readonly Connection $db,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);

        return $this->render($request, 'admin/discord/tickets.twig', [
            'checks' => [
                ['label' => 'Tickets in Discord switched on', 'ok' => $this->settings->bool('discord.tickets_enabled')],
                ['label' => 'Support tickets switched on in the panel', 'ok' => $this->settings->bool('system.tickets_enabled')],
                ['label' => 'Bot token and server ID', 'ok' => $this->messenger->available()],
                ['label' => 'Channel of the ticket panel', 'ok' => $this->threads->panelChannel() !== ''],
            ],
            'thread_channel' => $this->threads->threadChannel(),
            'staff_role' => $this->threads->staffRole(),
            'log_channel' => $this->threads->logChannel(),
            'message_content' => $this->settings->bool('discord.message_content'),
            'panels' => $this->db->fetchAll("SELECT `channel_id`, `message_id`, `status`, `last_error`, `updated_at` FROM `nx_discord_messages` WHERE `kind` = ? AND `ref` = ? AND `status` <> 'deleted' ORDER BY `id`", [self::KIND, self::REF]),
            'overview' => $this->threads->overview(),
            'enabled' => $this->threads->enabled() && $this->threads->panelChannel() !== '',
        ]);
    }

    /** Posts the panel, or updates it in place (moved: removed from the old channel). */
    public function publish(Request $request): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        $channel = $this->threads->panelChannel();
        if (!$this->threads->enabled() || $channel === '') {
            $this->flash($request, 'error', 'Switch on tickets in Discord and set the channel of the ticket panel first.');

            return $this->redirect('/admin/discord/tickets');
        }
        foreach ($this->db->fetchAll("SELECT `channel_id` FROM `nx_discord_messages` WHERE `kind` = ? AND `ref` = ? AND `channel_id` <> ? AND `status` NOT IN ('deleted', 'deleting')", [self::KIND, self::REF, $channel]) as $old) {
            $this->messenger->remove(self::KIND, self::REF, (string) $old['channel_id']);
        }
        $this->messenger->publish(self::KIND, self::REF, $channel, $this->sync->panelMessage());
        $this->audit($request, 'discord.ticket_panel_published', null, null, ['channel' => $channel]);
        $this->flash($request, 'success', 'The ticket panel is being posted to Discord.');

        return $this->redirect('/admin/discord/tickets');
    }

    public function remove(Request $request): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        $this->messenger->remove(self::KIND, self::REF);
        $this->audit($request, 'discord.ticket_panel_removed');
        $this->flash($request, 'success', 'The ticket panel is being removed from Discord.');

        return $this->redirect('/admin/discord/tickets');
    }
}
