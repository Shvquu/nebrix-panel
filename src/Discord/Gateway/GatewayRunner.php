<?php

declare(strict_types=1);

namespace Nebrix\Discord\Gateway;

use Closure;
use Nebrix\Core\Container;
use Nebrix\Database\Connection;
use Nebrix\Discord\Bot\BotHandlers;
use Nebrix\Discord\Bot\BotState;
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
    ) {
    }

    /** Tests replace the WebSocket with a scripted transport. */
    public function useTransport(Closure $factory): void
    {
        $this->transportFactory = $factory;
    }

    /**
     * @param Closure(): bool $shouldStop
     * @param Closure(float): void $sleep
     */
    public function run(Closure $shouldStop, Closure $sleep): void
    {
        $backoff = 1.0;
        $session = null;
        $sessionKey = '';
        $mode = GatewaySession::IDENTIFY;
        $fatalKey = null;

        while (!$shouldStop()) {
            $this->db->ensureAlive();
            $this->settings->flush();
            $token = $this->settings->string('discord.bot_token');
            $key = $this->settingsKey();
            if (!$this->settings->bool('discord.gateway_enabled') || $token === '' || $this->settings->string('discord.guild_id') === '') {
                $this->state->set('gateway.connection', 'off');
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
                $mode = GatewaySession::IDENTIFY;
            }

            try {
                $url = $this->client->gatewayBot($token)['url'];
            } catch (IntegrationException $exception) {
                $this->state->set('gateway.connection', 'disconnected');
                $this->state->set('gateway.error', mb_substr($exception->getMessage(), 0, 300));
                if ($exception->httpStatus() === 401) {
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
            });
            if ($mode === GatewaySession::STOPPED) {
                break;
            }
            if ($mode === GatewaySession::FATAL) {
                $fatalKey = $key;
                $this->logger->error('Discord gateway refused the connection', ['reason' => $session->fatalReason()]);
                continue;
            }
            // A connection that lasted a while resets the backoff.
            $backoff = microtime(true) - $started > 60 ? 1.0 : min(60.0, $backoff * 2);
            $sleep($mode === GatewaySession::IDENTIFY ? max(1.0, $backoff) : $backoff);
        }
        $this->state->set('gateway.connection', 'stopped');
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
            fn (string $name, ?string $value) => $this->state->set($name, $value),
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
