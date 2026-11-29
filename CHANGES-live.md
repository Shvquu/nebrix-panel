# Changes – live area (live status and game server comfort)

Documentation: `DOCUMENTATION/LIVE_AND_GAMES.md`.

## User-visible changes

* **Live status** on the customer service page: status badge, pulsing power indicator and the box of open tasks update without a reload (server-sent events, polling fallback); the page reloads itself when a setup/reinstall/restore or another task ends.

## Migrations

* `2026_11_30_000120_create_live_status_tables` – tables `nx_live_streams` (stream slots per user and tab) and `nx_service_live_state` (last known power state per service).

## Settings (`config/settings/live.php`, group `live`, page System)

* `live.sse_enabled` (default on), `live.stream_seconds` (25), `live.poll_seconds` (30), `live.max_streams_per_user` (4).

## Routes (`config/routes/live.php`)

* `GET /live/stream`, `GET /live/status` (auth, verified).

## Permissions

* No new permissions. Team members need `services.view` for a shared service to appear in the stream.

## Shared files touched

* `src/Http/Response.php` – `Response::stream()` / `streamProducer()` (streamed body, sent after the pipeline).
* `src/Http/Middleware/StartSession.php` – `GET` with `Accept: text/event-stream` is session-read-only (no flash aging, no save/touch).
* `src/Provisioning/ServiceActionRunner.php` – records "starting"/"stopping" after power actions (optional `PowerState` dependency).
* `src/Controller/Customer/ServiceController.php` – `live_state` for the page; records the power state read by `show()`.
* `src/Controller/Admin/SettingsController.php` – settings group `live` on the System page.
* `resources/views/layouts/base.twig` – one include line (`live/_head.twig`).
* `resources/views/customer/services/show.twig` – live attributes on the status badge, power indicator and task box include.

## Tested against fakes only

* –

## Limitations

* Power states are only as fresh as the last page view, power action or open console (no remote polling).
