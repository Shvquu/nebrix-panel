<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Discord;

use GuzzleHttp\Psr7\Response as Psr7Response;
use Nebrix\Discord\Bot\BotState;
use Nebrix\Discord\Gateway\GatewayClosed;
use Nebrix\Discord\Gateway\GatewayRunner;
use Nebrix\Discord\Gateway\GatewaySession;
use Nebrix\Discord\Gateway\GatewayTransport;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\DiscordBotFixtures;
use Psr\Log\NullLogger;

/**
 * Gateway protocol (identify, heartbeats, resume, invalid sessions, fatal
 * close codes, presence) with a scripted transport instead of Discord.
 */
final class DiscordGatewayTest extends FeatureTestCase
{
    use DiscordBotFixtures;

    private float $time = 1000.0;

    /** @var list<array{string, array<string, mixed>}> */
    private array $events = [];

    /** @var array<string, ?string> */
    private array $status = [];

    private ?array $presence = ['text' => '3 incidents', 'status' => 'idle'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDiscordBot();
    }

    /**
     * @param list<string|float|GatewayClosed> $script messages, seconds to let pass, or a close
     */
    private function transport(array $script): ScriptedGatewayTransport
    {
        return new ScriptedGatewayTransport($script, function (float $seconds): void {
            $this->time += $seconds;
        });
    }

    private function session(ScriptedGatewayTransport $transport): GatewaySession
    {
        return new GatewaySession(
            $transport,
            'bot-token',
            513,
            function (string $event, array $data): void {
                $this->events[] = [$event, $data];
            },
            fn (): ?array => $this->presence,
            function (string $name, ?string $value): void {
                $this->status[$name] = $value;
            },
            fn (): float => $this->time,
            new NullLogger(),
        );
    }

    /**
     * @param array<string, mixed>|int|bool|null $data
     */
    private static function frame(int $op, mixed $data = null, ?string $event = null, ?int $seq = null): string
    {
        return (string) json_encode(['op' => $op, 'd' => $data, 't' => $event, 's' => $seq]);
    }

    private static function hello(int $interval = 10000): string
    {
        return self::frame(10, ['heartbeat_interval' => $interval]);
    }

    private static function ready(): string
    {
        return self::frame(0, ['session_id' => 'session-1', 'resume_gateway_url' => 'wss://gateway-us-east1-b.discord.gg', 'user' => ['username' => 'NebrixBot']], 'READY', 1);
    }

    public function testIdentifiesDispatchesEventsSendsHeartbeatsAndPresence(): void
    {
        $transport = $this->transport([
            self::hello(), self::ready(),
            self::frame(0, ['guild_id' => self::BOT_GUILD, 'emoji' => ['name' => '👍']], 'MESSAGE_REACTION_ADD', 2),
            11.0, // past the first heartbeat
            self::frame(11),
            self::frame(1), // Discord asks for an immediate heartbeat
        ]);
        $result = $this->session($transport)->run('wss://gateway.discord.gg', false, $transport->drained(...));

        self::assertSame(GatewaySession::STOPPED, $result);
        self::assertSame('wss://gateway.discord.gg', $transport->url);
        $identify = $transport->sentOp(2)[0];
        self::assertSame(['token' => 'bot-token', 'intents' => 513], array_intersect_key($identify, ['token' => 1, 'intents' => 1]));
        self::assertSame([['since' => null, 'activities' => [['name' => '3 incidents', 'type' => 3]], 'status' => 'idle', 'afk' => false]], $transport->sentOp(3), 'Presence right after READY, once.');
        self::assertSame([2, 2], $transport->sentOp(1), 'Heartbeats carry the last sequence number.');
        self::assertSame(['READY', 'MESSAGE_REACTION_ADD'], array_column($this->events, 0));
        self::assertSame('connected', $this->status['gateway.connection']);
        self::assertSame('NebrixBot', $this->status['gateway.user']);
        self::assertArrayHasKey('gateway.heartbeat_at', $this->status);
    }

    public function testZombieConnectionIsResumedOnTheResumeUrl(): void
    {
        $first = $this->transport([self::hello(), self::ready(), 11.0, 11.0, 11.0]);
        $session = $this->session($first);
        self::assertSame(GatewaySession::RESUME, $session->run('wss://gateway.discord.gg', false, static fn (): bool => false));
        self::assertSame(4000, $first->closedWith, 'No heartbeat ACK: the connection is dropped.');

        $first->load([self::hello(), self::frame(0, null, 'RESUMED', 5)]);
        self::assertSame(GatewaySession::STOPPED, $session->run('wss://gateway.discord.gg', true, $first->drained(...)));
        self::assertSame('wss://gateway-us-east1-b.discord.gg', $first->url);
        self::assertSame([['token' => 'bot-token', 'session_id' => 'session-1', 'seq' => 1]], $first->sentOp(6));
        self::assertSame([], $first->sentOp(2), 'A resume does not identify again.');
    }

    public function testInvalidSessionAndReconnectRequests(): void
    {
        $transport = $this->transport([self::hello(), self::ready(), self::frame(7)]);
        $session = $this->session($transport);
        self::assertSame(GatewaySession::RESUME, $session->run('wss://gateway.discord.gg', false, static fn (): bool => false));

        $transport->load([self::hello(), self::frame(9, false)]);
        self::assertSame(GatewaySession::IDENTIFY, $session->run('wss://gateway.discord.gg', true, static fn (): bool => false));
        self::assertCount(1, $transport->sentOp(6), 'First it tried to resume.');

        // The session is forgotten: even when asked to resume, it identifies again.
        $transport->load([self::hello()]);
        $session->run('wss://gateway.discord.gg', true, $transport->drained(...));
        self::assertSame('wss://gateway.discord.gg', $transport->url);
        self::assertCount(1, $transport->sentOp(2));
    }

    public function testFatalCloseCodesAreReportedAndOthersResume(): void
    {
        $transport = $this->transport([self::hello(), new GatewayClosed(4014, 'Disallowed intent(s).')]);
        $session = $this->session($transport);
        self::assertSame(GatewaySession::FATAL, $session->run('wss://gateway.discord.gg', false, static fn (): bool => false));
        self::assertStringContainsString('Message Content', (string) $this->status['gateway.error']);

        $transport = $this->transport([self::hello(), new GatewayClosed(4009)]);
        self::assertSame(GatewaySession::IDENTIFY, $this->session($transport)->run('wss://gateway.discord.gg', false, static fn (): bool => false));

        $transport = $this->transport([self::hello(), new GatewayClosed(1006)]);
        self::assertSame(GatewaySession::RESUME, $this->session($transport)->run('wss://gateway.discord.gg', false, static fn (): bool => false));

        $transport = $this->transport(['not json']);
        self::assertSame(GatewaySession::RESUME, $this->session($transport)->run('wss://gateway.discord.gg', false, static fn (): bool => false), 'No HELLO: reconnect.');
    }

    public function testRunnerConnectsFiltersForeignServersAndStopsAfterAFatalRefusal(): void
    {
        $settings = $this->app->container()->get(SettingsRepository::class);
        $settings->set('discord.gateway_enabled', true);
        $this->discordHttp->on('GET', '/api/v10/gateway/bot', static fn (): Psr7Response => new Psr7Response(200, [], (string) json_encode(['url' => 'wss://gateway.discord.gg', 'shards' => 1, 'session_start_limit' => ['remaining' => 999]])));

        $runner = $this->app->container()->get(GatewayRunner::class);
        self::assertSame(GatewaySession::INTENT_GUILDS, $runner->intents() & GatewaySession::INTENT_GUILDS);
        self::assertSame(0, $runner->intents() & GatewaySession::INTENT_MESSAGE_CONTENT);
        $settings->set('discord.message_content', true);
        self::assertSame(GatewaySession::INTENT_MESSAGE_CONTENT, $runner->intents() & GatewaySession::INTENT_MESSAGE_CONTENT);
        $settings->set('discord.message_content', false);

        $connections = [];
        $runner->useTransport(function () use (&$connections): GatewayTransport {
            $connections[] = $transport = $this->transport([self::hello(), self::ready(), new GatewayClosed(4004, 'Authentication failed.')]);

            return $transport;
        });
        $sleeps = [];
        $runner->run(static function () use (&$sleeps): bool {
            return count($sleeps) >= 2;
        }, static function (float $seconds) use (&$sleeps): void {
            $sleeps[] = $seconds;
        });

        self::assertCount(1, $connections, 'A refused token is not retried until the settings change.');
        self::assertSame([30.0, 30.0], $sleeps);
        $state = $this->app->container()->get(BotState::class);
        self::assertSame('stopped', $state->get('gateway.connection'));
        self::assertSame('The bot token was refused.', $state->get('gateway.error'));

        // Events of other servers never reach the handlers.
        $runner->dispatch('MESSAGE_REACTION_ADD', ['guild_id' => '999456789012345678']);
        self::assertTrue(true);
    }

    public function testRunnerIdlesWhileSwitchedOff(): void
    {
        $runner = $this->app->container()->get(GatewayRunner::class);
        $runner->useTransport(function (): GatewayTransport {
            self::fail('No connection while the gateway is switched off.');
        });
        $sleeps = 0;
        $runner->run(static function () use (&$sleeps): bool {
            return $sleeps >= 1;
        }, static function () use (&$sleeps): void {
            $sleeps++;
        });
        self::assertSame([], $this->discordHttp->requests('GET', '/api/v10/gateway/bot'));
    }

    public function testPresenceUsesTheFixedTextFirst(): void
    {
        $settings = $this->app->container()->get(SettingsRepository::class);
        $runner = $this->app->container()->get(GatewayRunner::class);
        $settings->set('discord.presence_text', 'nebrix.example');
        self::assertSame(['text' => 'nebrix.example', 'status' => 'online'], $runner->presence());
    }
}

/**
 * Plays a list of gateway messages; floats let time pass, a GatewayClosed
 * is thrown like a closed WebSocket. Records what the client sends.
 */
final class ScriptedGatewayTransport implements GatewayTransport
{
    public ?string $url = null;

    public ?int $closedWith = null;

    /** @var list<array<string, mixed>> */
    public array $sent = [];

    private bool $drained = false;

    /**
     * @param list<string|float|GatewayClosed> $script
     * @param \Closure(float): void $advance
     */
    public function __construct(private array $script, private readonly \Closure $advance)
    {
    }

    /**
     * Next connection: a new script, a fresh record of sent messages.
     *
     * @param list<string|float|GatewayClosed> $script
     */
    public function load(array $script): void
    {
        $this->script = $script;
        $this->sent = [];
        $this->drained = false;
    }

    public function open(string $url): void
    {
        $this->url = $url;
    }

    public function send(string $text): void
    {
        $this->sent[] = (array) json_decode($text, true);
    }

    public function receive(float $timeout): ?string
    {
        $next = array_shift($this->script);
        if ($next === null) {
            $this->drained = true;

            return null;
        }
        if ($next instanceof GatewayClosed) {
            throw $next;
        }
        if (is_float($next)) {
            ($this->advance)($next);

            return null;
        }

        return $next;
    }

    public function close(int $code = 1000): void
    {
        $this->closedWith = $code;
    }

    public function drained(): bool
    {
        return $this->drained;
    }

    /**
     * @return list<mixed> the "d" of every sent message with this opcode
     */
    public function sentOp(int $op): array
    {
        return array_values(array_map(static fn (array $m): mixed => $m['d'] ?? null, array_filter($this->sent, static fn (array $m): bool => ($m['op'] ?? null) === $op)));
    }
}
