<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Shell;

use Nebrix\Auth\Role;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\ShellTestHelpers;

/**
 * Micro-animations: the markup hooks (live status dot, counting KPI values)
 * are rendered by the server; the motion itself lives in shell.css/motion.js
 * and is switched off with prefers-reduced-motion.
 */
final class MotionTest extends FeatureTestCase
{
    use ShellTestHelpers;

    public function testRunningAndActiveStatesGetTheLiveDot(): void
    {
        $customer = $this->createUser();
        $this->makeService($customer, 'live-vps');
        $this->makeService($customer, 'paused-vps', 'vps', 'suspended');
        $this->actingAs($customer);
        $page = $this->get('/services')->body();
        self::assertStringContainsString('badge badge-success badge-live', $page);
        self::assertStringContainsString('badge badge-danger', $page, 'Other states keep their badge.');
        self::assertStringContainsString('js/shell/motion.js', $page);
    }

    public function testAdminKpisCountUpFromServerRenderedValues(): void
    {
        $this->createUser();
        $this->createUser();
        $this->actingAs($this->createUser(Role::SUPER_ADMIN));
        $page = $this->get('/admin')->body();
        self::assertMatchesRegularExpression('#<div class="p-stat-value" data-count-to="(\d+)">\1</div>#', $page, 'The final value is in the markup (no JavaScript needed).');
        self::assertMatchesRegularExpression('#data-count-to="[0-9.]+" data-count-decimals="2"#', $page);
    }

    public function testMotionIsDisabledForReducedMotion(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/css/shell.css');
        // Every keyframe animation and the view transitions are inside a no-preference block or switched off for reduce.
        self::assertStringContainsString('@media (prefers-reduced-motion: no-preference) {' . "\n" . '  @view-transition { navigation: auto; }', $css);
        self::assertMatchesRegularExpression('#@media \(prefers-reduced-motion: no-preference\) \{[^@]*\.badge-live::before \{ animation: nx-pulse#s', $css);
        self::assertStringContainsString('@media (prefers-reduced-motion: reduce)', $css);
        $js = (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/js/shell/motion.js');
        self::assertStringContainsString("matchMedia('(prefers-reduced-motion: reduce)')", $js);
    }
}
