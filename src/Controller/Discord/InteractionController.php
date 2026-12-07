<?php

declare(strict_types=1);

namespace Nebrix\Controller\Discord;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Discord\Bot\InteractionDispatcher;
use Nebrix\Discord\Bot\InteractionVerifier;
use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Security\RateLimiter;
use Nebrix\Settings\SettingsRepository;

/**
 * POST /discord/interactions – the "Interactions endpoint URL" of the
 * Discord application. Authenticated by the Ed25519 signature of every
 * request (no session, no CSRF token); each interaction is answered once.
 */
final class InteractionController extends Controller
{
    private const MAX_BODY = 256 * 1024;

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly InteractionDispatcher $dispatcher,
        private readonly RateLimiter $limiter,
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    public function handle(Request $request): Response
    {
        $publicKey = $this->settings->string('discord.public_key');
        if (!$this->settings->bool('discord.commands_enabled') || $publicKey === '') {
            return Response::json(['error' => 'not found'], 404);
        }
        $failures = 'discord-interaction-fail:' . RateLimiter::network($request->clientIp());
        if ($this->limiter->tooManyAttempts($failures, 30)) {
            return Response::json(['error' => 'too many requests'], 429);
        }
        $body = $request->body();
        if (strlen($body) > self::MAX_BODY) {
            return Response::json(['error' => 'payload too large'], 413);
        }
        // Discord checks that forged requests are refused with 401.
        if (!InteractionVerifier::verify($publicKey, $request->header('X-Signature-Ed25519'), $request->header('X-Signature-Timestamp'), $body, $this->clock->now()->getTimestamp())) {
            $this->limiter->hit($failures, 60);

            return Response::json(['error' => 'invalid request signature'], 401);
        }

        $payload = json_decode($body, true);
        if (!is_array($payload) || !Interaction::isSnowflake((string) ($payload['id'] ?? ''))) {
            return Response::json(['error' => 'invalid payload'], 400);
        }
        $interaction = Interaction::fromPayload($payload);

        // A signed request is answered once (replay protection).
        $fresh = $this->db->run('INSERT IGNORE INTO `nx_discord_interactions` (`id`, `received_at`) VALUES (?, ?)', [$interaction->id, $this->clock->nowString()])->rowCount();
        if ($fresh === 0) {
            return Response::json(['error' => 'already answered'], 409);
        }

        return Response::json($this->dispatcher->dispatch($interaction)->toArray());
    }
}
