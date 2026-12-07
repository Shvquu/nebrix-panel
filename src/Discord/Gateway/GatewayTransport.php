<?php

declare(strict_types=1);

namespace Nebrix\Discord\Gateway;

/**
 * Text-message channel to the Discord gateway (a WebSocket in production,
 * a scripted fake in the tests).
 */
interface GatewayTransport
{
    /** @throws GatewayClosed when the connection cannot be opened */
    public function open(string $url): void;

    public function send(string $text): void;

    /**
     * The next complete text message, or null when none arrived within
     * $timeout seconds.
     *
     * @throws GatewayClosed when the connection was closed
     */
    public function receive(float $timeout): ?string;

    public function close(int $code = 1000): void;
}
