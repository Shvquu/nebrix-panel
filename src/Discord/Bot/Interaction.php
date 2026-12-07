<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot;

/**
 * A verified interaction (slash command, button, select menu or form) as
 * Discord sent it. Built only after the signature check, so the user ID and
 * the guild are what Discord says they are.
 */
final class Interaction
{
    public const PING = 1;
    public const COMMAND = 2;
    public const COMPONENT = 3;
    public const AUTOCOMPLETE = 4;
    public const MODAL = 5;

    /**
     * @param array<string, mixed> $data the "data" object of the interaction
     * @param list<string> $memberRoles role IDs of the member (guild interactions)
     * @param array<string, mixed>|null $message the message a component belongs to
     */
    public function __construct(
        public readonly string $id,
        public readonly int $type,
        public readonly string $applicationId,
        public readonly string $token,
        public readonly ?string $guildId,
        public readonly ?string $channelId,
        public readonly string $userId,
        public readonly string $username,
        public readonly array $memberRoles,
        public readonly string $locale,
        public readonly array $data,
        public readonly ?array $message,
        public readonly int $memberPermissions,
    ) {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromPayload(array $payload): self
    {
        $member = is_array($payload['member'] ?? null) ? $payload['member'] : null;
        $user = is_array($member['user'] ?? null) ? $member['user'] : (is_array($payload['user'] ?? null) ? $payload['user'] : []);
        $roles = is_array($member['roles'] ?? null) ? array_values(array_filter(array_map('strval', $member['roles']), self::isSnowflake(...))) : [];
        $userId = (string) ($user['id'] ?? '');
        $guild = isset($payload['guild_id']) ? (string) $payload['guild_id'] : null;
        $channel = isset($payload['channel_id']) ? (string) $payload['channel_id'] : null;

        return new self(
            (string) ($payload['id'] ?? ''),
            (int) ($payload['type'] ?? 0),
            (string) ($payload['application_id'] ?? ''),
            (string) ($payload['token'] ?? ''),
            $guild !== null && self::isSnowflake($guild) ? $guild : null,
            $channel !== null && self::isSnowflake($channel) ? $channel : null,
            self::isSnowflake($userId) ? $userId : '',
            mb_substr((string) ($user['global_name'] ?? $user['username'] ?? ''), 0, 100),
            $roles,
            (string) ($payload['locale'] ?? $payload['guild_locale'] ?? 'en-US'),
            is_array($payload['data'] ?? null) ? $payload['data'] : [],
            is_array($payload['message'] ?? null) ? $payload['message'] : null,
            (int) ($member['permissions'] ?? 0),
        );
    }

    /** "de" for German Discord clients, otherwise "en". */
    public function language(): string
    {
        return str_starts_with(strtolower($this->locale), 'de') ? 'de' : 'en';
    }

    /** Name of the slash command (empty for other interactions). */
    public function commandName(): string
    {
        return $this->type === self::COMMAND || $this->type === self::AUTOCOMPLETE ? (string) ($this->data['name'] ?? '') : '';
    }

    /** custom_id of the button, select menu or form. */
    public function customId(): string
    {
        return in_array($this->type, [self::COMPONENT, self::MODAL], true) ? mb_substr((string) ($this->data['custom_id'] ?? ''), 0, 100) : '';
    }

    /**
     * Options of the command, flattened: sub-command names under
     * "_sub" / "_group", values by option name.
     *
     * @return array<string, mixed>
     */
    public function options(): array
    {
        $result = [];
        $walk = static function (array $options) use (&$walk, &$result): void {
            foreach ($options as $option) {
                if (!is_array($option) || !isset($option['name'])) {
                    continue;
                }
                $type = (int) ($option['type'] ?? 0);
                if ($type === 1 || $type === 2) {
                    $result[$type === 1 ? '_sub' : '_group'] = (string) $option['name'];
                    $walk(is_array($option['options'] ?? null) ? $option['options'] : []);
                } else {
                    $result[(string) $option['name']] = $option['value'] ?? null;
                }
            }
        };
        $walk(is_array($this->data['options'] ?? null) ? $this->data['options'] : []);

        return $result;
    }

    public function option(string $name, mixed $default = null): mixed
    {
        return $this->options()[$name] ?? $default;
    }

    /**
     * Values of a submitted form by custom_id of the text inputs.
     *
     * @return array<string, string>
     */
    public function formValues(): array
    {
        $values = [];
        foreach (is_array($this->data['components'] ?? null) ? $this->data['components'] : [] as $row) {
            $inner = is_array($row['components'] ?? null) ? $row['components'] : (is_array($row['component'] ?? null) ? [$row['component']] : []);
            foreach ($inner as $component) {
                if (is_array($component) && isset($component['custom_id'])) {
                    $value = $component['value'] ?? (is_array($component['values'] ?? null) ? implode(',', $component['values']) : '');
                    $values[(string) $component['custom_id']] = mb_substr((string) $value, 0, 4000);
                }
            }
        }

        return $values;
    }

    /**
     * Selected values of a select menu.
     *
     * @return list<string>
     */
    public function selectedValues(): array
    {
        return array_values(array_map('strval', is_array($this->data['values'] ?? null) ? $this->data['values'] : []));
    }

    /** ID of the message a button or select menu belongs to. */
    public function messageId(): ?string
    {
        $id = isset($this->message['id']) ? (string) $this->message['id'] : null;

        return $id !== null && self::isSnowflake($id) ? $id : null;
    }

    public static function isSnowflake(string $id): bool
    {
        return preg_match('/^\d{17,20}$/', $id) === 1;
    }
}
