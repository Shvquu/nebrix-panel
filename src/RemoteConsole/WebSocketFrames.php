<?php

declare(strict_types=1);

namespace Nebrix\RemoteConsole;

/**
 * Minimal WebSocket frame codec (RFC 6455) for relays that inspect
 * messages. Frames from browsers must be masked, frames from servers must
 * not; extensions (RSV bits) are not supported.
 */
final class WebSocketFrames
{
    public const TEXT = 0x1;
    public const BINARY = 0x2;
    public const CLOSE = 0x8;
    public const PING = 0x9;
    public const PONG = 0xA;

    /**
     * Takes one complete frame from the start of $buffer.
     *
     * @return array{fin: bool, opcode: int, payload: string}|null|false null = incomplete, false = protocol violation or too large
     */
    public static function take(string &$buffer, bool $masked, int $maxPayload): array|null|false
    {
        if (strlen($buffer) < 2) {
            return null;
        }
        $first = ord($buffer[0]);
        $second = ord($buffer[1]);
        if (($first & 0x70) !== 0 || (($second & 0x80) !== 0) !== $masked) {
            return false;
        }
        $length = $second & 0x7F;
        $offset = 2;
        if ($length === 126) {
            if (strlen($buffer) < 4) {
                return null;
            }
            $length = unpack('n', substr($buffer, 2, 2))[1];
            $offset = 4;
        } elseif ($length === 127) {
            if (strlen($buffer) < 10) {
                return null;
            }
            $parts = unpack('N2', substr($buffer, 2, 8));
            if ($parts[1] !== 0) {
                return false;
            }
            $length = $parts[2];
            $offset = 10;
        }
        if ($length > $maxPayload) {
            return false;
        }
        $mask = '';
        if ($masked) {
            if (strlen($buffer) < $offset + 4) {
                return null;
            }
            $mask = substr($buffer, $offset, 4);
            $offset += 4;
        }
        if (strlen($buffer) < $offset + $length) {
            return null;
        }
        $payload = substr($buffer, $offset, $length);
        $buffer = (string) substr($buffer, $offset + $length);
        if ($masked && $length > 0) {
            $payload ^= str_repeat($mask, intdiv($length, 4) + 1);
            $payload = substr($payload, 0, $length);
        }
        $opcode = $first & 0x0F;
        // Control frames: at most 125 bytes, never fragmented.
        if ($opcode >= 0x8 && ($length > 125 || ($first & 0x80) === 0)) {
            return false;
        }

        return ['fin' => ($first & 0x80) !== 0, 'opcode' => $opcode, 'payload' => $payload];
    }

    /** Encodes a complete (unfragmented) frame; frames towards a server are masked. */
    public static function encode(int $opcode, string $payload, bool $mask): string
    {
        $length = strlen($payload);
        $header = chr(0x80 | ($opcode & 0x0F));
        $maskBit = $mask ? 0x80 : 0;
        if ($length < 126) {
            $header .= chr($maskBit | $length);
        } elseif ($length < 65536) {
            $header .= chr($maskBit | 126) . pack('n', $length);
        } else {
            $header .= chr($maskBit | 127) . pack('NN', 0, $length);
        }
        if (!$mask) {
            return $header . $payload;
        }
        $key = random_bytes(4);
        $masked = $length > 0 ? substr($payload ^ str_repeat($key, intdiv($length, 4) + 1), 0, $length) : '';

        return $header . $key . $masked;
    }
}
