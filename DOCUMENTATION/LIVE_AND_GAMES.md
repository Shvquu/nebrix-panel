# Live status and game server comfort

Live status of services (server-sent events), progress of long tasks, the game server console, the "Play now" section and the Minecraft mod/plugin installer. Settings: **Admin → Settings → System → Live status & game servers** (`config/settings/live.php`).

## Live status (server-sent events)

Service pages show status changes without a reload: the status badge, a power indicator (green and pulsing when online, red when offline, yellow while starting/stopping) and the box of open tasks. When a setup, reinstall or restore ends or a task finishes, the service page reloads itself (unless the user is typing in a form field – then a "Reload the page" button appears).

### How it works

| Part | Details |
|---|---|
| `GET /live/stream?tab=<id>` | `text/event-stream` for the signed-in user (`auth`, `verified`). Reports the user's own services and the services other accounts shared with the user with **services.view** (team access) – nothing else. |
| `GET /live/status` | JSON snapshot of the same data for the polling fallback (30 requests per minute and user). |
| Events | `retry: 3000`, then `event: services` with `{"services": [{id, status, status_label, status_class, power, power_label, tasks: [...]}]}`. The first event lists all services, later events only the changed ones. A comment line `: ping` is sent after 10 s without events. |
| Server side | One database query every 2 s (`nx_services` with the open snapshot task, the open package change and the stored power state). The stream **never** calls Proxmox, Pterodactyl or other remote APIs. |
| Lifetime | `live.stream_seconds` (default 25 s); the browser reconnects after 3 s. Headers `Cache-Control: no-store`, `X-Accel-Buffering: no` (nginx does not buffer). |
| Session | The stream is a read-only request: it neither consumes flash messages nor writes or extends the session (`StartSession` treats `GET` with `Accept: text/event-stream` this way), and the stream body runs after the request pipeline, so no session lock or open session write exists while it streams. A sign-out or a revoked team membership takes effect with the next reconnect (≤ stream duration). |
| Limiter | Every open stream holds a PHP worker, so streams are limited (refused streams get `429` with `Retry-After` and hold no worker): **stream starts** (connects, reconnects, reloads) per user and minute: `max(10, live.max_streams_per_user × (⌈60 / live.stream_seconds⌉ + 1))` – 16 with the defaults – and five times that per client network (IPv4 address / IPv6 /64); **one slot per user and browser tab** (`nx_live_streams`): a newer stream of the same tab takes the slot over (the old one ends at its next tick) only when the slot is at least 5 s old, so a loop of requests for one tab gets no further streams; at most `live.max_streams_per_user` (default 4) **tabs per user**; at most `live.max_streams_total` (default 50) **open streams in total** (unexpired slots of all users; a takeover adds none). Slots expire on their own when a worker dies. The bookkeeping of a user is serialized with a named database lock per user (`GET_LOCK`, 1 s; on timeout the stream is refused), not with a row lock on the user. |
| Fallback | Without JavaScript the pages work as before (normal page loads). Without `EventSource` or with `live.sse_enabled` off (the stream answers `204`), `live.js` polls `/live/status` every `live.poll_seconds` (default 30 s). When a stream is refused, `live.js` tries once more after 6 s (a reload of the tab may still hold its slot) and then polls. |

### Power state

The stream shows the last power state the panel has seen (`nx_service_live_state`), recorded when a service page reads the live status from the remote system, after a power action ("starting"/"stopping") and by the game server console relay (Wings status events). Observed states are shown for 15 minutes, starting/stopping for 2 minutes; older values are hidden (unknown).

### PHP-FPM and reverse proxy

* **Every open stream holds one PHP-FPM worker** for up to `live.stream_seconds`. Size `pm.max_children` for the expected number of open service pages (each tab of a signed-in user with a service page holds at most one worker, at most `live.max_streams_per_user` per user) and keep `live.max_streams_total` (default 50) well below it, so normal page requests always find a free worker; or lower the stream duration. With few workers switch streams off (`live.sse_enabled`) – the pages then poll `/live/status` every `live.poll_seconds`, which needs no long-running worker.
* Keep `live.stream_seconds` below `request_terminate_timeout` (PHP-FPM), `max_execution_time` (the stream raises its own limit to the stream duration + 15 s) and the proxy read timeout (nginx `proxy_read_timeout`/`fastcgi_read_timeout`, default 60 s).
* nginx honours `X-Accel-Buffering: no`; with Apache `mod_proxy_fcgi` set `flushpackets=on` for the PHP handler, and disable response compression for `text/event-stream` if a compression module buffers it.
* HTTP/1.1 browsers allow six connections per host; one stream per tab stays well below that.

### Front end

`public/assets/js/live.js` (loaded on signed-in pages through `resources/views/live/_head.twig`) starts only on pages with elements carrying `data-live-service="<id>"`:

* `data-live-field="status"` – a status badge (text and `badge-*` class are replaced),
* `data-live-field="power"` – the power indicator (`resources/views/live/_power.twig`),
* `data-live-field="tasks"` – the task box (`resources/views/live/_tasks.twig`); with `data-live-reload="<status>"` the page reloads when the status leaves the rendered value or a task ends.

Other pages (service lists, dashboard) can opt in by adding the same attributes. All texts arrive translated and are inserted with `textContent`; the pulse animation is off with `prefers-reduced-motion`.

On the redesigned service page the status badge and the power dot sit inside the page title (`.ui-page-title`), the task box below the header; the attributes above, the `badge-*` classes and the `live-dot` markup are unchanged, so `live.js` needs no page-specific selectors. The game console page and the resource graphs render the shared page header with breadcrumbs (`console.twig`, `game_console.twig`, `graphs.twig` pass `back_url: null`; the admin pages keep their back link); the console markup (`[data-game-console]`, `data-signal`, `data-confirm-text`) and `game-console.js` are unchanged.

## Task progress

Long tasks are shown with a progress bar and text, e.g. "Ihr Server wird eingerichtet … · Server wird konfiguriert · 60 %", on the customer service page and the admin service page (`/admin/services/{id}`, stream `/admin/services/{id}/live/stream` and `/live/status`, permission `services.view`, only that service). The bar is a native `<progress>` element (rendered by the server, works without JavaScript, no inline styles) and is updated through the live stream.

`Nebrix\Live\TaskProgress` derives every task from data the panel stores anyway – it never asks the remote systems:

| Task | Source | Phases (percent) |
|---|---|---|
| Setup, reinstall, backup restore (Proxmox) | `nx_services.status` + `remote.step` of the Proxmox state machine; *reinstall* when the service was provisioned before, *restore* for the `restore*` steps | queued (0) → old installation removed (10) → template copied (KVM, 30) / container created (LXC, 40) → configured (60) → starting (85) → finishing (95); restore: backup restored (35) → configuration applied (70) → starting (85) |
| Setup of other services (Pterodactyl, Plesk, …) | service status | queued (0) → running (indeterminate) |
| Snapshot create / delete / rollback | `nx_server_snapshot_tasks` (status, rollback phase) | queued (0) → running (create/delete indeterminate; rollback: reset 35 → server stopped 60 → configuration applied, starting 90) |
| Package change | `nx_service_changes` | waiting for the payment / scheduled for the end of the term / being applied (50) |
| Backup (Proxmox, Pterodactyl), backup restore (Pterodactyl) | `nx_service_tasks` | running (indeterminate) until the scheduler sees the end |

States: `queued`, `running`, `finishing` (last phase), `waiting`, `scheduled`.

### Followed backups (`nx_service_tasks`)

Backups and Pterodactyl restores have no local state machine. When one is started through the service actions (customer or staff), a row is recorded; the scheduler task **`live.tasks`** (every minute) asks the remote system whether it has finished: Proxmox – the status of the vzdump task (`remote.backup_upid`); Pterodactyl – whether a backup of the server is still incomplete, and whether the server still reports `restoring_backup` (Client API `GET /api/client/servers/{id}`). Rows end as `done`, `failed` or – after 6 hours or when the service is no longer active – `expired`; a remote error leaves the row running until the next check. **`live.cleanup`** (hourly) removes expired stream slots and finished rows older than 30 days. Tested against the Proxmox and Pterodactyl fakes only.

## Game server console (Pterodactyl)

Customers open **Server console** on their game server page (`/services/{id}/game-console`), staff on the admin service page (`/admin/services/{id}/game-console`, permission `services.manage`). The page shows the live log (with ANSI colours) and – with the manage permission – a command line, power buttons (start, restart, stop, kill) and reconnects automatically.

| Who | Log | Commands and power signals |
|---|---|---|
| Owner (customer group may manage services) | yes | yes |
| Team member with `services.view` | yes | no (read-only) |
| Team member with `services.manage` | yes | yes, if the owner's customer group may manage services |
| Staff with `services.manage` | yes | yes |

These rights apply for as long as the console is open, not only when it is opened: the console proxy re-checks them (see *Flow and security*, step 5).

### Requirements

* The Pterodactyl integration needs the **client API key** of an admin account (`ptlc_…`, *Admin → Integrations → Pterodactyl*, stored encrypted; Pterodactyl 1.x and 2.x). Application keys cannot open console sockets. Treat the key like a root credential: Wings attributes console commands to that account in Pterodactyl's activity log (the panel's own audit log records the panel user).
* The console proxy must run (`bin/nebrix console:proxy`, see INTEGRATIONS.md → *Console (noVNC)*); it serves VNC and game consoles on the same `CONSOLE_WS_URL`.
* The panel host must reach the Wings nodes (port 8080 by default) – the browser does not. Wings does **not** need the panel's origin in `allowed_origins`: the proxy sends the Origin of the Pterodactyl panel itself.

### Flow and security

1. `POST /services/{id}/game-console/session` (own or shared service with `services.view`, 10 per 5 minutes per user, audit-logged as `service.game_console_opened`) fetches `GET /api/client/servers/{identifier}/websocket` with the client API key. The returned socket URL is checked (`wss://host:port/api/servers/<uuid>/ws`; host through the URL guard like every integration address, IP pinned, `ws://` only with `INTEGRATIONS_ALLOW_HTTP`), TLS verification follows the integration. Socket address and token are stored **encrypted** in a single-use console session (`nx_console_sessions`, 60 s); the browser only receives the proxy URL with a random 256-bit token.
2. The proxy checks the `Origin` (must be `APP_URL`), redeems the token once, connects to Wings with `Origin: <Pterodactyl panel URL>` and authenticates with the token itself. All limits of the console proxy apply (connections per IP and user, lifetime, buffers).
3. The proxy filters every message (`Nebrix\RemoteConsole\PterodactylConsoleFilter`): from the browser only `send logs`, `send stats` and – with the manage permission – `send command` (one line, ≤ 500 characters, no control characters) and `set state` (`start`, `stop`, `restart`, `kill`); `auth` messages from the browser are dropped. Commands and power signals are rate-limited (`live.console_commands_per_minute`, default 30 per user and minute in the proxy process) and audit-logged (`service.game_console_command` with the first 200 characters, `service.game_console_power`); without an audit entry nothing is sent. From Wings only console/install output, status, stats and daemon messages pass (re-encoded). `install output` and the details of `daemon error` are admin-only events, which Wings sends because the client API key belongs to a root administrator: they reach staff consoles only; customer consoles get no installation log and `daemon error` without details (the page shows "The game server reported an error. If this persists, please contact our support."). Token events are answered by the proxy with a fresh token (it calls the Pterodactyl API again – synchronously, like the VNC upstream connect). Fragmented, binary or oversized browser frames end the session.
4. Status events from Wings update the power state of the live status (`nx_service_live_state`).
5. **Permissions are re-checked while the console runs** (`Nebrix\Live\GameConsole::rights()`). The console session is bound to the panel user and the granted mode (customer or staff – staff sessions come from `/admin/services/{id}/game-console/session` –, log only or commands). The proxy checks again before every command and power signal, before every token refresh and at least every 2 minutes, also without traffic (the proxy ticks the filter on every pass of its event loop): the user is still active, the game server is still active with a console, and – staff – the role still has `services.manage`, or – customers – the service is their own or still shared with `services.view` (commands: `services.manage` and the owner's customer group may manage services). Without access the session ends at once: no new Wings token is fetched, nothing more is relayed, the page shows "Your access to this server console has ended." and does not reconnect. Lost manage rights make the session read-only for good (the page disables the command line); a session never gets more than was granted when it was opened. A failed check ends the session (fail closed).
6. A game console session lasts at most **2 hours** (`GameConsole::MAX_LIFETIME_SECONDS`; the proxy's `CONSOLE_MAX_LIFETIME`, default 4 h, still applies to all consoles). The page then reconnects by itself with a new session, which is checked like a new one.

The page escapes all output (`textContent`); ANSI colour codes become CSS classes, other escape sequences are removed. **Tested against a mock only:** a fake Pterodactyl API (`FakeHttp`) and a fake Wings socket (`tests/Support/ws_wings_server.php`) – never against a real panel or node.

## "Play now" (game servers)

Active game servers get a **Play now** section at the top of their service page: the game's cover (while the game is active) and name, the **server address** (`<alias or IP>:<port>` of the server's primary allocation) with a copy button, and – when the game has a status query – the current status, players (`7 / 20`), version, ping and the message of the day. The console button lives in the same section.

* **Address:** read once from Pterodactyl (Application API `GET /api/application/servers/{id}?include=allocations`, the allocation with the server's `allocation` ID) and kept in the service's remote state (`allocation_ip`, `allocation_alias`, `allocation_port`). A failed lookup is retried after 5 minutes at the earliest.
* **Status query** (per game, **Admin → Games → Play now**): *Minecraft (Server List Ping)* over TCP (Java Edition 1.7+) or *Steam / Source (A2S_INFO)* over UDP including the challenge answer (Rust, ARK, Valheim, Counter-Strike, Garry's Mod, …; split answers are not supported). **Query port offset**: query port = game port + offset (e.g. `1` for Valheim, `0` for Minecraft). Games without a protocol show the address only.
* **Safety:** the panel queries only the service's own allocation as recorded from Pterodactyl – never a host from the request (no SSRF). The IP (or, for `0.0.0.0` allocations, the alias) passes the URL guard: cloud metadata, link-local, multicast and unspecified ranges are refused, loopback only with `INTEGRATIONS_ALLOW_LOOPBACK`. Timeout 1.5 s for the whole exchange, answers are size-limited and parsed with bounds checks; results – also "not reachable" – are cached for 30 s (`nx_cache`), so page views and the 30-second refresh of the page do not multiply queries. Texts from the game server (version, MOTD) are stripped of formatting/control characters and escaped by the template.
* **Requests:** the page renders the cached result; `public/assets/js/game-panel.js` loads `GET /services/{id}/play-status` (own and shared services with `services.view`, 60 requests per minute and user) and refreshes it every 30 s while the page is visible.

**Tested against local fake servers only** (`tests/Support/game_query_server.php`: Minecraft TCP and A2S UDP with challenge, malformed, split, silent and oversized answers) and the Pterodactyl API fake.

## Mod and plugin installer (Minecraft, Modrinth)

Owners and team members with the manage permission (customer group permitting) find **Mods & plugins** on their Minecraft server (`/services/{id}/mods`): search Modrinth (or list the most popular projects), install with one click, see and remove what was installed through the panel. View-only members and other customers get `404`.

### Setup

* **Admin → Games → Mods & plugins (Minecraft):** switch the installer on for the game, choose the **server software** (Paper, Purpur, Spigot, Bukkit, Folia → `plugins/`; Fabric, Quilt, Forge, NeoForge → `mods/`) and optionally the **Minecraft version**. Without a version the panel reads `MINECRAFT_VERSION` (or `MC_VERSION`, `VERSION`, `GAME_VERSION`) from the server's startup variables (Client API, cached 10 minutes); `latest` or an unknown value searches without a version filter.
* The Pterodactyl integration needs the client API key (as for the console).
* Settings: `live.mods_transfer` (`upload` default / `pull`), `live.mods_max_mb` (50), `live.modrinth_user_agent` (descriptive User-Agent without personal data – Modrinth asks for one).

### How it works

* **Search:** `GET https://api.modrinth.com/v2/search` with the facets *loader* (compatible loaders: Paper also finds Spigot and Bukkit plugins, Purpur Paper plugins, Quilt Fabric mods), *server side required/optional* (client-only mods such as shaders are excluded) and *version*. Results are cached for 10 minutes; 30 searches per minute and user. No icons are loaded (no requests from the customer's browser to third parties); project links open modrinth.com.
* **Install** (10 per 10 minutes and server, audit-logged as `service.mod_installed`): the panel asks `GET /v2/project/{id}` (client-only projects are refused) and `GET /v2/project/{id}/version` for the loaders and version, takes the newest **release** (else the newest version) and its primary `.jar`. Only files on `https://cdn.modrinth.com/data/<project>/versions/<version>/…` with a safe file name and a SHA-512 from Modrinth are accepted.
  * `upload` (default): the panel downloads the file from the CDN (size limit), **verifies the SHA-512** and writes it with `POST /api/client/servers/{id}/files/write?file=/plugins/<file>`. A mismatch installs nothing.
  * `pull`: Wings downloads the CDN URL itself (`POST …/files/pull`); the panel cannot check the checksum (shown as "Downloaded by the node"). If the node forbids remote downloads (HTTP 4xx), the panel falls back to `upload`.
  * Required dependencies are not installed automatically; the customer is told to install them as well.
* **Installed files** are recorded in `nx_service_mods` (project, version, file, SHA-512, verified). Only these can be removed (`POST …/files/delete` in `plugins/` or `mods/`; audit `service.mod_removed`); files uploaded otherwise are never touched. Changes take effect after a server restart.
* Only the fixed hosts `api.modrinth.com` and `cdn.modrinth.com` are contacted, through the URL guard with the resolved IP pinned, without redirects and with timeouts; project/version IDs are validated before they are placed into paths; directory and file names sent to Pterodactyl are validated (no traversal).

**Tested against mocks only** (`FakeHttp` for Modrinth API/CDN and the Pterodactyl Client API); neither the real Modrinth API nor a real panel/node was contacted. Before going live, install one plugin on a test server and check that `plugins/` (or `mods/`) receives the file.
