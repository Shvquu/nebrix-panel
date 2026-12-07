<?php

declare(strict_types=1);

namespace Nebrix\Controller\Discord;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Discord\Bot\BotContext;
use Nebrix\Discord\Bot\BotState;
use Nebrix\Discord\Bot\Interaction;
use Nebrix\Discord\Bot\InteractionDispatcher;
use Nebrix\Discord\Bot\InteractionResponse;
use Nebrix\Discord\Bot\InteractionVerifier;
use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Settings\SettingsRepository;

/**
 * POST /discord/interactions – the "Interactions endpoint URL" of the
 * Discord application. Authenticated by the Ed25519 signature of every
 * request (no session, no CSRF token); each interaction is answered once.
 *
 * When the URL is saved in the developer portal, Discord sends a signed
 * PING (answered with PONG) and a request with a wrong signature (must be
 * refused with 401). Both work as soon as the public key is saved, also
 * while the commands are still switched off. The outcome of the last
 * requests is shown in Admin → Discord.
 */
final class InteractionController extends Controller
{
    private const MAX_BODY = 256 * 1024;

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly InteractionDispatcher $dispatcher,
        private readonly BotState $state,
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly BotContext $context,
    ) {
    }

    public function handle(Request $request): Response
    {
        $publicKey = trim($this->settings->string('discord.public_key'));
        if ($publicKey === '') {
            $this->state->set('endpoint.refused', 'no public key saved in the settings');

            return Response::json(['error' => 'not found'], 404);
        }
        $body = $request->body();
        if (strlen($body) > self::MAX_BODY) {
            return Response::json(['error' => 'payload too large'], 413);
        }
        // Discord checks that forged requests are refused with exactly 401 –
        // therefore no rate limit answer (429) before this check.
        $refusal = InteractionVerifier::refusal($publicKey, $request->header('X-Signature-Ed25519'), $request->header('X-Signature-Timestamp'), $body, $this->clock->now()->getTimestamp());
        if ($refusal !== null) {
            $this->state->set('endpoint.refused', $refusal);

            return Response::json(['error' => 'invalid request signature'], 401);
        }

        $payload = json_decode($body, true);
        if (!is_array($payload) || !Interaction::isSnowflake((string) ($payload['id'] ?? ''))) {
            return Response::json(['error' => 'invalid payload'], 400);
        }
        $interaction = Interaction::fromPayload($payload);
        $this->state->set('endpoint.verified', $interaction->type === Interaction::PING ? 'ping' : 'interaction');

        // The verification ping of the developer portal: no side effects, may come again.
        if ($interaction->type === Interaction::PING) {
            return Response::json(InteractionResponse::pong()->toArray());
        }

        // A signed request is answered once (replay protection).
        $fresh = $this->db->run('INSERT IGNORE INTO `nx_discord_interactions` (`id`, `received_at`) VALUES (?, ?)', [$interaction->id, $this->clock->nowString()])->rowCount();
        if ($fresh === 0) {
            return Response::json(['error' => 'already answered'], 409);
        }

        if ($this->settings->bool('system.maintenance_mode')) {
            return Response::json(InteractionResponse::message($this->context->t($interaction, 'The panel is in maintenance mode. Please try again later.'))->toArray());
        }
        if (!$this->settings->bool('discord.commands_enabled')) {
            return Response::json(InteractionResponse::message($this->context->t($interaction, 'The bot commands are switched off at the moment.'))->toArray());
        }

        return Response::json($this->dispatcher->dispatch($interaction)->toArray());
    }
}
