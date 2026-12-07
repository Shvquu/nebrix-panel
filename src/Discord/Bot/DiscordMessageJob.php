<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot;

use Nebrix\Queue\FailureAwareJobHandler;

/** {"id": n}: posts, edits or deletes a message of nx_discord_messages. */
final class DiscordMessageJob implements FailureAwareJobHandler
{
    public function __construct(private readonly DiscordMessenger $messenger)
    {
    }

    public function handle(array $payload): void
    {
        $this->messenger->deliver((int) ($payload['id'] ?? 0));
    }

    public function failed(array $payload, string $error): void
    {
        $this->messenger->deliveryFailed((int) ($payload['id'] ?? 0), isset($payload['rev']) ? (int) $payload['rev'] : null, $error);
    }
}
