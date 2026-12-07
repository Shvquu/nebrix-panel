<?php

declare(strict_types=1);

namespace Nebrix\Discord\Tickets;

use Nebrix\Discord\Bot\Interaction;
use Nebrix\Queue\FailureAwareJobHandler;

/**
 * "discord.ticket": {"action": "open"|"sync", "ticket": n} or
 * {"action": "react", "channel": id, "message": id}. Idempotent – a job
 * may run again after a crash or a retry.
 */
final class TicketThreadJob implements FailureAwareJobHandler
{
    public function __construct(private readonly TicketSync $sync)
    {
    }

    public function handle(array $payload): void
    {
        $ticket = (int) ($payload['ticket'] ?? 0);
        match ((string) ($payload['action'] ?? '')) {
            'open' => $this->sync->open($ticket),
            'sync' => $this->sync->sync($ticket),
            'react' => $this->react($payload),
            default => null,
        };
    }

    public function failed(array $payload, string $error): void
    {
        $this->sync->failed((string) ($payload['action'] ?? ''), (int) ($payload['ticket'] ?? 0), $error);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function react(array $payload): void
    {
        $channel = (string) ($payload['channel'] ?? '');
        $message = (string) ($payload['message'] ?? '');
        if (Interaction::isSnowflake($channel) && Interaction::isSnowflake($message)) {
            $this->sync->react($channel, $message);
        }
    }
}
