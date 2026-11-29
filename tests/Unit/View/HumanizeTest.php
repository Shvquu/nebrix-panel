<?php

declare(strict_types=1);

namespace Nebrix\Tests\Unit\View;

use Nebrix\View\TwigExtension;
use PHPUnit\Framework\TestCase;

final class HumanizeTest extends TestCase
{
    public function testWordsAndAbbreviations(): void
    {
        self::assertSame('VPS', TwigExtension::humanize('vps'));
        self::assertSame('LXC', TwigExtension::humanize('lxc'));
        self::assertSame('Dedicated server', TwigExtension::humanize('dedicated_server'));
        self::assertSame('Domain', TwigExtension::humanize('domain'));
        self::assertSame('Service SSH key', TwigExtension::humanize('service.ssh_key'));
        self::assertSame('', TwigExtension::humanize(''));
    }
}
