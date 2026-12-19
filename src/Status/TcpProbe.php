<?php

declare(strict_types=1);

namespace Nebrix\Status;

/**
 * Checks whether TCP ports accept connections. All targets are connected
 * at the same time (non-blocking connect + stream_select), so one run takes
 * at most the longest timeout instead of the sum of all timeouts. Only the
 * TCP handshake is made; nothing is sent and the connection is closed at once.
 */
class TcpProbe
{
    /**
     * @param array<array-key, array{host: string, port: int, timeout: int}> $targets
     * @return array<array-key, array{up: bool, latency_ms: int|null, error: string|null}> by the keys of $targets
     */
    public function probe(array $targets): array
    {
        $results = [];
        $pending = [];
        $started = [];
        $deadlines = [];
        foreach ($targets as $key => $target) {
            $host = $target['host'];
            $address = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '[' . $host . ']' : $host;
            $started[$key] = hrtime(true);
            $deadlines[$key] = $started[$key] + max(1, $target['timeout']) * 1_000_000_000;
            $errno = 0;
            $errstr = '';
            // The host name is resolved here (blocking); the handshake runs in the background.
            $stream = @stream_socket_client(
                'tcp://' . $address . ':' . $target['port'],
                $errno,
                $errstr,
                max(1, $target['timeout']),
                STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT,
            );
            if ($stream === false) {
                $results[$key] = ['up' => false, 'latency_ms' => null, 'error' => self::message($errstr !== '' ? $errstr : 'Connection failed')];
                continue;
            }
            stream_set_blocking($stream, false);
            $pending[$key] = $stream;
        }

        while ($pending !== []) {
            $now = hrtime(true);
            foreach ($pending as $key => $stream) {
                if ($now >= $deadlines[$key]) {
                    $results[$key] = ['up' => false, 'latency_ms' => null, 'error' => 'Timed out'];
                    fclose($stream);
                    unset($pending[$key]);
                }
            }
            if ($pending === []) {
                break;
            }
            $wait = max(1, intdiv(min(array_intersect_key($deadlines, $pending)) - $now, 1000));
            $write = $pending;
            $except = $pending;
            $read = null;
            $ready = @stream_select($read, $write, $except, intdiv($wait, 1_000_000), $wait % 1_000_000);
            if ($ready === false) {
                foreach ($pending as $key => $stream) {
                    $results[$key] = ['up' => false, 'latency_ms' => null, 'error' => 'Check failed'];
                    fclose($stream);
                }
                break;
            }
            foreach ($write + $except as $key => $stream) {
                if (!isset($pending[$key])) {
                    continue;
                }
                $latency = (int) round((hrtime(true) - $started[$key]) / 1_000_000);
                // A writable socket without a peer address means the handshake failed (e.g. refused).
                $peer = @stream_socket_get_name($stream, true);
                $results[$key] = $peer !== false && !isset($except[$key])
                    ? ['up' => true, 'latency_ms' => $latency, 'error' => null]
                    : ['up' => false, 'latency_ms' => null, 'error' => self::socketError($stream)];
                fclose($stream);
                unset($pending[$key]);
            }
        }

        $ordered = [];
        foreach (array_keys($targets) as $key) {
            $ordered[$key] = $results[$key];
        }

        return $ordered;
    }

    /** @param resource $stream */
    private static function socketError($stream): string
    {
        if (function_exists('socket_import_stream')) {
            $socket = @socket_import_stream($stream);
            if ($socket !== false && $socket !== null) {
                $code = @socket_get_option($socket, SOL_SOCKET, SO_ERROR);
                if (is_int($code) && $code !== 0) {
                    return self::message(socket_strerror($code));
                }
            }
        }

        return 'Connection refused';
    }

    private static function message(string $error): string
    {
        if (str_contains($error, 'getaddrinfo')) {
            return 'The host name could not be resolved';
        }

        return mb_substr(trim($error), 0, 255);
    }
}
