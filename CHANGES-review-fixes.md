# Changes: fixes from the security review (games, AI texts, Markdown)

## User-visible changes

* **Inactive games**: products of a deactivated game can no longer be ordered anywhere – store order page and order (404), cart (adding refused, existing items flagged, checkout refused), REST API (`GET /api/v1/products` no longer lists them, `GET /api/v1/products/{id}` and `POST /api/v1/orders` answer 404), and they are no longer offered for package changes (customers and staff) or resource changes of configured services. Existing services of the game keep running and renewing. New help text on the *Active* checkbox of the game form.
* **Game server provisioning**: the game's Docker image and environment are used only when the server gets the game's egg. A product with its own, different egg now gets only its own image and variables (the rest are the defaults of its egg) – before, the game's image and variables were mixed in. Help texts of the product and game forms updated.
* **AI texts**: requests are retried only after connection errors that happened before anything was sent, after 429 and after 5xx – never after a timeout while waiting for the answer. Failed requests without reported usage keep counting their reservation against the daily budget unless they certainly were not processed (never sent, or rejected with a 4xx answer). The reservation uses the UTF-8 byte length of the request (an upper bound of the input tokens) instead of characters / 3, so reservations are larger, especially for non-ASCII texts.
* **AI preview** (`POST /admin/ai/preview`): only while AI texts are switched on (with a key), at most 20,000 characters, 30 previews per staff member and minute.
* **Markdown** (blog, landing pages, newsletters, game pages, help center, AI previews): emphasis and headings are rendered in linear time; the output is unchanged.

## Migrations, tables, columns

None. `nx_ai_usage.reserved_tokens` is set to 0 when a request certainly was not processed (reservation released); otherwise it is kept and counts for the day while no usage is reported.

## Settings, permissions, routes, scheduler tasks, mail templates

None new. Rate-limit key `ai-preview:{user}` (30 per 60 s).

## Code

* `ProductRepository::GAME_ACTIVE`, `isOrderable()`, `gameActive()`; `orderable()`/`publicListing()` filter by the game; `OrderService` uses `isOrderable()` (also inside the order transaction); store/API `findOrderable()`; `ServiceChangeService` candidates and configured resources.
* `GameServerSettings::resolve()` (game image/environment only with the game's egg).
* `OpenAiProvider` (retry rules, `notSent()`), `AiException::$notProcessed`, `UsageLog::finish(..., $releaseReservation)` and `tokensToday()`, `TextGenerator::inputTokenBound()`.
* `AiTextController::preview()` (switch, size, rate limit); new `Nebrix\View\MarkdownEmphasis`; heading parsing in both renderers.

## Tested only against fakes

OpenAI (FakeHttp, cURL errors simulated with Guzzle `ConnectException`/`RequestException` and their handler context) and Pterodactyl (FakeHttp), as before.

## Limitations

* The help-center renderer still lets `*italic*` span a `<strong>` element improperly in rare inputs such as `**a *b** c*` (unchanged behaviour, not a security issue: only generated tags).
* Help-center link patterns stay bounded (labels 300, URLs 2,000 characters), i.e. linear with a constant factor.
* Package changes requested before the game was deactivated are still applied once paid (as for a deactivated product).
