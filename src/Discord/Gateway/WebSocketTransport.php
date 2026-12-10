<?php

declare(strict_types=1);

namespace Nebrix\Discord\Gateway;

use Nebrix\RemoteConsole\WebSocketFrames;

/**
 * WebSocket client (RFC 6455) over TLS for the Discord gateway: verified
 * certificates, frames from the client masked, ping answered with pong,
 * fragmented messages joined, at most 4 MiB per message.
 */
final class WebSocketTransport implements GatewayTransport
{
    private const MAX_MESSAGE = 4 * 1024 * 1024;

    /** @var resource|null */
    private $socket = null;

    private string $buffer = '';

    private string $fragments = '';

    public function open(string $url): void
    {
        $parts = parse_url($url);
        $host = (string) ($parts['host'] ?? '');
        if (($parts['scheme'] ?? '') !== 'wss' || preg_match('/^[a-z0-9.-]+\.discord(app)?\.(gg|com)$/', $host) !== 1) {
            throw new GatewayClosed(0, 'unexpected gateway host');
        }
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host, 'SNI_enabled' => true]]);
        $socket = @stream_socket_client('tls://' . $host . ':443', $errno, $error, 10, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new GatewayClosed(0, 'connect failed: ' . $error);
        }
        $key = base64_encode(random_bytes(16));
        $path = '/?v=10&encoding=json';
        fwrite($socket, "GET {$path} HTTP/1.1\r\nHost: {$host}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\nUser-Agent: Nebrix-Bot (https://nebrix.example, 1.0)\r\n\r\n");
        stream_set_timeout($socket, 10);
        $head = '';
        while (!str_contains($head, "\r\n\r\n")) {
            $chunk = fread($socket, 4096);
            if ($chunk === false || $chunk === '' || strlen($head) > 16384) {
                fclose($socket);

                throw new GatewayClosed(0, 'handshake failed');
            }
            $head .= $chunk;
        }
        [$headers, $rest] = explode("\r\n\r\n", $head, 2);
        $accept = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if (preg_match('#^HTTP/1\.1 101#', $headers) !== 1 || stripos($headers, 'Sec-WebSocket-Accept: ' . $accept) === false) {
            fclose($socket);

            throw new GatewayClosed(0, 'handshake refused');
        }
        stream_set_blocking($socket, false);
        $this->socket = $socket;
        $this->buffer = $rest;
        $this->fragments = '';
    }

    public function send(string $text): void
    {
        if ($this->socket === null) {
            throw new GatewayClosed(0, 'not connected');
        }
        $this->write(WebSocketFrames::encode(WebSocketFrames::TEXT, $text, true));
    }

    public function receive(float $timeout): ?string
    {
        if ($this->socket === null) {
            throw new GatewayClosed(0, 'not connected');
        }
        $deadline = microtime(true) + $timeout;
        while (true) {
            $frame = WebSocketFrames::take($this->buffer, false, self::MAX_MESSAGE);
            if ($frame === false) {
                $this->close(1002);

                throw new GatewayClosed(0, 'protocol error');
            }
            if ($frame !== null) {
                $message = $this->frame($frame);
                if ($message !== null) {
                    return $message;
                }

                continue;
            }
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return null;
            }
            $read = [$this->socket];
            $write = $except = null;
            $ready = @stream_select($read, $write, $except, (int) $left, (int) (($left - (int) $left) * 1_000_000));
            if ($ready === false) {
                throw new GatewayClosed(0, 'select failed');
            }
            if ($ready === 0) {
                return null;
            }
            $chunk = @fread($this->socket, 65536);
            if ($chunk === false || $chunk === '') {
                if (feof($this->socket)) {
                    $this->socket = null;

                    throw new GatewayClosed(0, 'connection lost');
                }
                // TLS: readable bytes that do not complete a record yet (non-blocking
                // read "would block") – not a lost connection; a dead one is found
                // by EOF or by the missing heartbeat acknowledgement.
                usleep(10_000);

                continue;
            }
            $this->buffer .= $chunk;
        }
    }

    public function close(int $code = 1000): void
    {
        if ($this->socket !== null) {
            @fwrite($this->socket, WebSocketFrames::encode(WebSocketFrames::CLOSE, pack('n', $code), true));
            @fclose($this->socket);
        }
        $this->socket = null;
        $this->buffer = '';
    }

    /**
     * @param array{fin: bool, opcode: int, payload: string} $frame
     */
    private function frame(array $frame): ?string
    {
        switch ($frame['opcode']) {
            case WebSocketFrames::PING:
                $this->write(WebSocketFrames::encode(WebSocketFrames::PONG, $frame['payload'], true));

                return null;
            case WebSocketFrames::PONG:
                return null;
            case WebSocketFrames::CLOSE:
                $code = strlen($frame['payload']) >= 2 ? (int) unpack('n', substr($frame['payload'], 0, 2))[1] : 1005;
                $this->close($code < 4000 ? 1000 : $code);

                throw new GatewayClosed($code, substr($frame['payload'], 2, 120));
            case WebSocketFrames::TEXT:
            case WebSocketFrames::BINARY:
            case 0x0:
                $this->fragments .= $frame['payload'];
                if (strlen($this->fragments) > self::MAX_MESSAGE) {
                    $this->close(1009);

                    throw new GatewayClosed(0, 'message too large');
                }
                if (!$frame['fin']) {
                    return null;
                }
                $message = $this->fragments;
                $this->fragments = '';

                return $message;
            default:
                return null;
        }
    }

    private function write(string $data): void
    {
        $socket = $this->socket;
        if ($socket === null) {
            throw new GatewayClosed(0, 'not connected');
        }
        $deadline = microtime(true) + 10;
        while ($data !== '') {
            $written = @fwrite($socket, $data);
            if ($written === false || ($written === 0 && microtime(true) > $deadline)) {
                $this->socket = null;

                throw new GatewayClosed(0, 'write failed');
            }
            $data = (string) substr($data, $written);
            if ($data !== '') {
                usleep(2000);
            }
        }
    }
}
