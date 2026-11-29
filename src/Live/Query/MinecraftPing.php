<?php

declare(strict_types=1);

namespace Nebrix\Live\Query;

/**
 * Minecraft "Server List Ping" (Java Edition 1.7+, TCP): handshake with
 * next state "status", status request, JSON response with version,
 * players and description. One connection, a hard deadline for connect
 * and read, a size limit for the answer; every length is checked.
 */
final class MinecraftPing
{
    private const MAX_RESPONSE = 131072;

    /**
     * @return array{players: int, max_players: int, version: string, motd: string, latency_ms: int}
     *
     * @throws QueryException
     */
    public function query(string $ip, int $port, float $timeout = 1.5): array
    {
        $started = microtime(true);
        $deadline = $started + $timeout;
        $address = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        $socket = @stream_socket_client('tcp://' . $address . ':' . $port, $errno, $error, $timeout);
        if ($socket === false) {
            throw new QueryException('No connection: ' . $error);
        }
        try {
            stream_set_blocking($socket, false);
            $host = substr($ip, 0, 255);
            $handshake = "\x00" . self::varInt(-1) . self::varInt(strlen($host)) . $host . pack('n', $port) . self::varInt(1);
            $this->write($socket, self::varInt(strlen($handshake)) . $handshake . "\x01\x00", $deadline);

            $buffer = '';
            $length = null;
            $headerLength = 0;
            while ($length === null || strlen($buffer) < $headerLength + $length) {
                $chunk = $this->read($socket, $deadline);
                $buffer .= $chunk;
                if ($length === null && ($header = self::readVarInt($buffer, 0)) !== null) {
                    [$length, $headerLength] = $header;
                    if ($length < 3 || $length > self::MAX_RESPONSE) {
                        throw new QueryException('Invalid response length.');
                    }
                }
                if (strlen($buffer) > self::MAX_RESPONSE + 5) {
                    throw new QueryException('Response too large.');
                }
            }
            $latency = (int) round((microtime(true) - $started) * 1000);
        } finally {
            fclose($socket);
        }

        $packet = substr($buffer, $headerLength, (int) $length);
        $id = self::readVarInt($packet, 0);
        if ($id === null || $id[0] !== 0) {
            throw new QueryException('Unexpected packet.');
        }
        $string = self::readVarInt($packet, $id[1]);
        if ($string === null || $string[0] < 2 || $string[1] + $string[0] > strlen($packet)) {
            throw new QueryException('Invalid status string.');
        }
        [$jsonLength, $offset] = $string;
        $status = json_decode(substr($packet, $offset, $jsonLength), true, 32);
        if (!is_array($status) || !is_array($status['players'] ?? null) || !is_array($status['version'] ?? null)) {
            throw new QueryException('Invalid status JSON.');
        }

        return [
            'players' => max(0, min(1000000, (int) ($status['players']['online'] ?? 0))),
            'max_players' => max(0, min(1000000, (int) ($status['players']['max'] ?? 0))),
            'version' => self::clean(is_string($status['version']['name'] ?? null) ? $status['version']['name'] : '', 60),
            'motd' => self::clean(self::chatText($status['description'] ?? ''), 200),
            'latency_ms' => $latency,
        ];
    }

    /** Plain text of a chat component (string, {"text", "extra": [...]}). */
    private static function chatText(mixed $component, int $depth = 0): string
    {
        if (is_string($component)) {
            return $component;
        }
        if (!is_array($component) || $depth > 8) {
            return '';
        }
        $text = is_string($component['text'] ?? null) ? $component['text'] : '';
        foreach (is_array($component['extra'] ?? null) ? $component['extra'] : [] as $extra) {
            $text .= self::chatText($extra, $depth + 1);
        }

        return $text;
    }

    /** Removes formatting codes (§x) and control characters, limits the length. */
    public static function clean(string $text, int $max): string
    {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $text = (string) preg_replace('/\x{00A7}./u', '', $text);
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);

        return mb_substr(trim((string) preg_replace('/ {2,}/', ' ', $text)), 0, $max);
    }

    private static function varInt(int $value): string
    {
        $value &= 0xFFFFFFFF;
        $bytes = '';
        do {
            $byte = $value & 0x7F;
            $value >>= 7;
            $bytes .= chr($value !== 0 ? $byte | 0x80 : $byte);
        } while ($value !== 0);

        return $bytes;
    }

    /**
     * Reads a VarInt at $offset.
     *
     * @return array{0: int, 1: int}|null value and the offset after it; null when the buffer ends first
     */
    private static function readVarInt(string $buffer, int $offset): ?array
    {
        $value = 0;
        for ($i = 0; $i < 5; $i++) {
            if ($offset >= strlen($buffer)) {
                return null;
            }
            $byte = ord($buffer[$offset++]);
            $value |= ($byte & 0x7F) << (7 * $i);
            if (($byte & 0x80) === 0) {
                return [$value > 0x7FFFFFFF ? $value - 0x100000000 : $value, $offset];
            }
        }

        throw new QueryException('Invalid VarInt.');
    }

    /**
     * @param resource $socket
     */
    private function write($socket, string $data, float $deadline): void
    {
        while ($data !== '') {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new QueryException('Timeout.');
            }
            $read = null;
            $write = [$socket];
            $except = null;
            if (@stream_select($read, $write, $except, (int) $remaining, (int) (fmod($remaining, 1) * 1_000_000)) < 1) {
                throw new QueryException('Timeout.');
            }
            $written = @fwrite($socket, $data);
            if ($written === false) {
                throw new QueryException('Connection lost.');
            }
            $data = (string) substr($data, $written);
        }
    }

    /**
     * @param resource $socket
     */
    private function read($socket, float $deadline): string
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
        $chunk = @fread($socket, 16384);
        if ($chunk === false || ($chunk === '' && feof($socket))) {
            throw new QueryException('Connection closed.');
        }

        return $chunk;
    }
}
