<?php

declare(strict_types=1);

namespace Nebrix\Discord\Gateway;

use Closure;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * One connection to the Discord gateway (API v10, JSON): hello, identify
 * or resume, heartbeats with acknowledgement check, dispatch of events,
 * presence updates. run() returns how the caller should continue:
 *
 * - RESUME: reconnect and resume the session (network error, op 7, zombie)
 * - IDENTIFY: reconnect with a new session (session invalid)
 * - FATAL: stop (token or intents refused by Discord; needs an admin)
 * - STOPPED: the stop callback asked to end
 */
final class GatewaySession
{
    public const RESUME = 'resume';
    public const IDENTIFY = 'identify';
    public const FATAL = 'fatal';
    public const STOPPED = 'stopped';

    public const INTENT_GUILDS = 1;
    public const INTENT_GUILD_MESSAGES = 1 << 9;
    public const INTENT_GUILD_MESSAGE_REACTIONS = 1 << 10;
    public const INTENT_MESSAGE_CONTENT = 1 << 15;

    /** Close codes after which reconnecting cannot help (token, shards, version, intents). */
    private const FATAL_CODES = [4004 => 'The bot token was refused.', 4010 => 'Invalid shard.', 4011 => 'Sharding required.', 4012 => 'Invalid API version.', 4013 => 'Invalid intents.', 4014 => 'Intents not allowed: enable them in the developer portal (Message Content) or switch the setting off.'];

    /** Close codes after which the session cannot be resumed. */
    private const NEW_SESSION_CODES = [4007, 4009];

    private ?string $sessionId = null;

    private ?string $resumeUrl = null;

    private ?int $sequence = null;

    private ?string $lastPresence = null;

    private string $fatalReason = '';

    private int $fatalCode = 0;

    /**
     * @param Closure(string, array<string, mixed>): void $dispatch event name, data
     * @param Closure(): (array{text: string, status: string}|null) $presence
     * @param Closure(string, ?string): void $status gateway state for the admin page (name, value)
     * @param Closure(): float $now seconds (microtime)
     */
    public function __construct(
        private readonly GatewayTransport $transport,
        #[\SensitiveParameter] private readonly string $token,
        private readonly int $intents,
        private readonly Closure $dispatch,
        private readonly Closure $presence,
        private readonly Closure $status,
        private readonly Closure $now,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param Closure(): bool $shouldStop
     * @param (Closure(): bool)|null $stillValid checked every minute; false (gateway switched off, token or server changed) ends the session
     * @param int $stopCode close code when $shouldStop ends the session: 1000 ends the Discord session,
     *                      4000 keeps it resumable for the next process (handover, see export())
     */
    public function run(string $url, bool $resume, Closure $shouldStop, ?Closure $stillValid = null, int $stopCode = 1000): string
    {
        $resume = $resume && $this->sessionId !== null && $this->sequence !== null;
        try {
            $this->transport->open($resume && $this->resumeUrl !== null ? $this->resumeUrl : $url);
            $hello = $this->decode($this->transport->receive(15.0));
            if ($hello === null || (int) ($hello['op'] ?? -1) !== 10) {
                $this->transport->close(4000);

                return self::RESUME;
            }
            $interval = max(1.0, ((int) ($hello['d']['heartbeat_interval'] ?? 41250)) / 1000);
            $nextBeat = ($this->now)() + $interval * (mt_rand(1, 1000) / 1000);
            $acknowledged = true;
            $nextPresence = 0.0;

            if ($resume) {
                $this->send(6, ['token' => $this->token, 'session_id' => $this->sessionId, 'seq' => $this->sequence]);
            } else {
                $this->identify();
            }

            while (true) {
                if ($shouldStop()) {
                    $this->transport->close($stopCode);
                    if ($stopCode === 1000) {
                        $this->forget();
                    }

                    return self::STOPPED;
                }
                $now = ($this->now)();
                if ($now >= $nextBeat) {
                    if (!$acknowledged) {
                        // Zombie connection: no ACK for the last heartbeat.
                        $this->transport->close(4000);

                        return self::RESUME;
                    }
                    $this->send(1, $this->sequence);
                    $acknowledged = false;
                    $nextBeat = $now + $interval;
                }
                if ($now >= $nextPresence) {
                    if ($stillValid !== null && !$stillValid()) {
                        $this->transport->close(1000);
                        $this->forget();

                        return self::IDENTIFY;
                    }
                    $this->updatePresence();
                    $nextPresence = $now + 60;
                }

                $message = $this->decode($this->transport->receive(min(1.0, max(0.05, $nextBeat - $now))));
                if ($message === null) {
                    continue;
                }
                if (isset($message['s']) && is_int($message['s'])) {
                    $this->sequence = $message['s'];
                }
                switch ((int) ($message['op'] ?? -1)) {
                    case 0:
                        $this->event((string) ($message['t'] ?? ''), is_array($message['d'] ?? null) ? $message['d'] : []);
                        if (in_array($message['t'] ?? null, ['READY', 'RESUMED'], true)) {
                            // Set the status right after the (re)connect instead of within a minute.
                            $nextPresence = 0.0;
                        }
                        break;
                    case 1:
                        $this->send(1, $this->sequence);
                        break;
                    case 7:
                        $this->transport->close(4000);

                        return self::RESUME;
                    case 9:
                        $this->transport->close(4000);
                        if (($message['d'] ?? false) !== true) {
                            $this->forget();

                            return self::IDENTIFY;
                        }

                        return self::RESUME;
                    case 11:
                        $acknowledged = true;
                        ($this->status)('gateway.heartbeat_at', gmdate('Y-m-d H:i:s'));
                        break;
                    default:
                        break;
                }
            }
        } catch (GatewayClosed $closed) {
            ($this->status)('gateway.connection', 'disconnected');
            if (isset(self::FATAL_CODES[$closed->closeCode])) {
                $this->fatalReason = self::FATAL_CODES[$closed->closeCode];
                $this->fatalCode = $closed->closeCode;
                ($this->status)('gateway.error', $this->fatalReason);

                return self::FATAL;
            }
            if (in_array($closed->closeCode, self::NEW_SESSION_CODES, true)) {
                $this->forget();

                return self::IDENTIFY;
            }
            $this->logger->info('Discord gateway closed', ['code' => $closed->closeCode, 'message' => $closed->getMessage()]);

            return self::RESUME;
        }
    }

    /**
     * The resumable session, for a process that takes over the connection
     * (cron mode on shared hosting); null when there is none.
     *
     * @return array{session_id: string, sequence: int, resume_url: string|null}|null
     */
    public function export(): ?array
    {
        if ($this->sessionId === null || $this->sequence === null) {
            return null;
        }

        return ['session_id' => $this->sessionId, 'sequence' => $this->sequence, 'resume_url' => $this->resumeUrl];
    }

    /**
     * Continues a session exported by an earlier process. Discord answers an
     * expired session with "invalid session", then a new one is identified.
     *
     * @param array<string, mixed> $session
     */
    public function import(array $session): bool
    {
        $id = $session['session_id'] ?? null;
        $sequence = $session['sequence'] ?? null;
        $url = $session['resume_url'] ?? null;
        if (!is_string($id) || preg_match('/^[A-Za-z0-9_-]{8,128}$/', $id) !== 1 || !is_int($sequence) || $sequence < 0) {
            return false;
        }
        $this->sessionId = $id;
        $this->sequence = $sequence;
        $this->resumeUrl = is_string($url) && preg_match('#^wss://[a-z0-9.-]+\.discord(app)?\.(gg|com)$#', $url) === 1 ? $url : null;

        return true;
    }

    public function fatalCode(): int
    {
        return $this->fatalCode;
    }

    public function fatalReason(): string
    {
        return $this->fatalReason;
    }

    private function identify(): void
    {
        $this->send(2, [
            'token' => $this->token,
            'intents' => $this->intents,
            'properties' => ['os' => PHP_OS_FAMILY, 'browser' => 'nebrix', 'device' => 'nebrix'],
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function event(string $name, array $data): void
    {
        if ($name === 'READY') {
            $this->sessionId = is_string($data['session_id'] ?? null) ? $data['session_id'] : null;
            $url = is_string($data['resume_gateway_url'] ?? null) ? $data['resume_gateway_url'] : null;
            $this->resumeUrl = $url !== null && preg_match('#^wss://[a-z0-9.-]+\.discord(app)?\.(gg|com)$#', $url) === 1 ? $url : null;
            $user = is_array($data['user'] ?? null) ? $data['user'] : [];
            ($this->status)('gateway.connection', 'connected');
            ($this->status)('gateway.user', mb_substr((string) ($user['username'] ?? ''), 0, 100));
            ($this->status)('gateway.error', null);
            $this->lastPresence = null;
        } elseif ($name === 'RESUMED') {
            ($this->status)('gateway.connection', 'connected');
        }
        try {
            ($this->dispatch)($name, $data);
        } catch (Throwable $exception) {
            $this->logger->error('Discord gateway event failed', ['event' => $name, 'error' => $exception->getMessage(), 'exception' => $exception::class]);
        }
    }

    private function updatePresence(): void
    {
        try {
            $presence = ($this->presence)();
        } catch (Throwable $exception) {
            $this->logger->warning('Discord presence failed', ['error' => $exception->getMessage()]);

            return;
        }
        if ($presence === null || $this->sessionId === null) {
            return;
        }
        $status = in_array($presence['status'], ['online', 'idle', 'dnd'], true) ? $presence['status'] : 'online';
        $payload = [
            'since' => null,
            'activities' => [['name' => mb_substr($presence['text'], 0, 120), 'type' => 3]],
            'status' => $status,
            'afk' => false,
        ];
        $key = json_encode($payload);
        if ($key === $this->lastPresence) {
            return;
        }
        $this->send(3, $payload);
        $this->lastPresence = $key === false ? null : $key;
    }

    private function forget(): void
    {
        $this->sessionId = null;
        $this->sequence = null;
        $this->resumeUrl = null;
    }

    private function send(int $op, mixed $data): void
    {
        $this->transport->send((string) json_encode(['op' => $op, 'd' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(?string $message): ?array
    {
        if ($message === null) {
            return null;
        }
        $decoded = json_decode($message, true);

        return is_array($decoded) ? $decoded : null;
    }
}
