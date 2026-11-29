<?php

declare(strict_types=1);

namespace Nebrix\RemoteConsole;

use Closure;

/**
 * Message filter for the Pterodactyl (Wings) server console relay.
 *
 * - The proxy authenticates upstream with the JWT the panel fetched with the
 *   client API key ({"event":"auth"}); the browser never sees it, and "auth"
 *   messages from the browser are dropped. "token expiring"/"token expired"
 *   are answered with a fresh token from $refresh.
 * - Browser → Wings: only "send logs", "send stats" and – with the manage
 *   permission – "send command" (one line, ≤ 500 characters) and
 *   "set state" (start, stop, restart, kill) pass. Commands and power
 *   signals go through $onCommand (rate limit and audit log; false =
 *   refused). Other messages are dropped.
 * - Wings → browser: only console/install output, status, stats and daemon
 *   messages pass, re-encoded as {"event", "args"} with string arguments.
 *   Status changes are reported to $onStatus.
 * - Refusals are told to the browser as {"event":"panel","args":[code]}
 *   (read_only, invalid, rate_limited, auth_failed).
 */
final class PterodactylConsoleFilter implements RelayFilter
{
    public const MAX_COMMAND_LENGTH = 500;
    public const POWER_SIGNALS = ['start', 'stop', 'restart', 'kill'];

    private const MAX_CLIENT_FRAME = 4096;
    private const MAX_UPSTREAM_FRAME = 1048576;
    private const SERVER_EVENTS = [
        'auth success', 'console output', 'install output', 'install started', 'install completed', 'status', 'stats',
        'daemon message', 'daemon error', 'backup completed', 'backup restore completed',
    ];

    private string $fromClient = '';

    private string $fromUpstream = '';

    /**
     * @param Closure(): ?string $refresh new console token (null = not available)
     * @param Closure(string, string): bool $onCommand kind ("command" or "power") and value; false = refused (rate limit)
     * @param Closure(string): void $onStatus server state reported by Wings
     */
    public function __construct(
        private string $token,
        private readonly bool $canCommand,
        private readonly Closure $refresh,
        private readonly Closure $onCommand,
        private readonly Closure $onStatus,
    ) {
    }

    public function start(): string
    {
        return $this->upstreamMessage('auth', [$this->token]);
    }

    public function fromClient(string $bytes): array
    {
        $this->fromClient .= $bytes;
        $result = ['upstream' => '', 'client' => '', 'close' => false];
        while (($frame = WebSocketFrames::take($this->fromClient, true, self::MAX_CLIENT_FRAME)) !== null) {
            if ($frame === false || !$frame['fin'] || !in_array($frame['opcode'], [WebSocketFrames::TEXT, WebSocketFrames::CLOSE, WebSocketFrames::PING, WebSocketFrames::PONG], true)) {
                // Fragmented, binary or oversized messages are not part of the console protocol.
                $result['client'] .= WebSocketFrames::encode(WebSocketFrames::CLOSE, pack('n', 1008), false);

                return ['close' => true] + $result;
            }
            if ($frame['opcode'] === WebSocketFrames::CLOSE) {
                $result['upstream'] .= WebSocketFrames::encode(WebSocketFrames::CLOSE, '', true);

                return ['close' => true] + $result;
            }
            if ($frame['opcode'] === WebSocketFrames::PING) {
                $result['client'] .= WebSocketFrames::encode(WebSocketFrames::PONG, $frame['payload'], false);
                continue;
            }
            if ($frame['opcode'] === WebSocketFrames::TEXT) {
                [$upstream, $client] = $this->clientMessage($frame['payload']);
                $result['upstream'] .= $upstream;
                $result['client'] .= $client;
            }
        }

        return $result;
    }

    public function fromUpstream(string $bytes): array
    {
        $this->fromUpstream .= $bytes;
        $result = ['upstream' => '', 'client' => '', 'close' => false];
        while (($frame = WebSocketFrames::take($this->fromUpstream, false, self::MAX_UPSTREAM_FRAME)) !== null) {
            if ($frame === false) {
                $result['client'] .= WebSocketFrames::encode(WebSocketFrames::CLOSE, pack('n', 1011), false);

                return ['close' => true] + $result;
            }
            if ($frame['opcode'] === WebSocketFrames::CLOSE) {
                $result['client'] .= WebSocketFrames::encode(WebSocketFrames::CLOSE, pack('n', 1000), false);

                return ['close' => true] + $result;
            }
            if ($frame['opcode'] === WebSocketFrames::PING) {
                $result['upstream'] .= WebSocketFrames::encode(WebSocketFrames::PONG, $frame['payload'], true);
                continue;
            }
            if ($frame['opcode'] !== WebSocketFrames::TEXT || !$frame['fin']) {
                continue;
            }
            [$upstream, $client, $close] = $this->upstreamMessageReceived($frame['payload']);
            $result['upstream'] .= $upstream;
            $result['client'] .= $client;
            if ($close) {
                return ['close' => true] + $result;
            }
        }

        return $result;
    }

    /**
     * @return array{0: string, 1: string} bytes to upstream, bytes to the client
     */
    private function clientMessage(string $json): array
    {
        $message = json_decode($json, true);
        if (!is_array($message) || !is_string($message['event'] ?? null)) {
            return ['', ''];
        }
        $args = is_array($message['args'] ?? null) ? array_values($message['args']) : [];

        switch ($message['event']) {
            case 'send logs':
            case 'send stats':
                return [$this->upstreamMessage($message['event'], [null]), ''];
            case 'send command':
                if (!$this->canCommand) {
                    return ['', $this->notice('read_only')];
                }
                $command = is_string($args[0] ?? null) ? trim($args[0]) : '';
                if ($command === '' || mb_strlen($command) > self::MAX_COMMAND_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $command) === 1 || !mb_check_encoding($command, 'UTF-8')) {
                    return ['', $this->notice('invalid')];
                }
                if (!($this->onCommand)('command', $command)) {
                    return ['', $this->notice('rate_limited')];
                }

                return [$this->upstreamMessage('send command', [$command]), ''];
            case 'set state':
                if (!$this->canCommand) {
                    return ['', $this->notice('read_only')];
                }
                $signal = $args[0] ?? null;
                if (!is_string($signal) || !in_array($signal, self::POWER_SIGNALS, true)) {
                    return ['', $this->notice('invalid')];
                }
                if (!($this->onCommand)('power', $signal)) {
                    return ['', $this->notice('rate_limited')];
                }

                return [$this->upstreamMessage('set state', [$signal]), ''];
            default:
                // Including "auth": the browser never authenticates upstream.
                return ['', ''];
        }
    }

    /**
     * @return array{0: string, 1: string, 2: bool} bytes to upstream, bytes to the client, close
     */
    private function upstreamMessageReceived(string $json): array
    {
        $message = json_decode($json, true);
        if (!is_array($message) || !is_string($message['event'] ?? null)) {
            return ['', '', false];
        }
        $event = $message['event'];
        if ($event === 'token expiring' || $event === 'token expired') {
            $token = ($this->refresh)();
            if ($token !== null && $token !== '') {
                $this->token = $token;

                return [$this->upstreamMessage('auth', [$token]), '', false];
            }

            return $event === 'token expired' ? ['', $this->notice('auth_failed'), true] : ['', '', false];
        }
        if ($event === 'jwt error') {
            return ['', $this->notice('auth_failed'), true];
        }
        if (!in_array($event, self::SERVER_EVENTS, true)) {
            return ['', '', false];
        }

        $args = [];
        foreach (is_array($message['args'] ?? null) ? array_values($message['args']) : [] as $arg) {
            if (is_scalar($arg)) {
                $args[] = (string) $arg;
            }
        }
        if ($event === 'status' && isset($args[0])) {
            ($this->onStatus)($args[0]);
        }

        return ['', $this->clientMessageFrame($event, $args), false];
    }

    /**
     * @param list<string|null> $args
     */
    private function upstreamMessage(string $event, array $args): string
    {
        return WebSocketFrames::encode(WebSocketFrames::TEXT, json_encode(['event' => $event, 'args' => $args], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), true);
    }

    /**
     * @param list<string> $args
     */
    private function clientMessageFrame(string $event, array $args): string
    {
        return WebSocketFrames::encode(WebSocketFrames::TEXT, json_encode(['event' => $event, 'args' => $args], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), false);
    }

    private function notice(string $code): string
    {
        return $this->clientMessageFrame('panel', [$code]);
    }
}
