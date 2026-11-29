<?php

declare(strict_types=1);

namespace Nebrix\Live\Query;

/**
 * Steam/Source A2S_INFO over UDP (Rust, ARK, Valheim, CS, Garry's Mod, …),
 * including the challenge that servers send since 2020: the request is
 * repeated with the 4 challenge bytes. Split (multi-packet) answers are not
 * supported. Every read is bounds-checked; a hard deadline covers the
 * whole exchange.
 */
final class SourceQuery
{
    private const REQUEST = "\xFF\xFF\xFF\xFFTSource Engine Query\x00";
    private const MAX_PACKET = 4096;

    /**
     * @return array{name: string, map: string, players: int, max_players: int, bots: int, version: string, latency_ms: int}
     *
     * @throws QueryException
     */
    public function query(string $ip, int $port, float $timeout = 1.5): array
    {
        $started = microtime(true);
        $deadline = $started + $timeout;
        $address = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        $socket = @stream_socket_client('udp://' . $address . ':' . $port, $errno, $error, $timeout);
        if ($socket === false) {
            throw new QueryException('No socket: ' . $error);
        }
        try {
            stream_set_blocking($socket, false);
            $request = self::REQUEST;
            for ($round = 0; $round < 3; $round++) {
                if (@fwrite($socket, $request) === false) {
                    throw new QueryException('Send failed.');
                }
                $packet = $this->receive($socket, $deadline);
                if (strlen($packet) < 5) {
                    throw new QueryException('Packet too short.');
                }
                $header = substr($packet, 0, 4);
                if ($header === "\xFE\xFF\xFF\xFF") {
                    throw new QueryException('Split answers are not supported.');
                }
                if ($header !== "\xFF\xFF\xFF\xFF") {
                    throw new QueryException('Invalid packet header.');
                }
                $type = $packet[4];
                if ($type === 'A') {
                    if (strlen($packet) !== 9) {
                        throw new QueryException('Invalid challenge.');
                    }
                    $request = self::REQUEST . substr($packet, 5, 4);
                    continue;
                }
                if ($type !== 'I') {
                    throw new QueryException('Unexpected answer.');
                }

                return self::parse($packet, (int) round((microtime(true) - $started) * 1000));
            }
        } finally {
            fclose($socket);
        }

        throw new QueryException('Too many challenges.');
    }

    /**
     * @return array{name: string, map: string, players: int, max_players: int, bots: int, version: string, latency_ms: int}
     */
    private static function parse(string $packet, int $latency): array
    {
        $offset = 5;
        self::byte($packet, $offset); // protocol
        $name = self::string($packet, $offset);
        $map = self::string($packet, $offset);
        self::string($packet, $offset); // folder
        self::string($packet, $offset); // game
        if ($offset + 2 > strlen($packet)) {
            throw new QueryException('Truncated answer.');
        }
        $appId = unpack('v', substr($packet, $offset, 2))[1];
        $offset += 2;
        $players = self::byte($packet, $offset);
        $max = self::byte($packet, $offset);
        $bots = self::byte($packet, $offset);
        foreach (['type', 'environment', 'visibility', 'vac'] as $field) {
            self::byte($packet, $offset);
        }
        if ($appId === 2400) {
            // The Ship: mode, witnesses, duration.
            $offset += 3;
        }
        $version = $offset < strlen($packet) ? self::string($packet, $offset) : '';

        return [
            'name' => MinecraftPing::clean($name, 120),
            'map' => MinecraftPing::clean($map, 60),
            'players' => $players,
            'max_players' => $max,
            'bots' => $bots,
            'version' => MinecraftPing::clean($version, 40),
            'latency_ms' => $latency,
        ];
    }

    private static function byte(string $packet, int &$offset): int
    {
        if ($offset >= strlen($packet)) {
            throw new QueryException('Truncated answer.');
        }

        return ord($packet[$offset++]);
    }

    private static function string(string $packet, int &$offset): string
    {
        $end = strpos($packet, "\x00", $offset);
        if ($end === false) {
            throw new QueryException('Unterminated string.');
        }
        $value = substr($packet, $offset, $end - $offset);
        $offset = $end + 1;

        return $value;
    }

    /**
     * @param resource $socket
     */
    private function receive($socket, float $deadline): string
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new QueryException('Timeout.');
        }
        $read = [$socket];
        $write = null;
        $except = null;
        if (@stream_select($read, $write, $except, (int) $remaining, (int) (fmod($remaining, 1) * 1_000_000)) < 1) {
            throw new QueryException('Timeout.');
        }
        $packet = @fread($socket, self::MAX_PACKET);
        if ($packet === false || $packet === '') {
            throw new QueryException('No answer.');
        }

        return $packet;
    }
}
