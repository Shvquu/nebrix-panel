<?php

declare(strict_types=1);

namespace Nebrix\RemoteConsole;

/**
 * Inspects and rewrites the traffic of one relayed WebSocket connection
 * (protocols other than raw VNC). The proxy hands over raw bytes; the
 * filter returns the bytes to send to either side.
 */
interface RelayFilter
{
    /** Bytes sent upstream right after the upstream handshake (e.g. authentication). */
    public function start(): string;

    /**
     * Called by the proxy on every pass of its event loop (also without
     * traffic): time-based checks such as re-checking permissions or the
     * session lifetime.
     *
     * @return array{upstream: string, client: string, close: bool}
     */
    public function tick(): array;

    /**
     * @return array{upstream: string, client: string, close: bool}
     */
    public function fromClient(string $bytes): array;

    /**
     * @return array{upstream: string, client: string, close: bool}
     */
    public function fromUpstream(string $bytes): array;
}
