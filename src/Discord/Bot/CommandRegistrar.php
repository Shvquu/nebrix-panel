<?php

declare(strict_types=1);

namespace Nebrix\Discord\Bot;

use Nebrix\Integration\Discord\DiscordClient;
use Nebrix\Integration\IntegrationException;
use Nebrix\Settings\SettingsRepository;

/**
 * Registers the enabled slash commands as guild commands of the
 * configured server (one bulk request). Commands of disabled features are
 * removed by the same request.
 */
final class CommandRegistrar
{
    public function __construct(
        private readonly InteractionDispatcher $dispatcher,
        private readonly DiscordClient $client,
        private readonly SettingsRepository $settings,
        private readonly BotState $state,
    ) {
    }

    /**
     * @return list<string> names of the registered commands
     *
     * @throws IntegrationException when Discord refuses the request or is not configured
     */
    public function register(): array
    {
        $token = $this->settings->string('discord.bot_token');
        $application = $this->settings->string('discord.client_id');
        $guild = $this->settings->string('discord.guild_id');
        if ($token === '' || $application === '' || $guild === '') {
            throw new IntegrationException('Enter the application ID, the bot token and the server ID first.');
        }
        $definitions = [];
        foreach ($this->dispatcher->commands() as $handler) {
            $definitions[] = $handler->definition();
        }
        $registered = $this->client->overwriteGuildCommands($token, $application, $guild, $definitions);
        $names = array_values(array_map(static fn (array $command): string => (string) ($command['name'] ?? ''), $registered));
        $this->state->set('commands.registered', implode(', ', $names));

        return $names;
    }
}
