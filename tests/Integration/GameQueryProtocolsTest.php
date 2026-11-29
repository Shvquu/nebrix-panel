<?php

declare(strict_types=1);

namespace Nebrix\Tests\Integration;

use Nebrix\Live\Query\MinecraftPing;
use Nebrix\Live\Query\QueryException;
use Nebrix\Live\Query\SourceQuery;
use PHPUnit\Framework\TestCase;

/**
 * Minecraft Server List Ping (TCP) and Steam A2S_INFO (UDP) against local
 * fake servers: answers, challenge, timeouts and malformed packets.
 */
final class GameQueryProtocolsTest extends TestCase
{
    /** @var resource|null */
    private $process = null;

    private string $portFile = '';

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        if ($this->portFile !== '' && is_file($this->portFile)) {
            unlink($this->portFile);
        }
    }

    private function fake(string $protocol, string $mode): int
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->portFile = $this->portFile !== '' ? $this->portFile : (string) tempnam(sys_get_temp_dir(), 'nxgq');
        file_put_contents($this->portFile, '');
        $this->process = proc_open([PHP_BINARY, __DIR__ . '/../Support/game_query_server.php', $this->portFile, $protocol, $mode], [], $pipes);
        for ($i = 0; $i < 100 && trim((string) file_get_contents($this->portFile)) === ''; $i++) {
            usleep(20_000);
        }

        return (int) trim((string) file_get_contents($this->portFile));
    }

    public function testMinecraftServerListPing(): void
    {
        $result = (new MinecraftPing())->query('127.0.0.1', $this->fake('minecraft', 'ok'), 1.5);
        self::assertSame(3, $result['players']);
        self::assertSame(20, $result['max_players']);
        self::assertSame('Paper 1.21.1', $result['version']);
        self::assertSame('Welcome to <b>Survival</b>!', $result['motd'], 'Formatting codes and line breaks are removed (escaping is the template\'s job).');
        self::assertGreaterThanOrEqual(0, $result['latency_ms']);
    }

    public function testMinecraftFailuresAreBoundedInTime(): void
    {
        foreach (['silent', 'garbage', 'huge', 'short'] as $mode) {
            $port = $this->fake('minecraft', $mode);
            $started = microtime(true);
            try {
                (new MinecraftPing())->query('127.0.0.1', $port, 0.4);
                self::fail('Mode ' . $mode . ' must fail.');
            } catch (QueryException) {
                self::assertLessThan(1.0, microtime(true) - $started, 'Mode ' . $mode . ' respects the timeout.');
            }
        }

        // Nobody listening.
        $port = $this->fake('minecraft', 'ok');
        proc_terminate($this->process);
        usleep(100_000);
        $this->expectException(QueryException::class);
        (new MinecraftPing())->query('127.0.0.1', $port, 0.4);
    }

    public function testSourceQueryWithAndWithoutChallenge(): void
    {
        foreach (['challenge', 'direct'] as $mode) {
            $result = (new SourceQuery())->query('127.0.0.1', $this->fake('source', $mode), 1.5);
            self::assertSame(['Nebrix Rust #1', 'Procedural Map', 42, 100, 2, '2591'], [$result['name'], $result['map'], $result['players'], $result['max_players'], $result['bots'], $result['version']], $mode);
        }
    }

    public function testSourceQueryRejectsBrokenAnswersInTime(): void
    {
        foreach (['malformed', 'split', 'silent'] as $mode) {
            $port = $this->fake('source', $mode);
            $started = microtime(true);
            try {
                (new SourceQuery())->query('127.0.0.1', $port, 0.4);
                self::fail('Mode ' . $mode . ' must fail.');
            } catch (QueryException) {
                self::assertLessThan(1.0, microtime(true) - $started, 'Mode ' . $mode . ' respects the timeout.');
            }
        }
    }
}
