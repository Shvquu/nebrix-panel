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
 *   Status changes are reported to $onStatus. With the root-admin client
 *   key Wings also sends admin-only events: "install output" and the
 *   details of "daemon error" reach staff sessions only ($detailed);
 *   customers get no installation log and "daemon error" without details.
 * - Permissions are re-checked through $authorize while the relay runs:
 *   before every command and power signal, before every token refresh and
 *   at least every $recheckSeconds (also without traffic, see tick()).
 *   No access any more ends the session; lost manage rights make it
 *   read-only for good (never more than granted when it was opened).
 * - The session ends after $maxLifetime seconds (the browser reconnects
 *   with a new session, which checks the permissions again).
 * - Notices to the browser: {"event":"panel","args":[code]} (read_only,
 *   invalid, rate_limited, auth_failed, read_only_now, access_revoked,
 *   session_expired).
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

    private int $started;

    private int $checkedAt;

    private bool $closed = false;

    /**
     * @param Closure(): ?string $refresh new console token (null = not available)
     * @param Closure(string, string): bool $onCommand kind ("command" or "power") and value; false = refused (rate limit)
     * @param Closure(string): void $onStatus server state reported by Wings
     * @param (Closure(): ?bool)|null $authorize current rights: null = no access any more, false = log only, true = commands (null = not re-checked)
     * @param (Closure(): int)|null $clock current Unix time (default: time())
     * @param int $maxLifetime seconds until the session ends (0 = unlimited)
     * @param bool $detailed staff session: also "install output" and the details of "daemon error"
     */
    public function __construct(
        private string $token,
        private bool $canCommand,
        private readonly Closure $refresh,
        private readonly Closure $onCommand,
        private readonly Closure $onStatus,
        private readonly ?Closure $authorize = null,
        private readonly ?Closure $clock = null,
        private readonly int $recheckSeconds = 120,
        private readonly int $maxLifetime = 0,
        private readonly bool $detailed = false,
    ) {
        $this->started = $this->now();
        $this->checkedAt = $this->started;
    }

    public function start(): string
    {
        return $this->upstreamMessage('auth', [$this->token]);
    }

    public function tick(): array
    {
        return $this->guard(false);
    }

    public function fromClient(string $bytes): array
    {
        $result = $this->guard(false);
        if ($result['close']) {
            return $result;
        }
        $this->fromClient .= $bytes;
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
                [$upstream, $client, $close] = $this->clientMessage($frame['payload']);
                $result['upstream'] .= $upstream;
                $result['client'] .= $client;
                if ($close) {
                    return ['close' => true] + $result;
                }
            }
        }

        return $result;
    }

    public function fromUpstream(string $bytes): array
    {
        $result = $this->guard(false);
        if ($result['close']) {
            return $result;
        }
        $this->fromUpstream .= $bytes;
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
     * Ends the session after its lifetime and re-checks the permissions
     * when due (or now, with $force).
     *
     * @return array{upstream: string, client: string, close: bool}
     */
    private function guard(bool $force): array
    {
        $result = ['upstream' => '', 'client' => '', 'close' => false];
        if ($this->closed) {
            return ['close' => true] + $result;
        }
        $now = $this->now();
        if ($this->maxLifetime > 0 && $now - $this->started >= $this->maxLifetime) {
            return $this->end('session_expired', 1000);
        }
        if ($this->authorize === null || (!$force && $now - $this->checkedAt < $this->recheckSeconds)) {
            return $result;
        }
        $this->checkedAt = $now;
        $rights = ($this->authorize)();
        if ($rights === null) {
            return $this->end('access_revoked', 1008);
        }
        if (!$rights && $this->canCommand) {
            $this->canCommand = false;
            $result['client'] = $this->notice('read_only_now');
        }

        return $result;
    }

    /**
     * Closes both sides; the browser is told why.
     *
     * @return array{upstream: string, client: string, close: bool}
     */
    private function end(string $code, int $status): array
    {
        $this->closed = true;

        return [
            'upstream' => WebSocketFrames::encode(WebSocketFrames::CLOSE, pack('n', 1000), true),
            'client' => $this->notice($code) . WebSocketFrames::encode(WebSocketFrames::CLOSE, pack('n', $status), false),
            'close' => true,
        ];
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }

    /**
     * @return array{0: string, 1: string, 2: bool} bytes to upstream, bytes to the client, close
     */
    private function clientMessage(string $json): array
    {
        $message = json_decode($json, true);
        if (!is_array($message) || !is_string($message['event'] ?? null)) {
            return ['', '', false];
        }
        $args = is_array($message['args'] ?? null) ? array_values($message['args']) : [];

        switch ($message['event']) {
            case 'send logs':
            case 'send stats':
                return [$this->upstreamMessage($message['event'], [null]), '', false];
            case 'send command':
            case 'set state':
                // The rights of the moment decide, not those when the console was opened.
                $guard = $this->canCommand ? $this->guard(true) : ['upstream' => '', 'client' => '', 'close' => false];
                if ($guard['close'] || $guard['client'] !== '') {
                    // Ended, or read-only from now on (the notice tells the browser).
                    return [$guard['upstream'], $guard['client'], $guard['close']];
                }

                return [...$this->command($message['event'], $args), false];
            default:
                // Including "auth": the browser never authenticates upstream.
                return ['', '', false];
        }
    }

    /**
     * @param list<mixed> $args
     * @return array{0: string, 1: string} bytes to upstream, bytes to the client
     */
    private function command(string $event, array $args): array
    {
        if (!$this->canCommand) {
            return ['', $this->notice('read_only')];
        }
        if ($event === 'set state') {
            $signal = $args[0] ?? null;
            if (!is_string($signal) || !in_array($signal, self::POWER_SIGNALS, true)) {
                return ['', $this->notice('invalid')];
            }
            if (!($this->onCommand)('power', $signal)) {
                return ['', $this->notice('rate_limited')];
            }

            return [$this->upstreamMessage('set state', [$signal]), ''];
        }

        $command = is_string($args[0] ?? null) ? trim($args[0]) : '';
        if ($command === '' || mb_strlen($command) > self::MAX_COMMAND_LENGTH || preg_match('/[\x00-\x1F\x7F]/', $command) === 1 || !mb_check_encoding($command, 'UTF-8')) {
            return ['', $this->notice('invalid')];
        }
        if (!($this->onCommand)('command', $command)) {
            return ['', $this->notice('rate_limited')];
        }

        return [$this->upstreamMessage('send command', [$command]), ''];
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
            // No new token for a user who lost access meanwhile.
            $guard = $this->guard(true);
            if ($guard['close']) {
                return [$guard['upstream'], $guard['client'], true];
            }
            $token = ($this->refresh)();
            if ($token !== null && $token !== '') {
                $this->token = $token;

                return [$this->upstreamMessage('auth', [$token]), $guard['client'], false];
            }

            return $event === 'token expired' ? ['', $guard['client'] . $this->notice('auth_failed'), true] : ['', $guard['client'], false];
        }
        if ($event === 'jwt error') {
            return ['', $this->notice('auth_failed'), true];
        }
        if (!in_array($event, self::SERVER_EVENTS, true)) {
            return ['', '', false];
        }

        if ($event === 'install output' && !$this->detailed) {
            // Admin-only (root-admin client key): installation logs may contain internals.
            return ['', '', false];
        }

        $args = [];
        foreach (is_array($message['args'] ?? null) ? array_values($message['args']) : [] as $arg) {
            if (is_scalar($arg)) {
                $args[] = (string) $arg;
            }
        }
        if ($event === 'daemon error' && !$this->detailed) {
            // Details (paths, Docker and node errors) are for staff; the page shows a generic message.
            $args = [];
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
