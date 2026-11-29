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
    'live.console_commands_per_minute' => ['group' => 'live', 'type' => 'int', 'default' => 30, 'label' => 'Game server console: commands and power signals per user and minute', 'rules' => 'required|int|min:1|max:600', 'help' => 'Read by the console proxy when it starts (restart bin/nebrix console:proxy after a change).'],
];
