<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot;

use Nebrix\Integration\Discord\DiscordClient;
use Nebrix\Integration\IntegrationException;
use Nebrix\Settings\SettingsRepository;
use PDOException;
use Psr\Log\LoggerInterface;

/**
 * Remembers that Discord refused the bot token (HTTP 401 / gateway close
 * 4004). While the saved token is the refused one, role syncs and message
 * deliveries are not attempted – before, every role sync was retried five
 * times every 30 minutes, filling the log. A new token (other hash), a
 * successful check in Admin → Discord or a successful gateway connection
 * clears it. Only a hash of the token is stored.
 */
final class BotTokenStatus
{
    private const STATE = 'token.refused';

    public function __construct(
        private readonly BotState $state,
        private readonly SettingsRepository $settings,
        private readonly DiscordClient $client,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Discord refused $token (or the saved token) in $where (role sync, messages, gateway). */
    public function refused(string $where, #[\SensitiveParameter] ?string $token = null): void
    {
        $token ??= $this->settings->string('discord.bot_token');
        if ($token === '' || $this->isRefused($token)) {
            return;
        }
        $this->logger->warning('Discord refused the bot token; role sync and messages pause until it is replaced or checked in Admin → Discord', ['where' => $where]);
        $this->state->set(self::STATE, self::hash($token) . '|' . mb_substr($where, 0, 60) . '|' . gmdate('Y-m-d H:i:s'));
    }

    /** Whether the saved token (or $token) is the one Discord refused. */
    public function isRefused(#[\SensitiveParameter] ?string $token = null): bool
    {
        $token ??= $this->settings->string('discord.bot_token');
        if ($token === '') {
            return false;
        }
        try {
            $stored = $this->state->get(self::STATE);
        } catch (PDOException $exception) {
            // Before `bin/nebrix migrate` created nx_discord_state: nothing remembered yet.
            $this->logger->warning('Discord token status unavailable', ['error' => $exception->getMessage()]);

            return false;
        }

        return $stored !== null && hash_equals(explode('|', $stored)[0], self::hash($token));
    }

    /**
     * Where and when the saved token was refused, for the admin page.
     *
     * @return array{where: string, at: string}|null
     */
    public function refusal(): ?array
    {
        if (!$this->isRefused()) {
            return null;
        }
        $parts = explode('|', (string) $this->state->get(self::STATE));

        return ['where' => $parts[1] ?? '', 'at' => $parts[2] ?? ''];
    }

    public function clear(): void
    {
        $this->state->set(self::STATE, null);
    }

    /**
     * Asks Discord whether the saved token works (GET /users/@me) and
     * remembers the answer.
     *
     * @return bool|null true: valid, false: refused, null: Discord not reachable / no token
     */
    public function check(): ?bool
    {
        $token = $this->settings->string('discord.bot_token');
        if ($token === '') {
            return null;
        }
        try {
            $this->client->botRequest($token, 'GET', '/users/@me');
        } catch (IntegrationException $exception) {
            if ($exception->httpStatus() === 401) {
                $this->refused('token check', $token);

                return false;
            }
            $this->logger->warning('Discord token check failed', ['error' => $exception->getMessage()]);

            return null;
        }
        $this->clear();

        return true;
    }

    private static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', 'nebrix-discord-bot-token|' . $token);
    }
}
