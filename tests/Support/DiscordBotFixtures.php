<?php

declare(strict_types=1);

namespace Nebrix\Tests\Support;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Nebrix\Auth\User;
use Nebrix\Http\Response;
use Nebrix\Discord\Bot\DiscordMessenger;
use Nebrix\Settings\SettingsRepository;

/**
 * Shared set-up for the Discord bot tests: a configured bot with its own
 * Ed25519 key pair (requests are signed like Discord signs them), a fake
 * Discord API and helpers for commands, buttons and queued messages.
 *
 * Use in a FeatureTestCase and call setUpDiscordBot() from setUp().
 */
trait DiscordBotFixtures
{
    protected const BOT_GUILD = '223456789012345678';
    protected const BOT_APP = '123456789012345678';
    protected const BOT_CHANNEL = '623456789012345678';
    protected const BOT_MEMBER = '523456789012345678';

    protected FakeHttp $discordHttp;

    private string $discordSecretKey = '';

    private int $discordInteractionSeq = 0;

    private int $discordMessageSeq = 0;

    /** @var array<string, array<string, mixed>> messages "posted" to the fake API by ID */
    protected array $discordPosted = [];

    protected function setUpDiscordBot(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $this->discordSecretKey = sodium_crypto_sign_secretkey($pair);
        $this->discordHttp = new FakeHttp();
        $this->app->container()->set(ClientInterface::class, fn (): ClientInterface => $this->discordHttp->client());

        $settings = $this->app->container()->get(SettingsRepository::class);
        foreach ([
            'discord.enabled' => true, 'discord.client_id' => self::BOT_APP, 'discord.client_secret' => 'client-secret',
            'discord.bot_token' => 'bot-token', 'discord.guild_id' => self::BOT_GUILD,
            'discord.public_key' => bin2hex(sodium_crypto_sign_publickey($pair)), 'discord.commands_enabled' => true,
        ] as $key => $value) {
            $settings->set($key, $value);
        }

        $message = '/api/v10/channels/(?<channel>\d+)/messages';
        $this->discordHttp
            ->on('POST', $message, function ($request, array $m): Psr7Response {
                $id = (string) (723456789012345000 + ++$this->discordMessageSeq);
                $this->discordPosted[$id] = ['channel' => $m['channel']] + (array) json_decode((string) $request->getBody(), true);

                return new Psr7Response(200, [], (string) json_encode(['id' => $id, 'channel_id' => $m['channel']]));
            })
            ->on('PATCH', $message . '/(?<id>\d+)', function ($request, array $m): Psr7Response {
                if (!isset($this->discordPosted[$m['id']])) {
                    return new Psr7Response(404, [], '{"message":"Unknown Message","code":10008}');
                }
                $this->discordPosted[$m['id']] = ['channel' => $m['channel']] + (array) json_decode((string) $request->getBody(), true);

                return new Psr7Response(200, [], (string) json_encode(['id' => $m['id'], 'channel_id' => $m['channel']]));
            })
            ->on('DELETE', $message . '/(?<id>\d+)', function ($request, array $m): Psr7Response {
                $known = isset($this->discordPosted[$m['id']]);
                unset($this->discordPosted[$m['id']]);

                return $known ? new Psr7Response(204) : new Psr7Response(404, [], '{"message":"Unknown Message","code":10008}');
            });
    }

    /**
     * Sends a signed interaction like Discord does.
     *
     * @param array<string, mixed> $payload
     */
    protected function interact(array $payload, ?int $timestamp = null): Response
    {
        $payload += [
            'id' => (string) (823456789012345000 + ++$this->discordInteractionSeq),
            'application_id' => self::BOT_APP,
            'token' => 'interaction-token-' . str_repeat('x', 40),
            'guild_id' => self::BOT_GUILD,
            'channel_id' => self::BOT_CHANNEL,
            'locale' => 'de',
            'member' => ['user' => ['id' => self::BOT_MEMBER, 'username' => 'ada'], 'roles' => [], 'permissions' => '0'],
        ];
        $body = (string) json_encode($payload);
        $time = (string) ($timestamp ?? $this->clock()->now()->getTimestamp());

        return $this->postRaw('/discord/interactions', $body, [
            'Content-Type' => 'application/json',
            'X-Signature-Ed25519' => bin2hex(sodium_crypto_sign_detached($time . $body, $this->discordSecretKey)),
            'X-Signature-Timestamp' => $time,
        ]);
    }

    /**
     * A slash command; options as name => value (strings, ints, bools).
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed> $extra
     * @return array<string, mixed> the decoded interaction response
     */
    protected function slash(string $name, array $options = [], array $extra = []): array
    {
        $list = [];
        foreach ($options as $key => $value) {
            $list[] = ['name' => $key, 'type' => is_int($value) ? 4 : (is_bool($value) ? 5 : 3), 'value' => $value];
        }

        return $this->decodeInteraction($this->interact(['type' => 2, 'data' => ['id' => '923456789012345678', 'name' => $name, 'type' => 1, 'options' => $list]] + $extra));
    }

    /**
     * A button or select menu click on a message.
     *
     * @param list<string> $values selected values of a select menu
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    protected function click(string $customId, array $values = [], ?string $messageId = null, array $extra = []): array
    {
        $data = ['custom_id' => $customId, 'component_type' => $values === [] ? 2 : 3] + ($values === [] ? [] : ['values' => $values]);

        return $this->decodeInteraction($this->interact(['type' => 3, 'data' => $data, 'message' => ['id' => $messageId ?? '733456789012345678', 'channel_id' => self::BOT_CHANNEL]] + $extra));
    }

    /**
     * A submitted modal form.
     *
     * @param array<string, string> $fields input custom_id => value
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    protected function submitModal(string $customId, array $fields, array $extra = []): array
    {
        $rows = [];
        foreach ($fields as $id => $value) {
            $rows[] = ['type' => 1, 'components' => [['type' => 4, 'custom_id' => $id, 'value' => $value]]];
        }

        return $this->decodeInteraction($this->interact(['type' => 5, 'data' => ['custom_id' => $customId, 'components' => $rows]] + $extra));
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeInteraction(Response $response): array
    {
        self::assertSame(200, $response->status(), $response->body());
        $decoded = json_decode($response->body(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** Links the Discord user with a panel account (as after the OAuth2 link). */
    protected function linkDiscord(User $user, string $discordId = self::BOT_MEMBER): void
    {
        $this->db->insert('nx_discord_links', ['user_id' => $user->id, 'discord_id' => $discordId, 'username' => 'ada', 'linked_at' => '2026-01-01 00:00:00']);
    }

    /** Delivers the queued bot messages to the fake API. */
    protected function deliverDiscordMessages(): void
    {
        $messenger = $this->app->container()->get(DiscordMessenger::class);
        foreach ($this->db->fetchAll("SELECT `id`, `payload` FROM `nx_jobs` WHERE `type` = ? AND `status` = 'pending' ORDER BY `id`", [DiscordMessenger::JOB]) as $job) {
            $this->db->run('DELETE FROM `nx_jobs` WHERE `id` = ?', [$job['id']]);
            $messenger->deliver((int) ((array) json_decode((string) $job['payload'], true))['id']);
        }
    }

    /**
     * Text of an interaction answer (content plus embed titles, descriptions and fields).
     *
     * @param array<string, mixed> $answer
     */
    protected static function answerText(array $answer): string
    {
        $data = is_array($answer['data'] ?? null) ? $answer['data'] : [];
        $parts = [(string) ($data['content'] ?? '')];
        foreach ((array) ($data['embeds'] ?? []) as $embed) {
            $parts[] = (string) ($embed['title'] ?? '');
            $parts[] = (string) ($embed['description'] ?? '');
            foreach ((array) ($embed['fields'] ?? []) as $field) {
                $parts[] = $field['name'] . ': ' . $field['value'];
            }
        }

        return implode("\n", array_filter($parts, static fn (string $part): bool => $part !== ''));
    }
}
