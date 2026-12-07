<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot;

/**
 * Receives gateway events (MESSAGE_REACTION_ADD, MESSAGE_CREATE, …) in the
 * worker of bin/nebrix discord:gateway. Register the class in
 * BotHandlers::gateway(). Handlers run inside the connection loop: keep
 * them short and hand slow work (API calls with retries) to the job queue.
 * Events of other servers are filtered out before they arrive here.
 */
interface GatewayEventHandler
{
    /**
     * Gateway intents the handler needs (bit values, see Gateway::INTENT_*).
     */
    public function intents(): int;

    /**
     * @return list<string> event names, e.g. ["MESSAGE_REACTION_ADD"]
     */
    public function events(): array;

    /**
     * @param array<string, mixed> $data the "d" object of the event
     */
    public function handle(string $event, array $data): void;
}
