<?php

declare(strict_types=1);

namespace Nebrix\Live;

use Nebrix\Audit\AuditLogger;
use Nebrix\Auth\User;
use Nebrix\Authorization\Gate;
use Nebrix\Authorization\Permission;
use Nebrix\Core\Clock;
use Nebrix\Core\Config;
use Nebrix\Database\Connection;
use Nebrix\Integration\Integration;
use Nebrix\Integration\IntegrationException;
use Nebrix\Integration\IntegrationManager;
use Nebrix\Integration\IntegrationType;
use Nebrix\RemoteConsole\ConsoleSessions;
use Nebrix\RemoteConsole\PterodactylConsoleFilter;
use Nebrix\Repository\UserRepository;
use Nebrix\Security\UnsafeUrlException;
use Nebrix\Security\UrlGuard;
use Nebrix\Service\Service;
use Nebrix\Service\ServiceRepository;
use Nebrix\Settings\SettingsRepository;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Live console of game servers (Pterodactyl/Wings) through the console
 * proxy.
 *
 * The panel fetches the Wings socket URL and a short-lived token with the
 * client API key of an admin account (GET /api/client/servers/{id}/websocket)
 * and stores them encrypted in a single-use console session (60 s). The
 * browser connects to the panel's console proxy only; the proxy opens the
 * Wings socket with the Origin of the Pterodactyl panel (so Wings need not
 * allow the panel's origin), authenticates with the token and filters the
 * messages (PterodactylConsoleFilter): view permission = log only, manage
 * permission = commands and power signals (rate-limited, audit-logged).
 *
 * The session is bound to the user and the granted mode (customer or
 * staff, log only or commands). While the relay runs, the proxy re-checks
 * the user's rights (rights()) before every command, power signal and
 * token refresh and at least every RECHECK_SECONDS: no access any more
 * ends the session, lost manage rights make it read-only. A game console
 * session lasts at most MAX_LIFETIME_SECONDS; the page then reconnects
 * with a new session.
 */
class GameConsole
{
    public const PROTOCOL = 'pterodactyl';

    public const MODE_CUSTOMER = 'customer';
    public const MODE_STAFF = 'staff';

    /** Rights of a running relay are re-checked at least this often. */
    public const RECHECK_SECONDS = 120;

    /** Maximum duration of one game console session (the page reconnects). */
    public const MAX_LIFETIME_SECONDS = 7200;

    /** @var array<int, list<float>> user => times of recent commands (console proxy process) */
    private array $recent = [];

    public function __construct(
        private readonly IntegrationManager $integrations,
        private readonly ConsoleSessions $sessions,
        private readonly UrlGuard $guard,
        private readonly ServiceRepository $services,
        private readonly Connection $db,
        private readonly AuditLogger $audit,
        private readonly PowerState $power,
        private readonly SettingsRepository $settings,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
        private readonly ServiceAccess $access,
        private readonly UserRepository $users,
        private readonly Clock $clock,
    ) {
    }

    /** Active game server on a Pterodactyl integration with a client API key. */
    public function supports(Service $service): bool
    {
        if (!$service->isActive() || $service->category !== 'minecraft' || $service->integrationId === null || (string) $service->remote('identifier', '') === '') {
            return false;
        }
        try {
            $integration = $this->integrations->get($service->integrationId);
        } catch (IntegrationException) {
            return false;
        }

        return $integration->type === IntegrationType::PTERODACTYL && $integration->enabled && $integration->hasSecret('client_api_key');
    }

    /**
     * Issues a single-use console session for the browser, bound to the
     * user and the granted mode (staff: opened from the administration).
     *
     * @return array{url: string, expires_in: int}
     *
     * @throws IntegrationException
     */
    public function open(Service $service, User $user, ?string $ip, bool $canCommand, bool $staff = false): array
    {
        if (!$this->supports($service)) {
            throw new IntegrationException('The console is not available for this server.');
        }
        $integration = $this->integrations->get((int) $service->integrationId);
        $credentials = $this->integrations->pterodactyl($integration)->websocket((string) $service->remote('identifier'));

        return $this->sessions->issue($service, $user, $ip, $this->target($integration, $credentials['socket']) + [
            'protocol' => self::PROTOCOL,
            'options' => ['token' => $credentials['token'], 'can_command' => $canCommand, 'mode' => $staff ? self::MODE_STAFF : self::MODE_CUSTOMER],
        ]);
    }

    /** A new console token for a running relay (Wings announced "token expiring"). */
    public function freshToken(int $serviceId): ?string
    {
        try {
            $this->db->ensureAlive();
            $service = $this->services->find($serviceId);
            if ($service === null || !$this->supports($service)) {
                return null;
            }

            return $this->integrations->pterodactyl($this->integrations->get((int) $service->integrationId))->websocket((string) $service->remote('identifier'))['token'];
        } catch (Throwable $exception) {
            $this->logger->warning('Console token could not be renewed', ['service' => $serviceId, 'message' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * The rights a user still has on a game console (re-checked by the
     * console proxy while a relay runs): null = none (the session ends),
     * false = log only, true = commands and power signals. The same rules
     * as when the console is opened: active user and an active game server
     * with console; staff need services.manage, customers their own service
     * or one shared with services.view (commands: services.manage and the
     * owner's customer group may manage services). Fails closed.
     */
    public function rights(int $serviceId, int $userId, string $mode): ?bool
    {
        try {
            $this->db->ensureAlive();
            $user = $this->users->find($userId);
            $service = $this->services->find($serviceId);
            if ($user === null || !$user->isActive() || $service === null || !$this->supports($service)) {
                return null;
            }
            if ($mode === self::MODE_STAFF) {
                // A new gate: the role permissions must not come from a cache of the long-running proxy.
                return (new Gate($this->db))->allows($user, Permission::SERVICES_MANAGE) ? true : null;
            }
            if ($this->access->find($user, $serviceId) === null) {
                return null;
            }

            return $this->access->mayManage($user, $service);
        } catch (Throwable $exception) {
            $this->logger->warning('Console permissions could not be checked; the session ends', ['service' => $serviceId, 'user' => $userId, 'message' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * The message filter for a redeemed console session (console proxy).
     *
     * @param array<string, mixed> $target
     */
    public function filter(array $target): ?PterodactylConsoleFilter
    {
        $options = is_array($target['options'] ?? null) ? $target['options'] : [];
        $token = $options['token'] ?? null;
        if (($target['protocol'] ?? '') !== self::PROTOCOL || !is_string($token) || $token === '') {
            return null;
        }
        $serviceId = (int) ($target['service_id'] ?? 0);
        $userId = (int) ($target['user_id'] ?? 0);
        $ip = is_string($target['client_ip'] ?? null) ? $target['client_ip'] : null;
        $mode = ($options['mode'] ?? null) === self::MODE_STAFF ? self::MODE_STAFF : self::MODE_CUSTOMER;

        return new PterodactylConsoleFilter(
            $token,
            ($options['can_command'] ?? false) === true,
            fn (): ?string => $this->freshToken($serviceId),
            fn (string $kind, string $value): bool => $this->command($serviceId, $userId, $ip, $kind, $value),
            function (string $state) use ($serviceId): void {
                $this->db->ensureAlive();
                $this->power->record($serviceId, $state, 'console');
            },
            authorize: fn (): ?bool => $this->rights($serviceId, $userId, $mode),
            clock: fn (): int => $this->clock->now()->getTimestamp(),
            recheckSeconds: self::RECHECK_SECONDS,
            maxLifetime: self::MAX_LIFETIME_SECONDS,
            // Admin-only Wings events (installation log, error details) for staff only.
            detailed: $mode === self::MODE_STAFF,
        );
    }

    /** Origin of the console proxy for the Content Security Policy of the console page. */
    public function proxyOrigin(): string
    {
        $url = parse_url($this->config->string('console.ws_url'));

        return sprintf('%s://%s%s', $url['scheme'] ?? 'wss', $url['host'] ?? 'localhost', isset($url['port']) ? ':' . $url['port'] : '');
    }

    /**
     * Rate limit (per user, within this proxy process) and audit log of a
     * command or power signal.
     */
    private function command(int $serviceId, int $userId, ?string $ip, string $kind, string $value): bool
    {
        $now = microtime(true);
        $limit = max(1, $this->settings->int('live.console_commands_per_minute'));
        $recent = array_values(array_filter($this->recent[$userId] ?? [], static fn (float $time): bool => $time > $now - 60));
        if (count($recent) >= $limit) {
            $this->recent[$userId] = $recent;

            return false;
        }
        $recent[] = $now;
        $this->recent[$userId] = $recent;

        try {
            $this->db->ensureAlive();
            if ($kind === 'power') {
                $this->audit->log($userId, 'service.game_console_power', 'service', $serviceId, ['signal' => $value], $ip);
                $this->power->recordAction($serviceId, $value);
            } else {
                $this->audit->log($userId, 'service.game_console_command', 'service', $serviceId, ['command' => mb_substr($value, 0, 200)], $ip);
            }
        } catch (Throwable $exception) {
            // Without an audit entry the command is not sent.
            $this->logger->error('Console command could not be audit-logged', ['service' => $serviceId, 'message' => $exception->getMessage()]);

            return false;
        }

        return true;
    }

    /**
     * Connection data of the Wings socket: address validated by the URL
     * guard and pinned, TLS verification per integration, Origin = the
     * Pterodactyl panel (accepted by Wings without extra configuration).
     *
     * @return array{scheme: string, host: string, ip: string, port: int, path: string, headers: array<string, string>, verify_tls: bool}
     *
     * @throws IntegrationException
     */
    private function target(Integration $integration, string $socket): array
    {
        $parts = parse_url($socket);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'], $parts['path'])) {
            throw new IntegrationException('Invalid console address.');
        }
        $secure = strtolower($parts['scheme']) === 'wss';
        $hostPort = (str_contains($parts['host'], ':') && !str_starts_with($parts['host'], '[') ? '[' . $parts['host'] . ']' : $parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
        try {
            $checked = $this->guard->validateUrl(($secure ? 'https' : 'http') . '://' . $hostPort);
        } catch (UnsafeUrlException $exception) {
            throw new IntegrationException('Console address rejected: ' . $exception->getMessage());
        }
        $panel = parse_url((string) $integration->config('base_url'));
        $origin = sprintf('%s://%s%s', strtolower((string) ($panel['scheme'] ?? 'https')), strtolower((string) ($panel['host'] ?? '')), isset($panel['port']) ? ':' . $panel['port'] : '');

        return [
            'scheme' => $secure ? 'wss' : 'ws',
            'host' => $checked['host'],
            'ip' => $checked['ip'],
            'port' => $checked['port'],
            'path' => $parts['path'],
            'headers' => ['Origin' => $origin],
            'verify_tls' => (bool) $integration->config('verify_tls', true),
        ];
    }
}
