<?php

declare(strict_types=1);

/*
 * Discord bot: interactions (slash commands, buttons, forms), the gateway
 * worker (reactions, presence) and the bot features. Shown in
 * Admin → Settings → Discord. Account link and role sync stay in
 * config/settings.php (group "discord").
 */
return [
    // ------------------------------------------------------------ bot & commands
    'discord.public_key' => ['group' => 'discord_bot', 'type' => 'string', 'default' => '', 'label' => 'Application public key', 'help' => 'Developer portal → General information → Public key. Every request to the interactions endpoint is checked with it.', 'rules' => 'nullable|regex:/^([0-9a-fA-F]{64})?$/'],
    'discord.commands_enabled' => ['group' => 'discord_bot', 'type' => 'bool', 'default' => false, 'label' => 'Answer slash commands, buttons and forms', 'help' => 'The endpoint answers the check of the developer portal as soon as the public key is saved, also while this is off. Enter the URL shown in Admin → Discord in the developer portal, switch this on and register the commands there.'],
    'discord.gateway_enabled' => ['group' => 'discord_bot', 'type' => 'bool', 'default' => false, 'label' => 'Run the gateway connection (reaction roles, ticket messages, bot status)', 'help' => 'Needs the "discord" service of docker-compose (bin/nebrix discord:gateway).'],
    'discord.message_content' => ['group' => 'discord_bot', 'type' => 'bool', 'default' => false, 'label' => 'Read message texts in ticket threads (privileged "Message Content" intent)', 'help' => 'Switch on "Message Content Intent" in the developer portal first; otherwise Discord closes the connection. Without it, customers answer tickets with the "Reply" button.'],
    'discord.presence_text' => ['group' => 'discord_bot', 'type' => 'string', 'default' => '', 'label' => 'Bot status text', 'help' => 'Shown as "Watching …". Empty: the bot shows the state of the status page.', 'rules' => 'nullable|string|max:120'],
];
