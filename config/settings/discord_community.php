<?php

declare(strict_types=1);

/*
 * Discord community features: giveaways and role panels. Shown in
 * Admin → Settings → Discord ("Giveaways & role panels"). The giveaways
 * and panels themselves are managed in Admin → Discord.
 */
return [
    'discord.giveaways_enabled' => ['group' => 'discord_community', 'type' => 'bool', 'default' => false, 'label' => 'Giveaways: offer the /giveaway command to staff', 'help' => 'Linked staff accounts with the permission "discord.manage" can start, end and reroll giveaways in Discord. Giveaways can always be managed in Admin → Discord → Giveaways.'],
    'discord.giveaway_channel_id' => ['group' => 'discord_community', 'type' => 'string', 'default' => '', 'label' => 'Default giveaway channel (channel ID)', 'rules' => 'nullable|regex:/^(\d{17,20})?$/'],
    'discord.role_changes_per_minute' => ['group' => 'discord_community', 'type' => 'int', 'default' => 10, 'label' => 'Role panels: role changes per member and minute', 'help' => 'Protects the bot from Discord rate limits when members click or react in quick succession.', 'rules' => 'required|int|min:1|max:60'],
];
