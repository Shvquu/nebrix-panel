<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Authorization\Permission;
use Nebrix\Core\Clock;
use Nebrix\Core\Config;
use Nebrix\Database\Connection;
use Nebrix\Discord\Bot\BotState;
use Nebrix\Discord\Bot\BotTokenStatus;
use Nebrix\Discord\Bot\CommandRegistrar;
use Nebrix\Discord\Bot\InteractionDispatcher;
use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Integration\IntegrationException;
use Nebrix\Settings\SettingsRepository;

/**
 * Admin → Discord: setup checklist (application, bot, server, public key,
 * interactions endpoint, gateway worker), command registration and the
 * messages of the bot. Secrets are only shown as "set".
 */
final class DiscordBotController extends Controller
{
    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly BotState $state,
        private readonly CommandRegistrar $registrar,
        private readonly InteractionDispatcher $dispatcher,
        private readonly Config $config,
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly BotTokenStatus $tokenStatus,
    ) {
    }

    public function index(Request $request): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        $state = $this->state->all();
        $heartbeat = $state['gateway.heartbeat_at']['value'] ?? null;
        $commands = [];
        foreach ($this->dispatcher->commands() as $name => $handler) {
            $definition = $handler->definition();
            $commands[] = ['name' => $name, 'name_de' => $definition['name_localizations']['de'] ?? $name, 'description' => (string) ($definition['description'] ?? '')];
        }

        return $this->render($request, 'admin/discord/index.twig', [
            'checks' => [
                ['label' => 'Application ID', 'ok' => $this->settings->string('discord.client_id') !== ''],
                ['label' => 'Bot token', 'ok' => $this->settings->isSet('discord.bot_token')],
                ['label' => 'Server ID', 'ok' => $this->settings->string('discord.guild_id') !== ''],
                ['label' => 'Application public key', 'ok' => $this->settings->string('discord.public_key') !== ''],
                ['label' => 'Slash commands and buttons switched on', 'ok' => $this->settings->bool('discord.commands_enabled')],
                ['label' => 'Gateway switched on', 'ok' => $this->settings->bool('discord.gateway_enabled')],
            ],
            'token_refused' => $this->tokenStatus->refusal(),
            'endpoint' => $endpoint = rtrim($this->config->string('app.url'), '/') . '/discord/interactions',
            'endpoint_https' => str_starts_with($endpoint, 'https://'),
            'endpoint_verified' => $state['endpoint.verified'] ?? null,
            'endpoint_refused' => $state['endpoint.refused'] ?? null,
            'invite' => $this->inviteUrl(),
            'gateway' => [
                'connection' => $state['gateway.connection']['value'] ?? 'never',
                'user' => $state['gateway.user']['value'] ?? null,
                'heartbeat' => $heartbeat,
                'error' => $state['gateway.error']['value'] ?? null,
                // No heartbeat for 3 minutes although switched on: no worker is running (cron task missing, process died).
                'stale' => $this->settings->bool('discord.gateway_enabled') && $this->stale($state['gateway.heartbeat_at']['updated_at'] ?? null),
                'command' => 'cd ' . rtrim($this->config->string('paths.base'), '/') . ' && ' . self::cliBinary(PHP_BINARY) . ' bin/nebrix discord:gateway --max-time=3600',
            ],
            'registered' => $state['commands.registered'] ?? null,
            'commands' => $commands,
            'messages' => $this->db->fetchAll('SELECT `kind`, `status`, COUNT(*) AS `n`, MAX(`updated_at`) AS `last` FROM `nx_discord_messages` GROUP BY `kind`, `status` ORDER BY `kind`, `status`'),
            'failed' => $this->db->fetchAll("SELECT `kind`, `ref`, `channel_id`, `last_error`, `updated_at` FROM `nx_discord_messages` WHERE `status` = 'failed' ORDER BY `updated_at` DESC LIMIT 10"),
        ]);
    }

    /**
     * The PHP command line binary of the running PHP version: web requests run
     * in PHP-FPM (Plesk: /opt/plesk/php/8.4/sbin/php-fpm → …/bin/php). Only
     * derived from the path, without touching the file system: Plesk's
     * open_basedir forbids looking at files outside the webspace.
     */
    public static function cliBinary(string $binary): string
    {
        if ($binary === '') {
            // PHP_BINARY is empty with some SAPIs (e.g. Apache mod_php).
            return 'php';
        }
        if (preg_match('#^(.*)/sbin/php-fpm[0-9.]*$#', $binary, $match) === 1) {
            return $match[1] . '/bin/php';
        }
        if (str_contains(basename($binary), 'fpm') || str_contains(basename($binary), 'cgi')) {
            return 'php';
        }

        return $binary;
    }

    private function stale(?string $heartbeatAt): bool
    {
        if ($heartbeatAt === null) {
            return true;
        }
        $time = strtotime($heartbeatAt);

        return $time === false || $this->clock->now()->getTimestamp() - $time > 180;
    }

    /** Asks Discord whether the saved bot token works; clears a remembered refusal. */
    public function checkToken(Request $request): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        $result = $this->tokenStatus->check();
        $this->audit($request, 'discord.token_checked', null, null, ['result' => $result === null ? 'unreachable' : ($result ? 'valid' : 'refused')]);
        match ($result) {
            true => $this->flash($request, 'success', 'Discord accepted the bot token. Role sync and messages continue.'),
            false => $this->flash($request, 'error', 'Discord refuses the bot token (401). Copy a new token in the developer portal (Bot → Reset token) and save it in the settings.'),
            null => $this->flash($request, 'error', 'The token could not be checked: no token saved or Discord not reachable.'),
        };

        return $this->redirect('/admin/discord');
    }

    public function registerCommands(Request $request): Response
    {
        $this->authorize($request, Permission::DISCORD_MANAGE);
        try {
            $names = $this->registrar->register();
            $this->audit($request, 'discord.commands_registered', null, null, ['commands' => $names]);
            $this->flash($request, 'success', 'Commands registered on the Discord server.');
        } catch (IntegrationException $exception) {
            $this->flash($request, 'error', 'Discord refused the registration: ' . mb_substr($exception->getMessage(), 0, 200));
        }

        return $this->redirect('/admin/discord');
    }

    /**
     * OAuth2 link that adds the bot to a server with the permissions the
     * features need (view channels, send messages and in threads, embed
     * links, add reactions, read history, manage roles, manage threads,
     * create private threads) and the applications.commands scope.
     */
    private function inviteUrl(): ?string
    {
        $client = $this->settings->string('discord.client_id');
        if ($client === '') {
            return null;
        }
        $permissions = (1 << 10) | (1 << 11) | (1 << 38) | (1 << 14) | (1 << 6) | (1 << 16) | (1 << 28) | (1 << 34) | (1 << 36);

        return 'https://discord.com/oauth2/authorize?' . http_build_query(['client_id' => $client, 'scope' => 'bot applications.commands', 'permissions' => (string) $permissions], '', '&', PHP_QUERY_RFC3986);
    }
}
