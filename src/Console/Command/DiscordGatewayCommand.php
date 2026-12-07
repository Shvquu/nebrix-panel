<?php

declare(strict_types=1);

namespace Nebrix\Console\Command;

use Nebrix\Console\Command;
use Nebrix\Console\Input;
use Nebrix\Console\Output;
use Nebrix\Core\Config;
use Nebrix\Discord\Gateway\GatewayRunner;

/**
 * bin/nebrix discord:gateway – keeps the bot connected to the Discord
 * gateway (reaction roles, ticket thread messages, bot status). Waits while
 * the gateway is switched off in Admin → Settings → Discord.
 *
 * Only one worker runs at a time (lock file in storage/cache). With
 * --max-time=<seconds> it is suitable for a scheduled task that starts it
 * every minute (Plesk, shared hosting): a run that finds another one
 * running ends at once, and at the end of its time a worker hands the
 * Discord session over to the next run instead of closing it.
 */
final class DiscordGatewayCommand implements Command
{
    private bool $stop = false;

    public function __construct(private readonly GatewayRunner $runner, private readonly Config $config)
    {
    }

    public static function description(): string
    {
        return 'Run the Discord gateway connection of the bot (long-running; --max-time=<s> for scheduled tasks)';
    }

    public function run(Input $input, Output $output): int
    {
        ini_set('memory_limit', '256M');
        set_time_limit(0);
        if (!function_exists('stream_socket_client')) {
            $output->error('stream_socket_client() is disabled in this PHP (disable_functions) – the gateway needs it to connect to Discord.');

            return 1;
        }
        $maxTime = max(0, (int) ($input->option('max-time') ?? 0));

        $directory = rtrim($this->config->string('paths.cache'), '/');
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        $lockFile = $directory . '/discord-gateway.lock';
        $lock = @fopen($lockFile, 'c');
        if ($lock === false) {
            $output->error('Cannot open the lock file ' . $lockFile . ' – is storage/cache writable?');

            return 1;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            // Another worker holds the connection (normal for the scheduled task every minute).
            fclose($lock);
            if ($maxTime === 0) {
                $output->line('Another Discord gateway worker is already running.');
            }

            return 0;
        }

        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stop = true);
            pcntl_signal(SIGINT, fn () => $this->stop = true);
        }
        if ($maxTime === 0) {
            $output->line('Discord gateway worker started.');
        }
        try {
            $this->runner->run(
                fn (): bool => $this->stop,
                function (float $seconds): void {
                    $until = microtime(true) + $seconds;
                    while (!$this->stop && microtime(true) < $until) {
                        usleep(200_000);
                    }
                },
                $maxTime > 0 ? microtime(true) + $maxTime : null,
            );
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        if ($maxTime === 0) {
            $output->line('Discord gateway worker stopped.');
        }

        return 0;
    }
}
