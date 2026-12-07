<?php

declare(strict_types=1);

namespace Nebrix\Integration\Discord;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Nebrix\Integration\IntegrationException;
use Psr\Http\Message\ResponseInterface;

/**
 * Minimal Discord API client: OAuth2 code exchange, the signed-in user,
 * adding a member to a server and assigning roles. Fixed host, no
 * redirects, short timeouts; tokens are never logged or stored by it.
 */
class DiscordClient
{
    public const API = 'https://discord.com/api/v10';
    public const AUTHORIZE = 'https://discord.com/oauth2/authorize';

    public function __construct(private readonly ClientInterface $http)
    {
    }

    /**
     * @param list<string> $scopes
     */
    public static function authorizeUrl(string $clientId, string $redirectUri, string $state, array $scopes): string
    {
        return self::AUTHORIZE . '?' . http_build_query([
            'response_type' => 'code',
            'client_id' => self::snowflake($clientId),
            'scope' => implode(' ', $scopes),
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'prompt' => 'consent',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Exchanges the authorization code for a user access token (used once, never stored). */
    public function exchangeCode(string $clientId, #[\SensitiveParameter] string $clientSecret, string $code, string $redirectUri): string
    {
        $json = $this->json($this->send('POST', '/oauth2/token', [
            'auth' => [self::snowflake($clientId), $clientSecret],
            'form_params' => ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri],
        ]), [200]);
        $token = $json['access_token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new IntegrationException('Discord did not return an access token.');
        }

        return $token;
    }

    /**
     * @return array{id: string, username: string, global_name: string|null}
     */
    public function currentUser(#[\SensitiveParameter] string $accessToken): array
    {
        $json = $this->json($this->send('GET', '/users/@me', ['headers' => ['Authorization' => 'Bearer ' . $accessToken]]), [200]);
        $id = (string) ($json['id'] ?? '');

        return [
            'id' => self::snowflake($id),
            'username' => mb_substr((string) ($json['username'] ?? ''), 0, 100),
            'global_name' => isset($json['global_name']) && is_string($json['global_name']) ? mb_substr($json['global_name'], 0, 100) : null,
        ];
    }

    /**
     * Adds the user to the server (needs the "guilds.join" scope of the
     * user token and a bot on the server). Returns false if the user was
     * already a member.
     *
     * @param list<string> $roles
     */
    public function addMember(#[\SensitiveParameter] string $botToken, string $guildId, string $userId, #[\SensitiveParameter] string $accessToken, array $roles): bool
    {
        $response = $this->send('PUT', '/guilds/' . self::snowflake($guildId) . '/members/' . self::snowflake($userId), [
            'headers' => $this->bot($botToken),
            'json' => ['access_token' => $accessToken] + ($roles !== [] ? ['roles' => array_map(self::snowflake(...), $roles)] : []),
        ]);
        $this->json($response, [201, 204]);

        return $response->getStatusCode() === 201;
    }

    /**
     * @return list<string>|null role IDs of the member, null if the user is not on the server
     */
    public function memberRoles(#[\SensitiveParameter] string $botToken, string $guildId, string $userId): ?array
    {
        $response = $this->send('GET', '/guilds/' . self::snowflake($guildId) . '/members/' . self::snowflake($userId), ['headers' => $this->bot($botToken)]);
        if ($response->getStatusCode() === 404) {
            return null;
        }
        $json = $this->json($response, [200]);

        return array_values(array_filter(array_map('strval', is_array($json['roles'] ?? null) ? $json['roles'] : []), static fn (string $role): bool => preg_match('/^\d{17,20}$/', $role) === 1));
    }

    public function addRole(#[\SensitiveParameter] string $botToken, string $guildId, string $userId, string $roleId, string $reason): void
    {
        $this->json($this->send('PUT', $this->rolePath($guildId, $userId, $roleId), ['headers' => $this->bot($botToken) + ['X-Audit-Log-Reason' => rawurlencode($reason)]]), [204]);
    }

    /** Removing a role the member does not have, or from a user who left, is not an error. */
    public function removeRole(#[\SensitiveParameter] string $botToken, string $guildId, string $userId, string $roleId, string $reason): void
    {
        $response = $this->send('DELETE', $this->rolePath($guildId, $userId, $roleId), ['headers' => $this->bot($botToken) + ['X-Audit-Log-Reason' => rawurlencode($reason)]]);
        if ($response->getStatusCode() !== 404) {
            $this->json($response, [204]);
        }
    }

    /**
     * Sends a direct message from the bot (opens the DM channel first).
     * Discord only delivers it while the user shares a server with the bot
     * and accepts direct messages; otherwise it answers 403 (code 50007).
     * Mentions are never resolved.
     */
    public function sendDirectMessage(#[\SensitiveParameter] string $botToken, string $userId, string $content): void
    {
        $channel = $this->json($this->send('POST', '/users/@me/channels', ['headers' => $this->bot($botToken), 'json' => ['recipient_id' => self::snowflake($userId)]]), [200]);
        $this->json($this->send('POST', '/channels/' . self::snowflake((string) ($channel['id'] ?? '')) . '/messages', [
            'headers' => $this->bot($botToken),
            'json' => ['content' => mb_substr($content, 0, 2000), 'allowed_mentions' => ['parse' => []]],
        ]), [200]);
    }

    /**
     * Posts a message to a channel. User-supplied text can never ping:
     * unless the message names its mentions, none are resolved.
     *
     * @param array<string, mixed> $message content, embeds, components, allowed_mentions, …
     * @return array<string, mixed> the created message
     */
    public function createMessage(#[\SensitiveParameter] string $botToken, string $channelId, array $message): array
    {
        return $this->json($this->send('POST', '/channels/' . self::snowflake($channelId) . '/messages', [
            'headers' => $this->bot($botToken),
            'json' => self::safeMessage($message),
        ]), [200]);
    }

    /**
     * @param array<string, mixed> $message
     * @return array<string, mixed>|null the edited message, null if it no longer exists
     */
    public function editMessage(#[\SensitiveParameter] string $botToken, string $channelId, string $messageId, array $message): ?array
    {
        $response = $this->send('PATCH', '/channels/' . self::snowflake($channelId) . '/messages/' . self::snowflake($messageId), [
            'headers' => $this->bot($botToken),
            'json' => self::safeMessage($message),
        ]);
        if ($response->getStatusCode() === 404) {
            return null;
        }

        return $this->json($response, [200]);
    }

    /** Deleting a message that is already gone is not an error. */
    public function deleteMessage(#[\SensitiveParameter] string $botToken, string $channelId, string $messageId): void
    {
        $response = $this->send('DELETE', '/channels/' . self::snowflake($channelId) . '/messages/' . self::snowflake($messageId), ['headers' => $this->bot($botToken)]);
        if ($response->getStatusCode() !== 404) {
            $this->json($response, [204]);
        }
    }

    /**
     * Generic bot request for the features (threads, reactions, channel
     * data). The path is relative to the API and must start with "/";
     * IDs in it are checked by the caller with snowflake().
     *
     * @param array<string, mixed>|null $json
     * @param list<int> $expected
     * @return array<mixed>
     */
    public function botRequest(#[\SensitiveParameter] string $botToken, string $method, string $path, ?array $json = null, array $expected = [200], ?string $reason = null): array
    {
        if (preg_match('#^/[A-Za-z0-9/@._%-]*$#', $path) !== 1 || str_contains($path, '..')) {
            throw new IntegrationException('Invalid Discord API path.');
        }
        $headers = $this->bot($botToken);
        if ($reason !== null) {
            $headers['X-Audit-Log-Reason'] = rawurlencode(mb_substr($reason, 0, 400));
        }
        $options = ['headers' => $headers];
        if ($json !== null) {
            $options['json'] = $json;
        }
        $response = $this->send($method, $path, $options);
        if ($response->getStatusCode() === 204 && in_array(204, $expected, true)) {
            return [];
        }

        return $this->jsonAny($response, $expected);
    }

    /**
     * Replaces the guild commands of the application with $commands
     * (one bulk request, Discord keeps commands with an unchanged name).
     *
     * @param list<array<string, mixed>> $commands
     * @return list<array<string, mixed>> the registered commands
     */
    public function overwriteGuildCommands(#[\SensitiveParameter] string $botToken, string $applicationId, string $guildId, array $commands): array
    {
        $result = $this->jsonAny($this->send('PUT', '/applications/' . self::snowflake($applicationId) . '/guilds/' . self::snowflake($guildId) . '/commands', [
            'headers' => $this->bot($botToken),
            'json' => $commands,
        ]), [200]);

        return array_values(array_filter($result, 'is_array'));
    }

    /**
     * Edits the original response of an interaction (after a deferred
     * answer). Authenticated by the interaction token, valid 15 minutes.
     *
     * @param array<string, mixed> $message
     */
    public function editOriginalResponse(string $applicationId, #[\SensitiveParameter] string $interactionToken, array $message): void
    {
        $this->json($this->send('PATCH', '/webhooks/' . self::snowflake($applicationId) . '/' . self::interactionToken($interactionToken) . '/messages/@original', [
            'json' => self::safeMessage($message),
        ]), [200]);
    }

    /**
     * Sends a follow-up message to an interaction (ephemeral with flags 64).
     *
     * @param array<string, mixed> $message
     */
    public function followUp(string $applicationId, #[\SensitiveParameter] string $interactionToken, array $message): void
    {
        $this->json($this->send('POST', '/webhooks/' . self::snowflake($applicationId) . '/' . self::interactionToken($interactionToken), [
            'json' => self::safeMessage($message),
        ]), [200]);
    }

    /**
     * The gateway URL for the bot (wss://…), from GET /gateway/bot.
     *
     * @return array{url: string, shards: int, remaining: int}
     */
    public function gatewayBot(#[\SensitiveParameter] string $botToken): array
    {
        $json = $this->json($this->send('GET', '/gateway/bot', ['headers' => $this->bot($botToken)]), [200]);
        $url = (string) ($json['url'] ?? '');
        if (preg_match('#^wss://[a-z0-9.-]+\.discord(app)?\.(gg|com)$#', $url) !== 1) {
            throw new IntegrationException('Discord returned an unexpected gateway URL.');
        }
        $limit = is_array($json['session_start_limit'] ?? null) ? $json['session_start_limit'] : [];

        return ['url' => $url, 'shards' => max(1, (int) ($json['shards'] ?? 1)), 'remaining' => (int) ($limit['remaining'] ?? 1)];
    }

    /**
     * Mentions are only resolved when the message lists them
     * (allowed_mentions); @everyone and @here never.
     *
     * @param array<string, mixed> $message
     * @return array<string, mixed>
     */
    public static function safeMessage(array $message): array
    {
        $allowed = is_array($message['allowed_mentions'] ?? null) ? $message['allowed_mentions'] : [];
        $safe = ['parse' => []];
        foreach (['users', 'roles'] as $type) {
            if (is_array($allowed[$type] ?? null)) {
                $safe[$type] = array_values(array_filter(array_map('strval', $allowed[$type]), static fn (string $id): bool => preg_match('/^\d{17,20}$/', $id) === 1));
            }
        }
        $message['allowed_mentions'] = $safe;
        if (isset($message['content']) && is_string($message['content'])) {
            $message['content'] = mb_substr($message['content'], 0, 2000);
        }

        return $message;
    }

    private static function interactionToken(string $token): string
    {
        if (preg_match('/^[A-Za-z0-9._-]{20,500}$/', $token) !== 1) {
            throw new IntegrationException('Invalid interaction token.');
        }

        return $token;
    }

    public static function snowflake(string $id): string
    {
        if (preg_match('/^\d{17,20}$/', $id) !== 1) {
            throw new IntegrationException('Invalid Discord ID.');
        }

        return $id;
    }

    private function rolePath(string $guildId, string $userId, string $roleId): string
    {
        return '/guilds/' . self::snowflake($guildId) . '/members/' . self::snowflake($userId) . '/roles/' . self::snowflake($roleId);
    }

    /**
     * @return array<string, string>
     */
    private function bot(#[\SensitiveParameter] string $token): array
    {
        if ($token === '') {
            throw new IntegrationException('No Discord bot token is configured.');
        }

        return ['Authorization' => 'Bot ' . $token];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function send(string $method, string $path, array $options): ResponseInterface
    {
        try {
            return $this->http->request($method, self::API . $path, $options + [
                'timeout' => 10,
                'connect_timeout' => 5,
                'http_errors' => false,
                'allow_redirects' => false,
                'headers' => [],
            ] + ['headers' => []]);
        } catch (GuzzleException $exception) {
            // cURL errors contain the URL: interaction tokens (webhook paths)
            // must not end up in logs, so the message is redacted and the
            // original exception is not chained.
            throw new IntegrationException('Discord is not reachable: ' . (string) preg_replace('#/webhooks/(\d+)/[^/\s?]+#', '/webhooks/$1/[token]', $exception->getMessage()));
        }
    }

    /**
     * Like json(), for answers that are a list (commands, reactions).
     *
     * @param list<int> $expected
     * @return array<mixed>
     */
    private function jsonAny(ResponseInterface $response, array $expected): array
    {
        return $this->json($response, $expected);
    }

    /**
     * @param list<int> $expected
     * @return array<mixed>
     */
    private function json(ResponseInterface $response, array $expected): array
    {
        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true);
        $json = is_array($decoded) ? $decoded : [];
        if ($status === 429) {
            throw new DiscordRateLimited((float) ($json['retry_after'] ?? 5));
        }
        if (!in_array($status, $expected, true)) {
            $message = is_string($json['message'] ?? null) ? mb_substr($json['message'], 0, 200) : (is_string($json['error_description'] ?? null) ? mb_substr($json['error_description'], 0, 200) : 'unexpected response');

            throw new IntegrationException(sprintf('Discord API error %d: %s', $status, $message), $status);
        }

        return $json;
    }
}
