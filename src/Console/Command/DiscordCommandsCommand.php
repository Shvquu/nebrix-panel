<?php

declare(strict_types=1);

namespace Nebrix\Console\Command;

use Nebrix\Console\Command;
use Nebrix\Console\Input;
use Nebrix\Console\Output;
use Nebrix\Discord\Bot\CommandRegistrar;
use Nebrix\Integration\IntegrationException;

/** bin/nebrix discord:commands – registers the slash commands on the Discord server. */
final class DiscordCommandsCommand implements Command
{
    public function __construct(private readonly CommandRegistrar $registrar)
    {
    }

    public static function description(): string
    {
        return 'Register the slash commands of the Discord bot on the configured server';
    }

    public function run(Input $input, Output $output): int
    {
        try {
            $names = $this->registrar->register();
        } catch (IntegrationException $exception) {
            $output->error($exception->getMessage());

            return 1;
        }
        $output->line(sprintf('%d command(s) registered: %s', count($names), implode(', ', $names)));

        return 0;
    }
}
