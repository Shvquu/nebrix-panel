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
| Limiter | One stream per user and browser tab (`nx_live_streams`; a newer stream of the same tab takes the slot over and the old one ends at its next tick) and at most `live.max_streams_per_user` (default 4) tabs per user. Further tabs get `429` and poll instead. Slots expire on their own when a worker dies. |
| Fallback | Without JavaScript the pages work as before (normal page loads). Without `EventSource`, with `live.sse_enabled` off (the stream answers `204`) or when the stream is refused, `live.js` polls `/live/status` every `live.poll_seconds` (default 30 s). |

### Power state

The stream shows the last power state the panel has seen (`nx_service_live_state`), recorded when a service page reads the live status from the remote system, after a power action ("starting"/"stopping") and by the game server console relay (Wings status events). Observed states are shown for 15 minutes, starting/stopping for 2 minutes; older values are hidden (unknown).

### PHP-FPM and reverse proxy

* **Every open stream holds one PHP-FPM worker** for up to `live.stream_seconds`. Size `pm.max_children` for the expected number of open service pages (each tab of a signed-in user with a service page holds at most one worker, at most `live.max_streams_per_user` per user), or lower the stream duration. With few workers switch streams off (`live.sse_enabled`) – the pages then poll `/live/status` every `live.poll_seconds`, which needs no long-running worker.
* Keep `live.stream_seconds` below `request_terminate_timeout` (PHP-FPM), `max_execution_time` (the stream raises its own limit to the stream duration + 15 s) and the proxy read timeout (nginx `proxy_read_timeout`/`fastcgi_read_timeout`, default 60 s).
* nginx honours `X-Accel-Buffering: no`; with Apache `mod_proxy_fcgi` set `flushpackets=on` for the PHP handler, and disable response compression for `text/event-stream` if a compression module buffers it.
* HTTP/1.1 browsers allow six connections per host; one stream per tab stays well below that.

### Front end

`public/assets/js/live.js` (loaded on signed-in pages through `resources/views/live/_head.twig`) starts only on pages with elements carrying `data-live-service="<id>"`:

* `data-live-field="status"` – a status badge (text and `badge-*` class are replaced),
* `data-live-field="power"` – the power indicator (`resources/views/live/_power.twig`),
* `data-live-field="tasks"` – the task box (`resources/views/live/_tasks.twig`); with `data-live-reload="<status>"` the page reloads when the status leaves the rendered value or a task ends.

Other pages (service lists, dashboard) can opt in by adding the same attributes. All texts arrive translated and are inserted with `textContent`; the pulse animation is off with `prefers-reduced-motion`.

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
