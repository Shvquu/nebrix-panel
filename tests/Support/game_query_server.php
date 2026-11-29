<?php

declare(strict_types=1);

/*
 * Fake game servers for the status query tests (local only).
 * Usage: php game_query_server.php <port-file> <minecraft|source> <mode>
 *
 * minecraft (TCP, one client): ok | garbage | silent | huge | short
 * source (UDP, up to 4 packets): challenge | direct | malformed | silent | split
 */

[$portFile, $protocol, $mode] = [$argv[1], $argv[2], $argv[3] ?? 'ok'];

$varInt = static function (int $value): string {
    $value &= 0xFFFFFFFF;
    $bytes = '';
    do {
        $byte = $value & 0x7F;
        $value >>= 7;
        $bytes .= chr($value !== 0 ? $byte | 0x80 : $byte);
    } while ($value !== 0);

    return $bytes;
};

if ($protocol === 'minecraft') {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $name = (string) stream_socket_get_name($server, false);
    file_put_contents($portFile, substr($name, strrpos($name, ':') + 1));
    $client = stream_socket_accept($server, 10);
    if ($client === false) {
        exit(1);
    }
    // Handshake + status request (both small, usually one segment).
    $request = '';
    $deadline = microtime(true) + 3;
    while (!str_ends_with($request, "\x01\x00") && microtime(true) < $deadline) {
        $chunk = fread($client, 1024);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $request .= $chunk;
    }
    if ($mode === 'silent') {
        sleep(5);
        exit(0);
    }
    if ($mode === 'garbage') {
        fwrite($client, random_bytes(64));
        exit(0);
    }
    if ($mode === 'huge') {
        fwrite($client, $varInt(5000000) . "\x00");
        sleep(2);
        exit(0);
    }
    $json = json_encode([
        'version' => ['name' => 'Paper 1.21.1', 'protocol' => 767],
        'players' => ['max' => 20, 'online' => 3, 'sample' => [['name' => 'Steve', 'id' => '00000000-0000-0000-0000-000000000000']]],
        'description' => ['text' => "\u{00A7}aWelcome ", 'extra' => [['text' => 'to <b>Survival</b>'], ['text' => "\u{00A7}r!\n"]]],
        'favicon' => 'data:image/png;base64,' . base64_encode(random_bytes(3000)),
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $packet = "\x00" . $varInt(strlen($json)) . $json;
    $frame = $varInt(strlen($packet)) . $packet;
    if ($mode === 'short') {
        fwrite($client, substr($frame, 0, 40));
        exit(0);
    }
    // Sent in two parts: the client must collect the whole packet.
    fwrite($client, substr($frame, 0, 100));
    usleep(50_000);
    fwrite($client, substr($frame, 100));
    usleep(200_000);
    exit(0);
}

$server = stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
$name = (string) stream_socket_get_name($server, false);
file_put_contents($portFile, substr($name, strrpos($name, ':') + 1));
$request = "\xFF\xFF\xFF\xFFTSource Engine Query\x00";
$info = "\xFF\xFF\xFF\xFFI" . chr(17) . "Nebrix Rust #1\x00Procedural Map\x00rust\x00Rust\x00" . pack('v', 0) . chr(42) . chr(100) . chr(2) . 'dlr' . chr(1) . "2591\x00" . chr(0x80) . pack('v', 28015);
for ($i = 0; $i < 4; $i++) {
    $read = [$server];
    $write = $except = null;
    if (stream_select($read, $write, $except, 5) < 1) {
        exit(0);
    }
    $packet = stream_socket_recvfrom($server, 1500, 0, $peer);
    if ($mode === 'silent') {
        continue;
    }
    if ($mode === 'split') {
        stream_socket_sendto($server, "\xFE\xFF\xFF\xFF" . str_repeat('x', 20), 0, $peer);
        continue;
    }
    if ($mode === 'malformed') {
        stream_socket_sendto($server, "\xFF\xFF\xFF\xFFI" . chr(17) . 'Name without end', 0, $peer);
        continue;
    }
    if ($mode === 'challenge' && $packet === $request) {
        stream_socket_sendto($server, "\xFF\xFF\xFF\xFFA" . "\x0A\x0B\x0C\x0D", 0, $peer);
        continue;
    }
    if ($mode === 'challenge' && $packet !== $request . "\x0A\x0B\x0C\x0D") {
        continue;
    }
    stream_socket_sendto($server, $info, 0, $peer);
}
