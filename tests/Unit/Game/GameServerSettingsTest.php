<?php

declare(strict_types=1);

namespace Nebrix\Tests\Unit\Game;

use Nebrix\Game\GameServerSettings;
use Nebrix\Integration\IntegrationException;
use PHPUnit\Framework\TestCase;

/**
 * Which Pterodactyl settings a game server gets: the product's own values
 * win, missing ones come from the game (its image and variables only with
 * its egg); products without a game unchanged.
 */
final class GameServerSettingsTest extends TestCase
{
    private const GAME = ['nest_id' => 3, 'egg_id' => 12, 'docker_image' => 'img:game', 'environment' => '{"A": "game", "B": "game"}',
        'min_memory_mb' => 4096, 'min_disk_mb' => 10240, 'min_cpu_percent' => 200];

    public function testTheGameFillsWhatTheProductLeavesOpen(): void
    {
        self::assertSame(
            ['nest_id' => 3, 'egg_id' => 12, 'docker_image' => 'img:game', 'environment' => ['A' => 'game', 'B' => 'product']],
            GameServerSettings::resolve(['egg_id' => null, 'docker_image' => '', 'environment' => '{"B": "product"}'], self::GAME),
        );
        // The product's egg comes with its own nest (never the game's nest with another egg).
        self::assertSame(
            ['nest_id' => null, 'egg_id' => 5, 'docker_image' => 'img:product', 'environment' => ['C' => '1']],
            GameServerSettings::resolve(['egg_id' => 5, 'docker_image' => 'img:product', 'environment' => ['C' => true]], self::GAME),
        );
        // Another egg never gets the game's image or variables (they belong to the game's egg): only the
        // product's values, the rest are the defaults of the product's egg.
        self::assertSame(
            ['nest_id' => 2, 'egg_id' => 7, 'docker_image' => '', 'environment' => []],
            GameServerSettings::resolve(['nest_id' => 2, 'egg_id' => 7, 'docker_image' => '', 'environment' => ''], self::GAME),
        );
        // The product names the game's egg: the game's nest, image and variables apply as without an egg.
        self::assertSame(
            ['nest_id' => 3, 'egg_id' => 12, 'docker_image' => 'img:game', 'environment' => ['A' => 'game', 'B' => 'product']],
            GameServerSettings::resolve(['egg_id' => 12, 'environment' => '{"B": "product"}'], self::GAME),
        );
        // Without a game: exactly the product's values (as before the game catalog).
        self::assertSame(
            ['nest_id' => 1, 'egg_id' => 5, 'docker_image' => '', 'environment' => ['VERSION' => '1.21']],
            GameServerSettings::resolve(['nest_id' => 1, 'egg_id' => 5, 'environment' => '{"VERSION": "1.21", "BAD": {"x": 1}}'], null),
        );
    }

    public function testAnEggIsRequired(): void
    {
        $this->expectException(IntegrationException::class);
        GameServerSettings::resolve(['egg_id' => 0], ['egg_id' => null]);
    }

    public function testTheMinimumOfTheGame(): void
    {
        self::assertSame([], GameServerSettings::minimumErrors(self::GAME, ['memory_mb' => 4096, 'disk_mb' => 10240, 'cpu_percent' => 200]));
        self::assertSame([], GameServerSettings::minimumErrors(self::GAME, ['memory_mb' => 8192, 'disk_mb' => 20480, 'cpu_percent' => 0]), '0 % = no CPU limit.');
        self::assertSame(['memory_mb', 'disk_mb', 'cpu_percent'], array_keys(GameServerSettings::minimumErrors(self::GAME, ['memory_mb' => 2048, 'disk_mb' => 5120, 'cpu_percent' => 100])));
        self::assertSame([], GameServerSettings::minimumErrors(['min_memory_mb' => null], ['memory_mb' => 128]));
        self::assertSame([], GameServerSettings::environment('[1, 2]'), 'A list is no environment.');
    }
}
