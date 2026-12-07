<?php

declare(strict_types=1);

/*
 * Support tickets in Discord (DOCUMENTATION/DISCORD.md, section "Tickets"):
 * the ticket panel, private ticket threads and the optional log channel.
 * Shown in Admin → Settings → Discord (group "discord_tickets").
 */
return [
    'discord.tickets_enabled' => ['group' => 'discord_tickets', 'type' => 'bool', 'default' => false, 'label' => 'Customers can open and answer tickets in Discord', 'help' => 'Needs support tickets switched on (Settings → System) and the panel posted in Admin → Discord → Tickets. Tickets stay in the panel; Discord only shows them in a private thread.'],
    'discord.tickets_panel_channel' => ['group' => 'discord_tickets', 'type' => 'string', 'default' => '', 'label' => 'Channel of the ticket panel (channel ID)', 'help' => 'The bot posts a message with the "Open a ticket" button here.', 'rules' => 'nullable|regex:/^(\d{17,20})?$/'],
    'discord.tickets_thread_channel' => ['group' => 'discord_tickets', 'type' => 'string', 'default' => '', 'label' => 'Text channel for the private ticket threads (channel ID)', 'help' => 'Empty: the channel of the panel. The bot needs "Create Private Threads", "Send Messages in Threads" and "Manage Threads" there.', 'rules' => 'nullable|regex:/^(\d{17,20})?$/'],
    'discord.tickets_staff_role' => ['group' => 'discord_tickets', 'type' => 'string', 'default' => '', 'label' => 'Support role to add to new threads (role ID, optional)', 'help' => 'Mentioned once in the first message of a thread, which adds the members of the role who can see the channel. The role grants no rights in the panel.', 'rules' => 'nullable|regex:/^(\d{17,20})?$/'],
    'discord.tickets_log_channel' => ['group' => 'discord_tickets', 'type' => 'string', 'default' => '', 'label' => 'Log channel for opened and closed tickets (channel ID, optional)', 'help' => 'Only the ticket number, the subject and a link to the admin area are posted – no message texts. Use a channel only staff can see.', 'rules' => 'nullable|regex:/^(\d{17,20})?$/'],
];
