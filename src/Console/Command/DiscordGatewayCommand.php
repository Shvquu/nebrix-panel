<?php

declare(strict_types=1);

namespace Nebrix\Console\Command;

use Nebrix\Console\Command;
use Nebrix\Console\Input;
use Nebrix\Console\Output;
use Nebrix\Discord\Gateway\GatewayRunner;

/**
 * bin/nebrix discord:gateway – keeps the bot connected to the Discord
 * gateway (reaction roles, ticket thread messages, bot status). Waits while
 * the gateway is switched off in Admin → Settings → Discord.
 */
final class DiscordGatewayCommand implements Command
{
    private bool $stop = false;

    public function __construct(private readonly GatewayRunner $runner)
    {
    }

    public static function description(): string
    {
        return 'Run the Discord gateway connection of the bot (long-running)';
    }

    public function run(Input $input, Output $output): int
    {
        ini_set('memory_limit', '256M');
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stop = true);
            pcntl_signal(SIGINT, fn () => $this->stop = true);
        }
        $output->line('Discord gateway worker started.');
        $this->runner->run(
            fn (): bool => $this->stop,
            function (float $seconds): void {
                $until = microtime(true) + $seconds;
                while (!$this->stop && microtime(true) < $until) {
                    usleep(200_000);
                }
            },
        );
        $output->line('Discord gateway worker stopped.');

        return 0;
    }
}
