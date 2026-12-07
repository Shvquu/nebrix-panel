<?php

declare(strict_types=1);

namespace Nebrix\Tests\Unit\Shell;

use Nebrix\Shell\AdminNavigation;
use Nebrix\Shell\CustomerNavigation;
use Nebrix\Shell\Navigation;
use Nebrix\View\Translator;
use PHPUnit\Framework\TestCase;

/**
 * The navigation definition of the customer area keeps every link of the
 * former hand-written sidebar (no removed features), groups them as the
 * redesign brief orders, applies the same conditions and has a German label
 * for every entry.
 */
final class CustomerNavigationTest extends TestCase
{
    /**
     * Every href of layouts/customer.twig before the redesign (commit d84846d);
     * the credit top-up "/invoices#top-up" became the wallet page in phase 5.4.
     */
    private const LEGACY_HREFS = [
        '/dashboard', '/services', '/tickets', '/help', '/status',
        '/account/profile', '/account/security', '/account/team', '/notifications', '/account/ssh-keys', '/account/communication',
        '/wallet', '/invoices', '/account/payment-methods', '/orders', '/transactions', '/account/referrals', '/account/gift-cards',
        '/account/partner', '/account/api-tokens',
        '/store?group=server', '/store?group=gameserver', '/store?group=teamspeak', '/store?group=web', '/store?group=more',
        '/admin',
    ];

    public function testEveryLegacyLinkIsStillPresent(): void
    {
        $hrefs = $this->navigation()->allHrefs();
        foreach (self::LEGACY_HREFS as $href) {
            self::assertContains($href, $hrefs, $href . ' is missing from the navigation');
        }
        self::assertContains('/account/settings', $hrefs, 'ACCOUNT › Settings is the settings page of phase 5.8');
        self::assertNotContains('/account/profile#settings', $hrefs);
    }

    public function testGroupsFollowTheBriefWithEverythingEnabled(): void
    {
        $groups = $this->navigation()->groups('/dashboard');
        $labels = array_map(static fn (array $g): string => $g['label'], $groups);
        self::assertSame(['Overview', 'Products', 'Finances', 'Support', 'Account', 'Order now', 'Staff'], $labels);
        self::assertSame(['sidebar', 'sidebar', 'sidebar', 'sidebar', 'sidebar', 'topbar', 'menu'], array_column($groups, 'placement'));

        $items = static fn (array $group): array => array_column($group['items'], 'label');
        self::assertSame(['Dashboard'], $items($groups[0]));
        self::assertSame(['My services', 'Orders'], $items($groups[1]));
        self::assertSame(['Wallet', 'Invoices', 'Transactions', 'Payment methods', 'Gift cards'], $items($groups[2]));
        self::assertSame(['Support tickets', 'Help center', 'System status'], $items($groups[3]));
        self::assertSame(['Profile', 'Settings', 'Security', 'Team', 'Notifications', 'SSH keys', 'E-mail settings', 'Newsletter & reviews', 'API access', 'Referral program', 'Partner program'], $items($groups[4]));
        self::assertSame(['Server', 'Game servers', 'TeamSpeak', 'Web & domains', 'More services'], $items($groups[5]));
        self::assertSame([['label' => 'Administration', 'href' => '/admin', 'icon' => 'shield-check', 'active' => false]], $groups[6]['items']);
        self::assertSame('/wallet', $groups[2]['items'][0]['href'], 'Wallet leads to the wallet page (phase 5.4)');
    }

    public function testConditionsMatchTheFormerSidebar(): void
    {
        $off = ['system.tickets_enabled', 'support.help_center_enabled', 'referral.enabled', 'partner.enabled', 'giftcard.enabled', 'newsletter.enabled', 'reviews.enabled', 'payments.stripe.saved_methods', 'api.customer_tokens'];
        $hrefs = $this->hrefs($this->navigation($off, false)->groups('/dashboard'));
        foreach (['/tickets', '/help', '/account/referrals', '/account/partner', '/account/gift-cards', '/account/communication', '/account/payment-methods', '/account/api-tokens', '/admin'] as $href) {
            self::assertNotContains($href, $hrefs, $href . ' must follow its switch');
        }
        foreach (['/dashboard', '/services', '/orders', '/wallet', '/invoices', '/transactions', '/status', '/account/profile', '/account/security', '/account/team', '/notifications', '/account/ssh-keys', '/account/notifications', '/store?group=server'] as $href) {
            self::assertContains($href, $hrefs);
        }

        // Staff see the API tokens even without customer tokens, and the administration entry.
        $hrefs = $this->hrefs($this->navigation(['api.customer_tokens'], true)->groups('/dashboard'));
        self::assertContains('/account/api-tokens', $hrefs);
        self::assertContains('/admin', $hrefs);
        // The partner program needs the referral program; stripe saved methods need stripe.
        $hrefs = $this->hrefs($this->navigation(['referral.enabled', 'payments.stripe.enabled'])->groups('/dashboard'));
        self::assertNotContains('/account/partner', $hrefs);
        self::assertNotContains('/account/payment-methods', $hrefs);
        // Reviews alone keep the communication page.
        self::assertContains('/account/communication', $this->hrefs($this->navigation(['newsletter.enabled'])->groups('/dashboard')));
    }

    public function testActiveEntryFollowsThePath(): void
    {
        $active = fn (string $path, array $query = []): array => array_values(array_filter($this->flatten($this->navigation()->groups($path, $query)), static fn (array $i): bool => $i['active']));
        self::assertSame(['/services'], array_column($active('/services/12/console'), 'href'));
        self::assertSame(['/invoices'], array_column($active('/invoices'), 'href'));
        self::assertSame(['/wallet'], array_column($active('/wallet'), 'href'));
        self::assertSame(['/account/profile'], array_column($active('/account/profile'), 'href'), 'Settings (anchor) is never highlighted');
        self::assertSame(['/notifications'], array_column($active('/notifications'), 'href'));
        self::assertSame(['/account/notifications'], array_column($active('/account/notifications'), 'href'));
        self::assertSame(['/store?group=web'], array_column($active('/store', ['group' => 'web']), 'href'));
        self::assertSame([], $active('/store', ['group' => 'nope']));
        self::assertSame([], $active('/admin'));
    }

    public function testEveryLabelHasAGermanTranslation(): void
    {
        $german = Translator::load(dirname(__DIR__, 3) . '/resources/lang', 'de');
        foreach ([$this->navigation(), $this->admin()] as $navigation) {
            foreach ($navigation->groups('/') as $group) {
                self::assertArrayHasKey($group['label'], $german, 'group ' . $group['label']);
                foreach ($group['items'] as $item) {
                    self::assertArrayHasKey($item['label'], $german, 'item ' . $item['label']);
                }
            }
        }
    }

    public function testAdminNavigationKeepsThePermissionConditions(): void
    {
        $all = $this->admin();
        self::assertContains('/admin/settings/payments', $all->allHrefs());
        $groups = $all->groups('/admin/customers/5');
        self::assertSame(['Overview', 'Support', 'Sales', 'Marketing', 'Discord', 'Finance', 'Infrastructure', 'Configuration', 'Staff & security'], array_column($groups, 'label'));
        self::assertSame(['/admin/customers'], array_column(array_filter($this->flatten($groups), static fn (array $i): bool => $i['active']), 'href'));
        self::assertSame(['/admin'], array_column(array_filter($this->flatten($all->groups('/admin')), static fn (array $i): bool => $i['active']), 'href'), 'The dashboard entry matches exactly');

        $support = new AdminNavigation(static fn (string $key): bool => true, static fn (string $permission): bool => in_array($permission, ['admin.access', 'tickets.view'], true));
        $groups = $support->groups('/admin/tickets');
        self::assertSame(['Overview', 'Support'], array_column($groups, 'label'), 'Groups without a permitted entry are dropped; the dashboard needs no permission');
        self::assertSame(['/admin/tickets'], array_column($groups[1]['items'], 'href'));
    }

    /**
     * @param list<string> $off settings that are switched off
     */
    private function navigation(array $off = [], bool $staff = true): CustomerNavigation
    {
        return new CustomerNavigation(
            static fn (string $key): bool => !in_array($key, $off, true),
            static fn (string $permission): bool => $staff,
        );
    }

    private function admin(): AdminNavigation
    {
        return new AdminNavigation(static fn (string $key): bool => true, static fn (string $permission): bool => true);
    }

    /**
     * @param list<array{items: list<array{label: string, href: string, icon: string, active: bool}>}> $groups
     * @return list<array{label: string, href: string, icon: string, active: bool}>
     */
    private function flatten(array $groups): array
    {
        return array_merge(...array_map(static fn (array $g): array => $g['items'], $groups));
    }

    /**
     * @param list<array{items: list<array{label: string, href: string, icon: string, active: bool}>}> $groups
     * @return list<string>
     */
    private function hrefs(array $groups): array
    {
        return array_column($this->flatten($groups), 'href');
    }
}
