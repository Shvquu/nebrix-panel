# Changes – live area (live status and game server comfort)

Documentation: `DOCUMENTATION/LIVE_AND_GAMES.md`.

## User-visible changes

* **Live status** on the customer service page: status badge, pulsing power indicator and the box of open tasks update without a reload (server-sent events, polling fallback); the page reloads itself when a setup/reinstall/restore or another task ends.
* **Task progress** (customer and admin service page): setup, reinstall, backup restore, snapshot create/rollback/delete, package changes and backups show a progress bar with phase and percentage where known (Proxmox steps, snapshot rollback phases), updated live.
* **Game server console** (customers: `/services/{id}/game-console`, staff: `/admin/services/{id}/game-console`): live log with colours, commands and power buttons (manage permission; view = read-only), reconnect; relayed through the console proxy with the Pterodactyl client API (Wings token never reaches the browser).
* **"Play now"** on game server pages: game cover/name, server address of the primary allocation with copy button, status, players, version, ping and MOTD from a server-side status query (Minecraft Server List Ping / Steam A2S_INFO), configured per game in the game catalog (status query, query port offset).
* **Mods & plugins** for Minecraft servers (`/services/{id}/mods`, manage permission): Modrinth search filtered by the server's software and version, one-click install of the newest release into `plugins/` or `mods/` (SHA-512 checked when the panel transfers the file), list and removal of the files installed through the panel. Configured per game (installer on/off, server software, Minecraft version).

## Migrations

* `2026_11_30_000120_create_live_status_tables` – tables `nx_live_streams` (stream slots per user and tab) and `nx_service_live_state` (last known power state per service).
* `2026_11_30_000121_create_service_tasks` – table `nx_service_tasks` (backups/restores followed by the scheduler).
* `2026_11_30_000122_add_game_query_settings` – columns `nx_games.query_protocol`, `nx_games.query_port_offset`. Service remote state additionally stores `allocation_ip`, `allocation_alias`, `allocation_port` (JSON, no schema change).
* `2026_11_30_000123_create_service_mods` – columns `nx_games.mods_enabled`, `nx_games.mod_loader`, `nx_games.mod_game_version`; table `nx_service_mods` (files installed through the panel).

## Settings (`config/settings/live.php`, group `live`, page System)

* `live.sse_enabled` (default on), `live.stream_seconds` (25), `live.poll_seconds` (30), `live.max_streams_per_user` (4), `live.console_commands_per_minute` (30, read by the console proxy at start), `live.mods_transfer` (`upload`), `live.mods_max_mb` (50), `live.modrinth_user_agent`.

## Routes (`config/routes/live.php`)

* `GET /live/stream`, `GET /live/status` (auth, verified).
* `GET /admin/services/{id}/live/stream`, `GET /admin/services/{id}/live/status` (auth, staff, permission:services.view).
* `GET /services/{id}/game-console`, `POST /services/{id}/game-console/session` (auth, verified; controller checks own/shared + view/manage).
* `GET /admin/services/{id}/game-console`, `POST /admin/services/{id}/game-console/session` (auth, staff, permission:services.manage).
* `GET /services/{id}/play-status` (auth, verified; own/shared with services.view).
* `GET /services/{id}/mods`, `POST /services/{id}/mods/install`, `POST /services/{id}/mods/{mod}/remove` (auth, verified; own/shared with services.manage, customer group permitting).

## Scheduler tasks

* `live.tasks` (every minute) – asks Proxmox/Pterodactyl whether followed backups/restores have finished.
* `live.cleanup` (hourly) – removes expired stream slots and finished task rows older than 30 days.

## Audit log actions

* `service.game_console_opened`, `service.game_console_opened_by_staff`, `service.game_console_command`, `service.game_console_power`, `service.mod_installed`, `service.mod_removed`.

## Permissions

* No new permissions. Team members need `services.view` for a shared service to appear in the stream.

## Shared files touched

* `src/Http/Response.php` – `Response::stream()` / `streamProducer()` (streamed body, sent after the pipeline).
* `src/Http/Middleware/StartSession.php` – `GET` with `Accept: text/event-stream` is session-read-only (no flash aging, no save/touch).
* `src/Provisioning/ServiceActionRunner.php` – records "starting"/"stopping" after power actions and starts following backups/restores (optional `PowerState`/`TrackedTasks` dependencies).
* `src/Scheduler/Scheduler.php` – `LiveTasks` dependency and `...$this->live->tasks()`.
* `src/Integration/Pterodactyl/PterodactylClient.php` – `serverStatus()` (Client API server state), `websocket()` (console socket + token), `startupVariables()`, `pullFile()`, `writeFile()`, `deleteFile()` (validated directory/file names).
* `src/Integration/IntegrationType.php` – help text of the Pterodactyl client API key.
* `src/RemoteConsole/ConsoleSessions.php` – generic `issue()`; `redeem()` also returns `protocol`, `options`, `client_ip` (VNC unchanged).
* `src/RemoteConsole/WebSocketProxy.php` – optional message filters (`RelayFilter`) for non-raw protocols (VNC relay unchanged; a filtered protocol without filter is refused).
* `src/Console/Command/ConsoleProxyCommand.php` – passes the game console filter factory.
* `src/Game/GameRepository.php` (writable columns), `src/Controller/Admin/GameController.php` (validation, audit) and `resources/views/admin/games/form.twig` (one include of `live/_game_form.twig`) – status query settings of a game.
* `src/Controller/Admin/ServiceController.php` + `resources/views/admin/services/show.twig` – live badge, power indicator, progress box.
* `src/Controller/Customer/ServiceController.php` – `live_state` for the page; records the power state read by `show()`.
* `src/Controller/Admin/SettingsController.php` – settings group `live` on the System page.
* `resources/views/layouts/base.twig` – one include line (`live/_head.twig`).
* `resources/views/customer/services/show.twig` – live attributes on the status badge, power indicator and task box include.

## Tested against fakes only

* Following backups/restores (Proxmox task status, Pterodactyl backups list and server state).
* Game server console: Pterodactyl client API (`FakeHttp`) and Wings console socket (`tests/Support/ws_wings_server.php`); checked end to end in a browser against the fakes and the real console proxy process.
* Status queries: local fake Minecraft/A2S servers (`tests/Support/game_query_server.php`).
* Mod installer: Modrinth API and CDN and the Pterodactyl file endpoints (`FakeHttp`); the real Modrinth API was never called.

## Limitations

* Power states are only as fresh as the last page view, power action or open console (no remote polling).
* Game console: the command rate limit lives in the console proxy process (per process, reset on restart); token renewal is a synchronous API call inside the proxy loop; Wings attributes commands to the admin account of the client API key.
* Status queries: A2S split answers and Minecraft Bedrock/legacy (pre-1.7) pings are not supported; games whose query port is not "game port + offset" cannot be queried.
* Mod installer: required dependencies are not installed automatically; updates mean installing again (the record is replaced); Wings' handling of missing `plugins/`/`mods/` directories and of binary uploads through `files/write` was not verified on a real node.

## Notes for merging

* INTEGRATIONS.md → Pterodactyl: the client API key now also enables the server console (via `console:proxy`, panel host must reach Wings, no Wings `allowed_origins` change needed) and the mod installer; the console proxy serves VNC and game consoles.
* GAMES.md → game fields: *Play now* (status query, query port offset) and *Mods & plugins* (installer, server software, Minecraft version).
* Other areas can show live status by adding `data-live-service="<id>" data-live-field="status|power|tasks"` to their markup (e.g. service list cards); `live.js` is loaded on all signed-in pages and only starts when such elements exist.
* Test results at the end of this round: full suite green on PHP 8.3 and 8.4 (750 tests, 9 skipped as before), PHPStan clean.
