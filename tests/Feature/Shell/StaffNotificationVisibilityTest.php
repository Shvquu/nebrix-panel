<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature\Shell;

use DateTimeImmutable;
use Nebrix\Repository\UserRepository;
use Nebrix\Shell\InAppCollector;
use Nebrix\Tests\FeatureTestCase;
use Nebrix\Tests\Support\ShellTestHelpers;

/**
 * Staff entries stay visible only while the reader holds the permission the
 * entry was created for (security review follow-up).
 */
final class StaffNotificationVisibilityTest extends FeatureTestCase
{
    use ShellTestHelpers;

    public function testRemovedPermissionsHideEarlierEntries(): void
    {
        $this->clock()->freeze(new DateTimeImmutable('2026-06-25 12:00:00'));
        $collector = $this->app->container()->get(InAppCollector::class);
        $customer = $this->createUser();
        $collector->collect();
        $staff = $this->staffWith(['tickets.view']);
        $this->makeTicket($customer, 'Server down since this morning');
        $this->clock()->freeze(new DateTimeImmutable('2026-06-25 12:01:00'));
        $collector->collect();

        $this->actingAs($this->app->container()->get(UserRepository::class)->find($staff->id));
        self::assertStringContainsString('Server down since this morning', $this->get('/admin/notifications/feed')->body());

        $this->db->run("DELETE FROM nx_role_permissions WHERE role_id = ? AND permission = 'tickets.view'", [$staff->roleId]);
        $this->actingAs($this->app->container()->get(UserRepository::class)->find($staff->id));
        $feed = $this->get('/admin/notifications/feed');
        self::assertSame(200, $feed->status());
        self::assertStringNotContainsString('Server down since this morning', $feed->body());
        self::assertStringNotContainsString('Server down since this morning', $this->get('/admin/notifications')->body());
    }
}
