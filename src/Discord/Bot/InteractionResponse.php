<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot;

use Nebrix\Integration\Discord\DiscordClient;

/**
 * Answer to an interaction (the HTTP response body Discord expects).
 * Messages never resolve mentions unless they list them; private answers
 * are ephemeral (only the user sees them).
 */
final class InteractionResponse
{
    public const PONG = 1;
    public const MESSAGE = 4;
    public const DEFERRED_MESSAGE = 5;
    public const DEFERRED_UPDATE = 6;
    public const UPDATE_MESSAGE = 7;
    public const MODAL = 9;

    public const EPHEMERAL = 64;

    /**
     * @param array<string, mixed>|null $data
     */
    private function __construct(public readonly int $type, public readonly ?array $data = null)
    {
    }

    public static function pong(): self
    {
        return new self(self::PONG);
    }

    /**
     * @param array<string, mixed> $extra embeds, components, allowed_mentions
     */
    public static function message(string $content, bool $ephemeral = true, array $extra = []): self
    {
        $data = ['content' => $content] + $extra;
        if ($ephemeral) {
            $data['flags'] = self::EPHEMERAL;
        }

        return new self(self::MESSAGE, DiscordClient::safeMessage($data));
    }

    /**
     * @param list<array<string, mixed>> $embeds
     * @param list<array<string, mixed>> $components
     */
    public static function embeds(array $embeds, bool $ephemeral = true, array $components = [], string $content = ''): self
    {
        $extra = ['embeds' => array_slice($embeds, 0, 10)];
        if ($components !== []) {
            $extra['components'] = $components;
        }

        return self::message($content, $ephemeral, $extra);
    }

    /** "The bot is thinking …": the answer follows with editOriginalResponse(). */
    public static function deferred(bool $ephemeral = true): self
    {
        return new self(self::DEFERRED_MESSAGE, $ephemeral ? ['flags' => self::EPHEMERAL] : null);
    }

    /** Acknowledges a button without changing its message. */
    public static function deferredUpdate(): self
    {
        return new self(self::DEFERRED_UPDATE);
    }

    /**
     * Replaces the message the button belongs to.
     *
     * @param array<string, mixed> $message
     */
    public static function update(array $message): self
    {
        return new self(self::UPDATE_MESSAGE, DiscordClient::safeMessage($message));
    }

    /**
     * A form with up to five text inputs.
     *
     * @param list<array{id: string, label: string, style?: int, required?: bool, min?: int, max?: int, placeholder?: string, value?: string}> $inputs style 1 = one line, 2 = paragraph
     */
    public static function modal(string $customId, string $title, array $inputs): self
    {
        $rows = [];
        foreach (array_slice($inputs, 0, 5) as $input) {
            $field = [
                'type' => 4,
                'custom_id' => $input['id'],
                'label' => mb_substr($input['label'], 0, 45),
                'style' => $input['style'] ?? 1,
                'required' => $input['required'] ?? true,
            ];
            if (isset($input['min'])) {
                $field['min_length'] = $input['min'];
            }
            if (isset($input['max'])) {
                $field['max_length'] = $input['max'];
            }
            if (isset($input['placeholder'])) {
                $field['placeholder'] = mb_substr($input['placeholder'], 0, 100);
            }
            if (isset($input['value'])) {
                $field['value'] = mb_substr($input['value'], 0, 4000);
            }
            $rows[] = ['type' => 1, 'components' => [$field]];
        }

        return new self(self::MODAL, ['custom_id' => mb_substr($customId, 0, 100), 'title' => mb_substr($title, 0, 45), 'components' => $rows]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->data === null ? ['type' => $this->type] : ['type' => $this->type, 'data' => $this->data];
    }

    public function isEphemeral(): bool
    {
        return (((int) ($this->data['flags'] ?? 0)) & self::EPHEMERAL) !== 0;
    }
}
