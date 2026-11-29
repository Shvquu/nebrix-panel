<?php

declare(strict_types=1);

/*
 * Fake Wings console WebSocket for the game console relay tests.
 * Usage: php ws_wings_server.php <port-file> <expected-origin> <log-file>
 *
 * Serves one client. The handshake must use the path of a server socket
 * and the Origin of the Pterodactyl panel. Every masked client message is
 * appended to the log file (one JSON per line). Protocol:
 *  - {"event":"auth","args":[token]}: "jwt.one.sig" and "jwt.two.sig" are
 *    accepted ("auth success"), anything else gets "jwt error";
 *  - "send logs": console output with ANSI colours, a status event and an
 *    event the relay must drop ("secret");
 *  - "send command" "expire": "token expiring"; other commands are echoed
 *    as console output "> <command>";
 *  - "set state" <signal>: status "starting" (start) or "stopping".
 */

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, $errstr);
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
file_put_contents($argv[1], substr($name, strrpos($name, ':') + 1));
$origin = $argv[2] ?? '';
$log = $argv[3] ?? '/dev/null';

$client = stream_socket_accept($server, 15);
if ($client === false) {
    exit(1);
}

$request = '';
while (!str_contains($request, "\r\n\r\n") && ($chunk = fread($client, 4096)) !== false && $chunk !== '') {
    $request .= $chunk;
}
preg_match('/^Sec-WebSocket-Key: (\S+)\r$/mi', $request, $key);
$valid = preg_match('#^GET /api/servers/[a-f0-9-]{36}/ws HTTP/1\.1\r$#m', $request) === 1
    && str_contains($request, "\r\nOrigin: {$origin}\r\n")
    && !preg_match('/^Authorization:/mi', $request)
    && isset($key[1]);
if (!$valid) {
    fwrite($client, "HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\n\r\n");
    exit(0);
}
fwrite($client, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: " . base64_encode(sha1($key[1] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true)) . "\r\n\r\n");

$send = static function (string $event, array $args = []) use ($client): void {
    $payload = json_encode(['event' => $event, 'args' => $args], JSON_UNESCAPED_SLASHES);
    $length = strlen($payload);
    $header = chr(0x81) . ($length < 126 ? chr($length) : chr(126) . pack('n', $length));
    fwrite($client, $header . $payload);
};

$buffer = '';
while (($chunk = fread($client, 8192)) !== false && $chunk !== '') {
    $buffer .= $chunk;
    while (strlen($buffer) >= 6) {
        $opcode = ord($buffer[0]) & 0x0F;
        $length = ord($buffer[1]) & 0x7F;
        $offset = 2;
        if ($length === 126) {
            $length = unpack('n', substr($buffer, 2, 2))[1];
            $offset = 4;
        }
        if ((ord($buffer[1]) & 0x80) === 0 || strlen($buffer) < $offset + 4 + $length) {
            break;
        }
        $mask = substr($buffer, $offset, 4);
        $payload = '';
        for ($i = 0; $i < $length; $i++) {
            $payload .= $buffer[$offset + 4 + $i] ^ $mask[$i % 4];
        }
        $buffer = substr($buffer, $offset + 4 + $length);
        if ($opcode === 0x8) {
            exit(0);
        }
        file_put_contents($log, $payload . "\n", FILE_APPEND);
        $message = json_decode($payload, true);
        $event = $message['event'] ?? '';
        $arg = $message['args'][0] ?? null;
        if ($event === 'auth') {
            in_array($arg, ['jwt.one.sig', 'jwt.two.sig'], true) ? $send('auth success', $arg === 'jwt.two.sig' ? ['renewed'] : []) : $send('jwt error', ['invalid token']);
        } elseif ($event === 'send logs') {
            $send('console output', ["\e[33mLoading world\e[0m <b>spawn</b>"]);
            $send('secret', ['ptlc_leak']);
            $send('console output', ['Done (3.2s)! For help, type "help"']);
            $send('status', ['running']);
        } elseif ($event === 'send command' && $arg === 'expire') {
            $send('token expiring');
        } elseif ($event === 'send command') {
            $send('console output', ['> ' . $arg]);
        } elseif ($event === 'set state') {
            $send('status', [$arg === 'start' ? 'starting' : 'stopping']);
        }
    }
}
