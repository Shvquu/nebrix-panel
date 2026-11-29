<?php

declare(strict_types=1);

/*
 * Live status and game server comfort (see DOCUMENTATION/LIVE_AND_GAMES.md).
 */
return [
    'live.sse_enabled' => ['group' => 'live', 'type' => 'bool', 'default' => true, 'label' => 'Live status via server-sent events', 'help' => 'Each open stream holds a PHP worker for up to the stream duration. Switch off when the web server has few workers; pages then poll the status instead.'],
    'live.stream_seconds' => ['group' => 'live', 'type' => 'int', 'default' => 25, 'label' => 'Duration of one live stream (seconds)', 'rules' => 'required|int|min:5|max:55', 'help' => 'The browser reconnects afterwards. Keep it below the timeouts of the web server and reverse proxy.'],
    'live.poll_seconds' => ['group' => 'live', 'type' => 'int', 'default' => 30, 'label' => 'Polling interval without live streams (seconds)', 'rules' => 'required|int|min:10|max:600'],
    'live.max_streams_per_user' => ['group' => 'live', 'type' => 'int', 'default' => 4, 'label' => 'Open live streams per user (browser tabs)', 'rules' => 'required|int|min:1|max:20', 'help' => 'Further tabs poll the status instead.'],
    'live.max_streams_total' => ['group' => 'live', 'type' => 'int', 'default' => 50, 'label' => 'Open live streams in total (all users)', 'rules' => 'required|int|min:1|max:10000', 'help' => 'Each open stream holds a PHP worker. Keep this well below the number of PHP workers (PHP-FPM pm.max_children); further streams are refused and those pages poll the status instead.'],
    'live.console_commands_per_minute' => ['group' => 'live', 'type' => 'int', 'default' => 30, 'label' => 'Game server console: commands and power signals per user and minute', 'rules' => 'required|int|min:1|max:600', 'help' => 'Read by the console proxy when it starts (restart bin/nebrix console:proxy after a change).'],
    'live.mods_transfer' => ['group' => 'live', 'type' => 'select', 'default' => 'upload', 'label' => 'Mod installer: file transfer', 'options' => ['upload' => 'Through the panel (SHA-512 checked)', 'pull' => 'Wings downloads from the Modrinth CDN (no checksum check by the panel)'], 'rules' => 'required|in:upload,pull', 'help' => 'With "Wings downloads", the panel falls back to the transfer through the panel when the node does not allow remote downloads.'],
    'live.mods_max_mb' => ['group' => 'live', 'type' => 'int', 'default' => 50, 'label' => 'Mod installer: maximum file size (MB)', 'rules' => 'required|int|min:1|max:500'],
    'live.modrinth_user_agent' => ['group' => 'live', 'type' => 'string', 'default' => 'NebrixPanel/2.0 (game server mod installer)', 'label' => 'User-Agent for Modrinth', 'rules' => 'required|string|max:150|regex:/^[\x20-\x7E]+$/', 'help' => 'Modrinth asks for a descriptive User-Agent. You may add a contact address of your company; do not enter personal data.'],
];
