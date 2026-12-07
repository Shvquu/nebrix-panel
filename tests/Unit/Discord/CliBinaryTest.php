<?php

declare(strict_types=1);

namespace Nebrix\Tests\Unit\Discord;

use Nebrix\Controller\Admin\DiscordBotController;
use PHPUnit\Framework\TestCase;

/**
 * The PHP command shown for the Plesk scheduled task is derived from the
 * path of the running PHP only – Plesk's open_basedir forbids file checks
 * outside the webspace (an is_file() there broke Admin → Discord with 500).
 */
final class CliBinaryTest extends TestCase
{
    public function testThePleskFpmBinaryIsMappedToItsCommandLinePhp(): void
    {
        self::assertSame('/opt/plesk/php/8.4/bin/php', DiscordBotController::cliBinary('/opt/plesk/php/8.4/sbin/php-fpm'));
        self::assertSame('/opt/plesk/php/8.3/bin/php', DiscordBotController::cliBinary('/opt/plesk/php/8.3/sbin/php-fpm'));
        self::assertSame('/usr/bin/php', DiscordBotController::cliBinary('/usr/sbin/php-fpm8.4'));
        self::assertSame('php', DiscordBotController::cliBinary('/usr/lib/cgi-bin/php-cgi'));
        self::assertSame('php', DiscordBotController::cliBinary(''));
        self::assertSame('/usr/bin/php8.4', DiscordBotController::cliBinary('/usr/bin/php8.4'));
    }

    public function testNoFileOutsideTheWebspaceIsTouched(): void
    {
        $base = dirname(__DIR__, 3);
        $script = 'require "' . $base . '/vendor/autoload.php";'
            . 'set_error_handler(static function (int $s, string $m): bool { throw new ErrorException($m); });'
            . 'echo Nebrix\Controller\Admin\DiscordBotController::cliBinary("/opt/plesk/php/8.4/sbin/php-fpm");';
        $command = escapeshellarg(PHP_BINARY) . ' -d open_basedir=' . escapeshellarg($base . ':' . sys_get_temp_dir()) . ' -r ' . escapeshellarg($script) . ' 2>&1';
        exec($command, $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame('/opt/plesk/php/8.4/bin/php', implode('', $output));
    }
}
