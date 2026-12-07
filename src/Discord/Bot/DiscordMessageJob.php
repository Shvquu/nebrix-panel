<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot;

use Nebrix\Queue\JobHandler;

/** {"id": n}: posts, edits or deletes a message of nx_discord_messages. */
final class DiscordMessageJob implements JobHandler
{
    public function __construct(private readonly DiscordMessenger $messenger)
    {
    }

    public function handle(array $payload): void
    {
        $this->messenger->deliver((int) ($payload['id'] ?? 0));
    }
}
