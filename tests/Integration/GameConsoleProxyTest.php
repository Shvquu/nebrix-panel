<?php

declare(strict_types=1);

namespace Nebrix\Tests\Integration;

use Nebrix\RemoteConsole\PterodactylConsoleFilter;
use Nebrix\RemoteConsole\RelayFilter;
use Nebrix\RemoteConsole\WebSocketFrames;
use Nebrix\RemoteConsole\WebSocketProxy;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Game server console relay end to end: browser → console proxy (message
 * filter) → fake Wings socket in a child process.
 */
final class GameConsoleProxyTest extends TestCase
{
    private const ORIGIN = 'https://panel.example.test';
    private const PANEL = 'https://203.0.113.20';

    /** @var resource|null */
    private $process = null;

    private string $portFile = '';

    private string $logFile = '';

    /** @var list<array{0: string, 1: string}> */
    private array $commands = [];

    /** @var list<string> */
    private array $states = [];

    private int $allowed = 100;

    /** Rights the filter's re-check reports (null = access revoked). */
    private ?bool $rights = true;

    /** The filter's clock (Unix seconds). */
    private int $now = 1_000_000;

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        foreach ([$this->portFile, $this->logFile] as $file) {
            if ($file !== '' && is_file($file)) {
                unlink($file);
            }
        }
    }

    private function wings(): int
    {
        $this->portFile = (string) tempnam(sys_get_temp_dir(), 'nxwp');
        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'nxwl');
        file_put_contents($this->portFile, '');
        $this->process = proc_open([PHP_BINARY, __DIR__ . '/../Support/ws_wings_server.php', $this->portFile, self::PANEL, $this->logFile], [], $pipes);
        for ($i = 0; $i < 100 && trim((string) file_get_contents($this->portFile)) === ''; $i++) {
            usleep(20_000);
        }

        return (int) trim((string) file_get_contents($this->portFile));
    }

    private function proxy(int $port, bool $canCommand, ?string $protocol = 'pterodactyl', bool $withFilters = true): WebSocketProxy
    {
        $redeemed = false;

        return new WebSocketProxy(
            function (string $token) use ($port, $canCommand, $protocol, &$redeemed): ?array {
                if ($token !== str_repeat('ab', 32) || $redeemed) {
                    return null;
                }
                $redeemed = true;

                return [
                    'service_id' => 7, 'user_id' => 3, 'scheme' => 'ws', 'host' => '127.0.0.1', 'ip' => '127.0.0.1', 'port' => $port,
                    'path' => '/api/servers/0f8c0a3e-4b1e-4c62-9a43-9d2c7e3b1a55/ws', 'headers' => ['Origin' => self::PANEL], 'verify_tls' => true,
                    'protocol' => $protocol, 'options' => ['token' => 'jwt.one.sig', 'can_command' => $canCommand], 'client_ip' => '198.51.100.7',
                ];
            },
            new NullLogger(),
            self::ORIGIN,
            filters: $withFilters ? fn (array $target): ?RelayFilter => new PterodactylConsoleFilter(
                (string) $target['options']['token'],
                $target['options']['can_command'] === true,
                static fn (): ?string => 'jwt.two.sig',
                function (string $kind, string $value): bool {
                    if (count($this->commands) >= $this->allowed) {
                        return false;
                    }
                    $this->commands[] = [$kind, $value];

                    return true;
                },
                function (string $state): void {
                    $this->states[] = $state;
                },
                authorize: fn (): ?bool => $this->rights,
                clock: fn (): int => $this->now,
                recheckSeconds: 120,
                maxLifetime: 7200,
            ) : null,
        );
    }

    /**
     * @return resource
     */
    private function browser(string $address, string $origin = self::ORIGIN)
    {
        $socket = stream_socket_client('tcp://' . $address, $errno, $error, 2);
        self::assertNotFalse($socket, $error);
        fwrite($socket, "GET /console/ws?token=" . str_repeat('ab', 32) . " HTTP/1.1\r\nHost: panel.example.test\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . 'Sec-WebSocket-Key: ' . base64_encode(random_bytes(16)) . "\r\nSec-WebSocket-Version: 13\r\nOrigin: {$origin}\r\n\r\n");
        stream_set_blocking($socket, false);

        return $socket;
    }

    /**
     * @param resource $socket
     * @param array<string, mixed> $message
     */
    private function send($socket, array $message): void
    {
        fwrite($socket, WebSocketFrames::encode(WebSocketFrames::TEXT, json_encode($message, JSON_THROW_ON_ERROR), true));
    }

    /**
     * Reads until a message with the event arrives; returns all messages received meanwhile.
     *
     * @param resource $socket
     * @return list<array<string, mixed>>
     */
    private function until(WebSocketProxy $proxy, $socket, string $event, string &$buffer, bool $handshake = false): array
    {
        $messages = [];
        for ($i = 0; $i < 200; $i++) {
            $proxy->tick(0.02);
            $buffer .= (string) fread($socket, 65536);
            if ($handshake) {
                if (!str_contains($buffer, "\r\n\r\n")) {
                    continue;
                }
                [$head, $buffer] = explode("\r\n\r\n", $buffer, 2);
                self::assertStringStartsWith('HTTP/1.1 101', $head);
                $handshake = false;
            }
            while (is_array($frame = WebSocketFrames::take($buffer, false, 1048576))) {
                $message = $frame['opcode'] === WebSocketFrames::TEXT ? json_decode($frame['payload'], true) : ['event' => 'frame:' . $frame['opcode']];
                $messages[] = $message;
                if (($message['event'] ?? '') === $event) {
                    return $messages;
                }
            }
            if (feof($socket)) {
                break;
            }
        }

        return $messages;
    }

    /** @return list<array<string, mixed>> what Wings received */
    private function wingsLog(): array
    {
        return array_map(static fn (string $line): array => json_decode($line, true), array_values(array_filter(explode("\n", (string) file_get_contents($this->logFile)))));
    }

    public function testManagersSeeTheLogAndSendCommandsThroughTheRelay(): void
    {
        $proxy = $this->proxy($this->wings(), true);
        $browser = $this->browser($proxy->listen('127.0.0.1:0'));
        $buffer = '';

        $messages = $this->until($proxy, $browser, 'auth success', $buffer, true);
        self::assertSame([['event' => 'auth success', 'args' => []]], $messages, 'The proxy authenticated upstream itself.');

        // A forged authentication from the browser never reaches Wings.
        $this->send($browser, ['event' => 'auth', 'args' => ['forged']]);
        $this->send($browser, ['event' => 'send logs', 'args' => [null]]);
        $messages = $this->until($proxy, $browser, 'status', $buffer);
        self::assertSame(['console output', 'console output', 'status'], array_column($messages, 'event'), 'Unknown upstream events are dropped.');
        self::assertSame("\e[33mLoading world\e[0m <b>spawn</b>", $messages[0]['args'][0], 'Output is passed as data; the page escapes it.');
        self::assertStringNotContainsString('ptlc_leak', json_encode($messages, JSON_THROW_ON_ERROR));
        self::assertSame(['running'], $this->states);

        $this->send($browser, ['event' => 'send command', 'args' => ['say hello']]);
        self::assertSame([['event' => 'console output', 'args' => ['> say hello']]], $this->until($proxy, $browser, 'console output', $buffer));
        $this->send($browser, ['event' => 'set state', 'args' => ['start']]);
        self::assertSame('starting', $this->until($proxy, $browser, 'status', $buffer)[0]['args'][0]);
        self::assertSame([['command', 'say hello'], ['power', 'start']], $this->commands, 'Commands and power signals are rate-limited and audit-logged through the callback.');

        // Invalid input is refused by the proxy.
        $this->send($browser, ['event' => 'send command', 'args' => ["stop\nop me"]]);
        self::assertSame([['event' => 'panel', 'args' => ['invalid']]], $this->until($proxy, $browser, 'panel', $buffer));
        $this->send($browser, ['event' => 'set state', 'args' => ['format']]);
        self::assertSame('invalid', $this->until($proxy, $browser, 'panel', $buffer)[0]['args'][0]);
        $this->allowed = 2;
        $this->send($browser, ['event' => 'send command', 'args' => ['list']]);
        self::assertSame('rate_limited', $this->until($proxy, $browser, 'panel', $buffer)[0]['args'][0]);

        // Wings announces the end of the token: the proxy authenticates again with a fresh one.
        $this->allowed = 100;
        $this->send($browser, ['event' => 'send command', 'args' => ['expire']]);
        self::assertSame([['event' => 'auth success', 'args' => ['renewed']]], $this->until($proxy, $browser, 'auth success', $buffer));

        $received = $this->wingsLog();
        self::assertSame(['auth', 'send logs', 'send command', 'set state', 'send command', 'auth'], array_column($received, 'event'));
        self::assertSame(['jwt.one.sig'], $received[0]['args']);
        self::assertSame(['jwt.two.sig'], $received[5]['args']);
        $proxy->shutdown();
    }

    public function testViewersOnlyReadTheLog(): void
    {
        $proxy = $this->proxy($this->wings(), false);
        $browser = $this->browser($proxy->listen('127.0.0.1:0'));
        $buffer = '';
        $this->until($proxy, $browser, 'auth success', $buffer, true);

        $this->send($browser, ['event' => 'send command', 'args' => ['op attacker']]);
        self::assertSame([['event' => 'panel', 'args' => ['read_only']]], $this->until($proxy, $browser, 'panel', $buffer));
        $this->send($browser, ['event' => 'set state', 'args' => ['kill']]);
        self::assertSame('read_only', $this->until($proxy, $browser, 'panel', $buffer)[0]['args'][0]);
        $this->send($browser, ['event' => 'send logs', 'args' => []]);
        self::assertSame('Done (3.2s)! For help, type "help"', $this->until($proxy, $browser, 'status', $buffer)[1]['args'][0]);

        self::assertSame(['auth', 'send logs'], array_column($this->wingsLog(), 'event'), 'Nothing but the log request reached Wings.');
        self::assertSame([], $this->commands);

        // Binary and oversized frames end the session.
        fwrite($browser, WebSocketFrames::encode(WebSocketFrames::BINARY, 'x', true));
        $messages = $this->until($proxy, $browser, 'frame:8', $buffer);
        self::assertSame('frame:8', end($messages)['event'] ?? null);
        for ($i = 0; $i < 20 && $proxy->connectionCount() > 0; $i++) {
            $proxy->tick(0.02);
        }
        self::assertSame(0, $proxy->connectionCount());
        $proxy->shutdown();
    }

    /**
     * Regression (security review): the relay re-checks the permissions
     * while it runs – the proxy ticks the filter, so a revoked user's
     * console ends even when nothing is sent.
     */
    public function testTheProxyEndsRelaysWhoseAccessEndedWithoutTraffic(): void
    {
        $proxy = $this->proxy($this->wings(), true);
        $browser = $this->browser($proxy->listen('127.0.0.1:0'));
        $buffer = '';
        $this->until($proxy, $browser, 'auth success', $buffer, true);

        $this->rights = null;
        $this->now += 119;
        self::assertSame([], $this->until($proxy, $browser, 'panel', $buffer), 'Not before the next check is due.');
        self::assertSame(1, $proxy->connectionCount());

        $this->now += 1;
        $messages = $this->until($proxy, $browser, 'frame:8', $buffer);
        self::assertSame([['event' => 'panel', 'args' => ['access_revoked']], ['event' => 'frame:8']], $messages);
        for ($i = 0; $i < 20 && $proxy->connectionCount() > 0; $i++) {
            $proxy->tick(0.02);
        }
        self::assertSame(0, $proxy->connectionCount());
        self::assertSame(['auth'], array_column($this->wingsLog(), 'event'), 'Nothing else reached Wings.');
        $proxy->shutdown();
    }

    public function testGameConsoleRelaysEndAfterTwoHours(): void
    {
        $proxy = $this->proxy($this->wings(), true);
        $browser = $this->browser($proxy->listen('127.0.0.1:0'));
        $buffer = '';
        $this->until($proxy, $browser, 'auth success', $buffer, true);

        $this->now += 7200;
        self::assertSame([['event' => 'panel', 'args' => ['session_expired']], ['event' => 'frame:8']], $this->until($proxy, $browser, 'frame:8', $buffer), 'The page reconnects with a new session.');
        $proxy->shutdown();
    }

    public function testFilteredProtocolsAreNeverRelayedRaw(): void
    {
        $proxy = $this->proxy(9, true, 'pterodactyl', false);
        $browser = $this->browser($proxy->listen('127.0.0.1:0'));
        $response = '';
        for ($i = 0; $i < 100 && !str_contains($response, "\r\n\r\n"); $i++) {
            $proxy->tick(0.02);
            $response .= (string) fread($browser, 4096);
        }
        self::assertStringStartsWith('HTTP/1.1 502', $response, 'Without a filter the game console is refused.');
        $proxy->shutdown();
    }

    public function testFrameCodecRejectsMalformedFrames(): void
    {
        $buffer = WebSocketFrames::encode(WebSocketFrames::TEXT, str_repeat('a', 300), true);
        $frame = WebSocketFrames::take($buffer, true, 4096);
        self::assertIsArray($frame);
        self::assertSame(str_repeat('a', 300), $frame['payload']);
        self::assertSame('', $buffer);

        $unmasked = WebSocketFrames::encode(WebSocketFrames::TEXT, 'x', false);
        self::assertFalse(WebSocketFrames::take($unmasked, true, 4096), 'Browser frames must be masked.');
        $large = WebSocketFrames::encode(WebSocketFrames::TEXT, str_repeat('b', 5000), true);
        self::assertFalse(WebSocketFrames::take($large, true, 4096));
        $partial = substr(WebSocketFrames::encode(WebSocketFrames::TEXT, 'hello', true), 0, 5);
        self::assertNull(WebSocketFrames::take($partial, true, 4096));
        $rsv = chr(0xC1) . chr(0x80) . 'abcd';
        self::assertFalse(WebSocketFrames::take($rsv, true, 4096), 'Extensions are not negotiated.');
        $longPing = WebSocketFrames::encode(WebSocketFrames::PING, str_repeat('p', 126), false);
        self::assertFalse(WebSocketFrames::take($longPing, false, 4096));

        // The filter ignores garbage and answers pings itself.
        $filter = new PterodactylConsoleFilter('jwt.one.sig', true, static fn (): ?string => null, static fn (): bool => true, static function (): void {
        });
        $result = $filter->fromClient(WebSocketFrames::encode(WebSocketFrames::TEXT, 'not json', true) . WebSocketFrames::encode(WebSocketFrames::PING, 'hi', true));
        self::assertSame('', $result['upstream']);
        self::assertSame(WebSocketFrames::encode(WebSocketFrames::PONG, 'hi', false), $result['client']);
        self::assertFalse($result['close']);
        $expired = $filter->fromUpstream(WebSocketFrames::encode(WebSocketFrames::TEXT, '{"event":"token expired","args":[]}', false));
        self::assertTrue($expired['close'], 'Without a fresh token the session ends.');
    }
}
