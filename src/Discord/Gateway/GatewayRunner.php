<?php

declare(strict_types=1);

namespace Nebrix\Discord\Gateway;

use Closure;
use Nebrix\Core\Container;
use Nebrix\Database\Connection;
use Nebrix\Discord\Bot\BotHandlers;
use Nebrix\Discord\Bot\BotState;
use Nebrix\Discord\Bot\BotTokenStatus;
use Nebrix\Discord\Bot\GatewayEventHandler;
use Nebrix\Discord\Bot\PresenceProvider;
use Nebrix\Integration\Discord\DiscordClient;
use Nebrix\Integration\IntegrationException;
use Nebrix\Settings\SettingsRepository;
use Psr\Log\LoggerInterface;

/**
 * The long-running gateway worker behind bin/nebrix discord:gateway: waits
 * while the gateway is switched off, connects, resumes after network
 * errors (backoff up to a minute), stops reconnecting after a fatal close
 * (bad token, intents) until the settings change. Events of other servers
 * never reach the handlers.
 *
 * With a deadline (cron mode for hosting without a process supervisor, e.g.
 * Plesk scheduled tasks) the worker ends at the deadline without ending the
 * Discord session and stores it; the next run resumes it, and Discord
 * replays the events of the gap.
 */
final class GatewayRunner
{
    /** @var (Closure(): GatewayTransport)|null */
    private ?Closure $transportFactory = null;

    public function __construct(
        private readonly Container $container,
        private readonly SettingsRepository $settings,
        private readonly DiscordClient $client,
        private readonly BotState $state,
        private readonly Connection $db,
        private readonly LoggerInterface $logger,
        private readonly BotTokenStatus $tokenStatus,
    ) {
    }

    /** Tests replace the WebSocket with a scripted transport. */
    public function useTransport(Closure $factory): void
    {
        $this->transportFactory = $factory;
    }

    /** How long a stored session is tried for a resume (Discord keeps it a few minutes). */
    public const HANDOVER_TTL = 300;

    /**
     * @param Closure(): bool $shouldStop
     * @param Closure(float): void $sleep
     * @param float|null $deadline microtime at which a cron-started worker hands over to the next run
     */
    public function run(Closure $shouldStop, Closure $sleep, ?float $deadline = null): void
    {
        $backoff = 1.0;
        $session = null;
        $sessionKey = '';
        $mode = GatewaySession::IDENTIFY;
        $fatalKey = null;
        $handover = $deadline !== null;
        if ($handover) {
            $signal = $shouldStop;
            $shouldStop = static fn (): bool => $signal() || microtime(true) >= $deadline;
            $wait = $sleep;
            $sleep = static function (float $seconds) use ($wait, $deadline): void {
                $wait(max(0.0, min($seconds, $deadline - microtime(true))));
            };
        }

        while (!$shouldStop()) {
            $this->db->ensureAlive();
            $this->settings->flush();
            $token = $this->settings->string('discord.bot_token');
            $key = $this->settingsKey();
            if (!$this->settings->bool('discord.gateway_enabled') || $token === '' || $this->settings->string('discord.guild_id') === '') {
                $this->state->set('gateway.connection', 'off');
                if ($handover) {
                    // Scheduled run: the next one checks again in a minute.
                    return;
                }
                $sleep(30.0);
                continue;
            }
            if ($fatalKey === $key) {
                // Refused by Discord with these settings: wait until an admin changes them.
                $sleep(30.0);
                continue;
            }
            if ($session === null || $sessionKey !== $key) {
                $session = $this->session($token);
                $sessionKey = $key;
                $mode = $this->takeOver($session, $key) ? GatewaySession::RESUME : GatewaySession::IDENTIFY;
            }

            try {
                $url = $this->client->gatewayBot($token)['url'];
            } catch (IntegrationException $exception) {
                $this->state->set('gateway.connection', 'disconnected');
                $this->state->set('gateway.error', mb_substr($exception->getMessage(), 0, 300));
                if ($exception->httpStatus() === 401) {
                    $this->tokenStatus->refused('gateway', $token);
                    $fatalKey = $key;
                    continue;
                }
                $sleep($backoff);
                $backoff = min(60.0, $backoff * 2);
                continue;
            }

            $this->state->set('gateway.connection', 'connecting');
            $started = microtime(true);
            $mode = $session->run($url, $mode === GatewaySession::RESUME, $shouldStop, function () use ($key): bool {
                $this->settings->flush();

                return $this->settings->bool('discord.gateway_enabled') && $this->settingsKey() === $key;
            }, $handover ? 4000 : 1000);
            if ($mode === GatewaySession::STOPPED) {
                if ($handover && ($export = $session->export()) !== null) {
                    $this->db->ensureAlive();
                    $this->state->set('gateway.resume', (string) json_encode($export + ['key' => $key, 'saved_at' => time()]));
                    $this->state->set('gateway.connection', 'handover');

                    return;
                }
                break;
            }
            if ($mode === GatewaySession::FATAL) {
                if ($session->fatalCode() === 4004) {
                    $this->tokenStatus->refused('gateway', $token);
                }
                $fatalKey = $key;
                $this->logger->error('Discord gateway refused the connection', ['reason' => $session->fatalReason()]);
                continue;
            }
            // A connection that lasted a while resets the backoff.
            $backoff = microtime(true) - $started > 60 ? 1.0 : min(60.0, $backoff * 2);
            $sleep($mode === GatewaySession::IDENTIFY ? max(1.0, $backoff) : $backoff);
        }
        $this->db->ensureAlive();
        if (!$handover) {
            $this->state->set('gateway.connection', 'stopped');
        } elseif ($this->state->get('gateway.connection') !== 'off') {
            // The next scheduled run continues.
            $this->state->set('gateway.connection', 'handover');
        }
    }

    /**
     * Resumes the session a previous cron run stored (same settings, not too
     * old). The stored session is used once.
     */
    private function takeOver(GatewaySession $session, string $key): bool
    {
        $stored = $this->state->get('gateway.resume');
        if ($stored === null) {
            return false;
        }
        $this->state->set('gateway.resume', null);
        $data = json_decode($stored, true);
        if (!is_array($data) || ($data['key'] ?? null) !== $key || !is_int($data['saved_at'] ?? null) || time() - $data['saved_at'] > self::HANDOVER_TTL) {
            return false;
        }

        return $session->import($data);
    }

    /** Settings that need a new connection when they change. */
    private function settingsKey(): string
    {
        return hash('sha256', $this->settings->string('discord.bot_token') . '|' . $this->settings->string('discord.guild_id') . '|' . (int) $this->settings->bool('discord.message_content'));
    }

    /** Intents of all registered handlers, plus guilds. */
    public function intents(): int
    {
        $intents = GatewaySession::INTENT_GUILDS;
        foreach ($this->handlers() as $handler) {
            $intents |= $handler->intents();
        }
        if ($this->settings->bool('discord.message_content')) {
            $intents |= GatewaySession::INTENT_MESSAGE_CONTENT;
        } else {
            $intents &= ~GatewaySession::INTENT_MESSAGE_CONTENT;
        }

        return $intents;
    }

    /**
     * Hands an event of the configured server to the handlers that want it.
     *
     * @param array<string, mixed> $data
     */
    public function dispatch(string $event, array $data): void
    {
        if (!isset($data['guild_id']) || (string) $data['guild_id'] !== $this->settings->string('discord.guild_id')) {
            return;
        }
        foreach ($this->handlers() as $handler) {
            if (in_array($event, $handler->events(), true)) {
                $this->db->ensureAlive();
                // Settings changed in the admin area apply to the next event.
                $this->settings->flush();
                $handler->handle($event, $data);
            }
        }
    }

    /**
     * The fixed status text, else the first provider with a value.
     *
     * @return array{text: string, status: string}|null
     */
    public function presence(): ?array
    {
        $this->settings->flush();
        $text = trim($this->settings->string('discord.presence_text'));
        if ($text !== '') {
            return ['text' => $text, 'status' => 'online'];
        }
        foreach (BotHandlers::presence() as $class) {
            $provider = $this->container->get($class);
            if ($provider instanceof PresenceProvider) {
                $this->db->ensureAlive();
                $presence = $provider->presence();
                if ($presence !== null) {
                    return $presence;
                }
            }
        }

        return null;
    }

    private function session(#[\SensitiveParameter] string $token): GatewaySession
    {
        return new GatewaySession(
            $this->transportFactory !== null ? ($this->transportFactory)() : new WebSocketTransport(),
            $token,
            $this->intents(),
            $this->dispatch(...),
            $this->presence(...),
            function (string $name, ?string $value): void {
                $this->state->set($name, $value);
                if ($name === 'gateway.connection' && $value === 'connected' && $this->tokenStatus->isRefused()) {
                    // Discord accepted the token (READY): role syncs and messages continue.
                    $this->tokenStatus->clear();
                }
            },
            static fn (): float => microtime(true),
            $this->logger,
        );
    }

    /**
     * @return list<GatewayEventHandler>
     */
    private function handlers(): array
    {
        $handlers = [];
        foreach (BotHandlers::gateway() as $class) {
            $handler = $this->container->get($class);
            if ($handler instanceof GatewayEventHandler) {
                $handlers[] = $handler;
            }
        }

        return $handlers;
    }
}
