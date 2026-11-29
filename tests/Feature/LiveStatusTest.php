<?php

declare(strict_types=1);

namespace Nebrix\Tests\Feature;

use Closure;
use DateTimeImmutable;
use Nebrix\Auth\User;
use Nebrix\Http\Response;
use Nebrix\Live\LiveResponses;
use Nebrix\Live\LiveStatus;
use Nebrix\Live\LiveStream;
use Nebrix\Live\PowerState;
use Nebrix\Live\StreamSlots;
use Nebrix\Service\ServiceRepository;
use Nebrix\Session\SessionStore;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Tests\FeatureTestCase;
use Psr\Log\NullLogger;

/**
 * Live status: server-sent events stream and polling fallback – scoping to
 * own and shared services, stream format, change detection, the stream
 * limiter, read-only sessions and power states.
 */
final class LiveStatusTest extends FeatureTestCase
{
    private User $owner;

    private User $member;

    private User $stranger;

    private int $own;

    private int $second;

    private int $foreign;

    private float $now = 1000.0;

    /** @var list<Closure(int): void> run between ticks, by tick number */
    private array $between = [];

    private int $tick = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock()->freeze(new DateTimeImmutable('2026-11-30 12:00:00'));
        $this->owner = $this->createUser();
        $this->member = $this->createUser();
        $this->stranger = $this->createUser();
        $this->own = $this->service($this->owner, 'Owner VPS', 'active');
        $this->second = $this->service($this->owner, 'Owner game server', 'provisioning');
        $this->foreign = $this->service($this->stranger, 'Stranger VPS', 'active');

        $container = $this->app->container();
        self::assertInstanceOf(LiveStream::class, $container->get(LiveStream::class), 'The stream is autowired.');
        $container->set(LiveStream::class, fn ($c): LiveStream => (new LiveStream($c->get(LiveStatus::class), $c->get(StreamSlots::class), new NullLogger()))->withTiming(
            function (int $microseconds): void {
                $this->now += $microseconds / 1_000_000;
                $this->tick++;
                foreach ($this->between as $callback) {
                    $callback($this->tick);
                }
            },
            fn (): float => $this->now,
        ));
        $this->serverOverrides['HTTP_ACCEPT'] = 'text/event-stream';
    }

    private function service(User $owner, string $name, string $status): int
    {
        return $this->app->container()->get(ServiceRepository::class)->create([
            'user_id' => $owner->id, 'category' => 'vps', 'name' => $name, 'status' => $status,
            'billing_cycle' => 'monthly', 'recurring_amount' => 500, 'tax_rate_bp' => 1900, 'currency' => 'EUR',
            'next_due_at' => '2026-12-30 00:00:00', 'config' => [], 'provisioned_at' => $status === 'active' ? '2026-11-01 00:00:00' : null,
        ]);
    }

    /**
     * @param list<string> $permissions
     * @param list<int>|null $services null = all services
     */
    private function share(array $permissions, ?array $services): void
    {
        $this->db->insert('nx_account_members', [
            'owner_id' => $this->owner->id, 'member_id' => $this->member->id, 'email' => $this->member->email,
            'permissions' => implode(',', $permissions), 'all_services' => $services === null ? 1 : 0,
            'service_ids' => $services === null ? null : implode(',', $services), 'status' => 'active',
            'invited_by' => $this->owner->id, 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-01 00:00:00',
        ]);
    }

    /** Runs the stream body of a response and returns what was sent. */
    private function consume(Response $response): string
    {
        $producer = $response->streamProducer();
        self::assertNotNull($producer, 'A streamed response.');
        $output = '';
        $producer(static function (string $chunk) use (&$output): bool {
            $output .= $chunk;

            return true;
        });

        return $output;
    }

    /**
     * @return list<array<string, mixed>> the "services" events
     */
    private function events(string $output): array
    {
        preg_match_all('/^event: services\ndata: (.+)$/m', $output, $matches);

        return array_map(static fn (string $json): array => json_decode($json, true, 512, JSON_THROW_ON_ERROR), $matches[1]);
    }

    public function testStreamSendsOwnAndSharedServicesOnly(): void
    {
        $this->settings()->set('live.stream_seconds', 5);
        $this->share(['services.view'], [$this->own]);

        self::assertSame(302, $this->get('/live/stream?tab=abcdefgh01')->status(), 'Guests are sent to the sign-in.');

        $this->actingAs($this->owner);
        $response = $this->get('/live/stream', ['tab' => 'abcdefgh01']);
        self::assertSame(200, $response->status());
        self::assertSame('text/event-stream; charset=UTF-8', $response->header('Content-Type'));
        self::assertSame('no', $response->header('X-Accel-Buffering'));
        self::assertSame('no-store', $response->header('Cache-Control'));
        self::assertSame(1, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_live_streams WHERE user_id = ?', [$this->owner->id]), 'The slot is taken while the stream is open.');

        $output = $this->consume($response);
        self::assertStringStartsWith("retry: 3000\n\n", $output);
        $events = $this->events($output);
        self::assertCount(1, $events, 'Nothing changed after the first event.');
        $ids = array_column($events[0]['services'], 'id');
        self::assertSame([$this->own, $this->second], $ids);
        self::assertSame(0, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_live_streams WHERE user_id = ?', [$this->owner->id]), 'The slot is released at the end.');

        $provisioning = $events[0]['services'][1];
        self::assertSame('provisioning', $provisioning['status']);
        self::assertSame('badge-warning', $provisioning['status_class']);
        self::assertSame('provision', $provisioning['tasks'][0]['kind']);
        self::assertSame('running', $provisioning['tasks'][0]['state']);

        // The member sees only the shared service, never other accounts' services.
        $this->actingAs($this->member);
        $events = $this->events($this->consume($this->get('/live/stream', ['tab' => 'abcdefgh02'])));
        self::assertSame([$this->own], array_column($events[0]['services'], 'id'));
        self::assertStringNotContainsString('Stranger', json_encode($events, JSON_THROW_ON_ERROR));
    }

    public function testMembersWithoutViewPermissionSeeNothingShared(): void
    {
        $this->settings()->set('live.stream_seconds', 5);
        $this->share(['billing'], null);
        $this->actingAs($this->member);

        $events = $this->events($this->consume($this->get('/live/stream', ['tab' => 'abcdefgh03'])));
        self::assertSame([], $events[0]['services'] ?? [], 'Billing access does not include services.');
        $poll = json_decode($this->getJson('/live/status')->body(), true);
        self::assertSame([], $poll['services']);
    }

    public function testChangesAreSentAsTheyHappenWithHeartbeats(): void
    {
        $this->settings()->set('live.stream_seconds', 30);
        $this->between[] = function (int $tick): void {
            if ($tick === 2) {
                $this->db->update('nx_services', ['status' => 'active', 'provisioned_at' => '2026-11-30 12:00:00'], ['id' => $this->second]);
            }
            if ($tick === 3) {
                $this->app->container()->get(PowerState::class)->record($this->own, 'running', 'page');
            }
        };
        $this->actingAs($this->owner);
        $output = $this->consume($this->get('/live/stream', ['tab' => 'abcdefgh04']));

        $events = $this->events($output);
        self::assertCount(3, $events);
        self::assertSame([$this->second], array_column($events[1]['services'], 'id'), 'Only the changed service.');
        self::assertSame('active', $events[1]['services'][0]['status']);
        self::assertSame([], $events[1]['services'][0]['tasks']);
        self::assertSame('online', $events[2]['services'][0]['power']);
        self::assertSame('Online', $events[2]['services'][0]['power_label']);
        self::assertStringContainsString(": ping\n\n", $output, 'Heartbeat comments keep idle streams open.');
        self::assertLessThanOrEqual(30.0, $this->now - 1000.0, 'The stream ends after its lifetime.');
    }

    public function testStreamLimiterAllowsOneStreamPerTabAndCapsTabs(): void
    {
        $this->settings()->set('live.max_streams_per_user', 2);
        $this->settings()->set('live.stream_seconds', 20);
        $this->actingAs($this->owner);

        $first = $this->get('/live/stream', ['tab' => 'tab-one-0001']);
        self::assertSame(200, $first->status());
        self::assertSame(200, $this->get('/live/stream', ['tab' => 'tab-two-0001'])->status());
        self::assertSame(429, $this->get('/live/stream', ['tab' => 'tab-three-01'])->status(), 'Further tabs are refused (they poll).');

        // The same tab again (reconnect, reload): refused while the slot is brand new …
        self::assertSame(429, $this->get('/live/stream', ['tab' => 'tab-one-0001'])->status());
        // … afterwards the newer stream takes the slot, the older one ends at once.
        $this->clock()->freeze(new DateTimeImmutable('2026-11-30 12:00:05'));
        $again = $this->get('/live/stream', ['tab' => 'tab-one-0001']);
        self::assertSame(200, $again->status());
        $output = $this->consume($first);
        self::assertSame([], $this->events($output), 'The replaced stream stops without sending.');
        self::assertSame(2, (int) $this->db->fetchValue('SELECT COUNT(*) FROM nx_live_streams WHERE user_id = ?', [$this->owner->id]), 'The replaced stream does not free the new slot.');

        self::assertSame(400, $this->get('/live/stream', ['tab' => 'x'])->status());
        self::assertSame(400, $this->get('/live/stream', ['tab' => '<script>alert(1)</script>'])->status());

        // Expired slots (a worker died) are reclaimed.
        $this->db->run('UPDATE nx_live_streams SET expires_at = ? WHERE user_id = ?', ['2026-11-30 11:00:00', $this->owner->id]);
        self::assertSame(200, $this->get('/live/stream', ['tab' => 'tab-three-01'])->status());
    }

    /**
     * Regression (security review): a request for an already open tab
     * always took the slot over, without any rate limit, so a loop of
     * requests for one tab held ever more PHP workers.
     */
    public function testSameTabTakeoversAreThrottledAndStreamStartsRateLimited(): void
    {
        $this->actingAs($this->owner);
        foreach (['tab-aaaa-01', 'tab-aaaa-02', 'tab-aaaa-03', 'tab-aaaa-04'] as $tab) {
            self::assertSame(200, $this->get('/live/stream', ['tab' => $tab])->status());
        }
        self::assertSame(429, $this->get('/live/stream', ['tab' => 'tab-aaaa-05'])->status());

        $recent = $this->get('/live/stream', ['tab' => 'tab-aaaa-01']);
        self::assertSame(429, $recent->status(), 'No takeover while the slot is brand new.');
        self::assertSame('This tab has just opened a live stream.', $recent->body());
        self::assertSame('5', $recent->header('Retry-After'));
        self::assertNull($recent->streamProducer(), 'A refused stream holds no worker.');

        $accepted = 0;
        for ($i = 0; $i < 50; $i++) {
            $accepted += $this->get('/live/stream', ['tab' => 'tab-aaaa-01'])->status() === 200 ? 1 : 0;
        }
        self::assertSame(0, $accepted, 'A loop of requests for one tab gets no stream.');

        // Stream starts per user and minute: 4 tabs × (⌈60 / 25 s⌉ + 1) = 16 with the defaults.
        self::assertSame(16, LiveResponses::startsPerMinute(4, 25));
        self::assertSame(10, LiveResponses::startsPerMinute(1, 55), 'At least 10.');
        $this->clock()->freeze(new DateTimeImmutable('2026-11-30 12:00:30'));
        $limited = $this->get('/live/stream', ['tab' => 'tab-aaaa-01']);
        self::assertSame(429, $limited->status(), 'The slot is old enough, but the user is over the limit.');
        self::assertSame('Too many live stream requests.', $limited->body());

        // A new minute (the old slots have expired meanwhile): the tab gets its stream again.
        $this->clock()->freeze(new DateTimeImmutable('2026-11-30 12:01:01'));
        self::assertSame(200, $this->get('/live/stream', ['tab' => 'tab-aaaa-01'])->status());
    }

    public function testStreamStartsAreRateLimitedPerClientNetwork(): void
    {
        $this->settings()->set('live.max_streams_per_user', 1);
        $this->settings()->set('live.stream_seconds', 55);
        // 10 starts per user and minute, 50 per client network.
        $limit = LiveResponses::startsPerMinute(1, 55) * LiveResponses::NETWORK_FACTOR;
        self::assertSame(50, $limit);
        $this->clientIp = '2001:db8:5:7::10';
        $requests = 0;
        while ($requests < $limit) {
            $this->actingAs($this->createUser());
            for ($i = 0; $i < 10 && $requests < $limit; $i++, $requests++) {
                self::assertNotSame('Too many live stream requests.', $this->get('/live/stream', ['tab' => 'tab-net-' . $i . '-01'])->body());
            }
        }
        $this->actingAs($this->createUser());
        $this->clientIp = '2001:db8:5:7::99';
        self::assertSame('Too many live stream requests.', $this->get('/live/stream', ['tab' => 'tab-net-x-01'])->body(), 'Another address of the same /64.');
        $this->clientIp = '2001:db8:5:8::1';
        self::assertSame(200, $this->get('/live/stream', ['tab' => 'tab-net-x-01'])->status(), 'Another network has its own allowance.');
    }

    public function testOpenStreamsAreCappedInTotal(): void
    {
        $this->settings()->set('live.max_streams_total', 3);
        $this->share(['services.view'], null);
        $this->actingAs($this->owner);
        self::assertSame(200, $this->get('/live/stream', ['tab' => 'tab-total-01'])->status());
        self::assertSame(200, $this->get('/live/stream', ['tab' => 'tab-total-02'])->status());
        $this->actingAs($this->member);
        self::assertSame(200, $this->get('/live/stream', ['tab' => 'tab-total-03'])->status());

        $this->actingAs($this->stranger);
        $busy = $this->get('/live/stream', ['tab' => 'tab-total-04']);
        self::assertSame(429, $busy->status(), 'The page polls instead.');
        self::assertSame('The live status is busy.', $busy->body());
        self::assertSame('30', $busy->header('Retry-After'));
        self::assertSame(3, $this->app->container()->get(StreamSlots::class)->openStreams());

        // Taking over an own slot adds no stream.
        $this->actingAs($this->member);
        $this->clock()->freeze(new DateTimeImmutable('2026-11-30 12:00:10'));
        self::assertSame(200, $this->get('/live/stream', ['tab' => 'tab-total-03'])->status());

        // Expired slots (a worker died) do not count.
        $this->db->run('UPDATE nx_live_streams SET expires_at = ? WHERE user_id = ?', ['2026-11-30 12:00:05', $this->owner->id]);
        $this->actingAs($this->stranger);
        self::assertSame(200, $this->get('/live/stream', ['tab' => 'tab-total-04'])->status());
    }

    /**
     * The slot bookkeeping is serialized with its own named lock per user,
     * not with a row lock on the user in nx_users.
     */
    public function testSlotBookkeepingUsesItsOwnLock(): void
    {
        $other = new \PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s', (string) getenv('TEST_DB_HOST'), (int) (getenv('TEST_DB_PORT') ?: 3306), (string) getenv('TEST_DB_DATABASE')),
            getenv('TEST_DB_USERNAME') ?: 'nebrix',
            getenv('TEST_DB_PASSWORD') ?: 'nebrix',
        );
        $lock = $other->prepare('SELECT GET_LOCK(' . StreamSlots::LOCK_NAME_SQL . ', 0)');
        $lock->execute([$this->owner->id]);
        self::assertSame(1, (int) $lock->fetchColumn());

        $slots = $this->app->container()->get(StreamSlots::class);
        self::assertSame(['token' => null, 'refused' => StreamSlots::REFUSED_BUSY], $slots->acquire($this->owner->id, 'tab-lock-01', 4, 40));
        self::assertNotNull($slots->acquire($this->member->id, 'tab-lock-01', 4, 40)['token'], 'Other users are not blocked.');
        $this->actingAs($this->owner);
        self::assertSame('The live status is busy.', $this->get('/live/stream', ['tab' => 'tab-lock-02'])->body());

        $other->prepare('SELECT RELEASE_LOCK(' . StreamSlots::LOCK_NAME_SQL . ')')->execute([$this->owner->id]);
        self::assertNotNull($slots->acquire($this->owner->id, 'tab-lock-01', 4, 40)['token']);
        self::assertStringNotContainsString('FOR UPDATE', (string) file_get_contents(dirname(__DIR__, 2) . '/src/Live/StreamSlots.php'));
    }

    public function testStreamsDoNotWriteOrConsumeTheSession(): void
    {
        $this->actingAs($this->owner);
        $store = $this->app->container()->get(SessionStore::class);
        $session = $store->load($this->cookies[self::SESSION_COOKIE]);
        self::assertNotNull($session);
        $session->flash('success', 'Saved in another tab.');
        $store->save($session, $this->clientIp, 'NebrixTest/1.0');
        $before = $this->db->fetchOne('SELECT payload, last_activity FROM nx_sessions');

        $this->clock()->freeze(new DateTimeImmutable('2026-11-30 12:05:00'));
        $this->consume($this->get('/live/stream', ['tab' => 'abcdefgh05']));
        self::assertSame($before, $this->db->fetchOne('SELECT payload, last_activity FROM nx_sessions'), 'Neither aged flash data nor a touched session.');

        unset($this->serverOverrides['HTTP_ACCEPT']);
        self::assertStringContainsString('Saved in another tab.', $this->get('/services/' . $this->own)->body(), 'The flash message is still shown by the next page.');
    }

    public function testPollingFallbackAndDisabledStreams(): void
    {
        $this->share(['services.view', 'services.manage'], null);
        $this->actingAs($this->member);
        $response = $this->getJson('/live/status');
        self::assertSame(200, $response->status());
        $data = json_decode($response->body(), true);
        self::assertSame([$this->own, $this->second], array_column($data['services'], 'id'));
        self::assertSame(30, $data['poll_seconds']);

        $this->settings()->set('live.sse_enabled', false);
        $this->serverOverrides['HTTP_ACCEPT'] = 'text/event-stream';
        $disabled = $this->get('/live/stream', ['tab' => 'abcdefgh06']);
        self::assertSame(204, $disabled->status(), 'EventSource stops reconnecting; the page polls.');
        self::assertNull($disabled->streamProducer());

        for ($i = 0; $i < 29; $i++) {
            $this->getJson('/live/status');
        }
        self::assertSame(429, $this->getJson('/live/status')->status(), 'Polling is rate-limited.');
    }

    public function testServicePageRendersLiveElementsAndRecordsThePowerState(): void
    {
        $this->app->container()->get(PowerState::class)->record($this->own, 'running', 'page');
        $this->actingAs($this->owner);
        unset($this->serverOverrides['HTTP_ACCEPT']);

        $page = $this->get('/services/' . $this->own)->body();
        self::assertStringContainsString('data-live-service="' . $this->own . '" data-live-field="status"', $page);
        self::assertMatchesRegularExpression('/class="live-dot" data-live-service="' . $this->own . '" data-live-field="power" data-power="online"/', $page);
        self::assertStringContainsString('js/live.js', $page);

        $setup = $this->get('/services/' . $this->second)->body();
        self::assertMatchesRegularExpression('/class="live-tasks" data-live-service="' . $this->second . '" data-live-field="tasks" data-live-reload="provisioning"/', $setup);

        // Observed states expire; transitional ones sooner.
        $now = new DateTimeImmutable('2026-11-30 12:00:00');
        self::assertSame('online', PowerState::effective('online', '2026-11-30 11:50:00', $now));
        self::assertNull(PowerState::effective('online', '2026-11-30 11:40:00', $now));
        self::assertSame('starting', PowerState::effective('starting', '2026-11-30 11:59:00', $now));
        self::assertNull(PowerState::effective('starting', '2026-11-30 11:57:00', $now));
        self::assertNull(PowerState::normalize('installing'));
        self::assertSame('offline', PowerState::normalize('stopped'));
    }

    public function testAdminServicePageFollowsOneServiceWithProgress(): void
    {
        $this->settings()->set('live.stream_seconds', 5);
        $this->db->run('UPDATE nx_services SET remote = ? WHERE id = ?', ['{"step":"configure","node":"pve1"}', $this->second]);

        // Customers cannot use the staff endpoints (also not for their own service).
        $this->actingAs($this->owner);
        self::assertSame(403, $this->getJson('/admin/services/' . $this->second . '/live/status')->status());
        self::assertSame(403, $this->get('/admin/services/' . $this->second . '/live/stream', ['tab' => 'abcdefgh07'])->status());

        $staff = $this->createUser(\Nebrix\Auth\Role::SUPPORT);
        $this->actingAs($staff);
        $data = json_decode($this->getJson('/admin/services/' . $this->second . '/live/status')->body(), true);
        self::assertSame([$this->second], array_column($data['services'], 'id'), 'Only the service of the page.');
        self::assertSame(['provision', 'running', 'Configuring the server', 60], [
            $data['services'][0]['tasks'][0]['kind'], $data['services'][0]['tasks'][0]['state'], $data['services'][0]['tasks'][0]['phase'], $data['services'][0]['tasks'][0]['percent'],
        ]);
        self::assertSame(404, $this->getJson('/admin/services/999999/live/status')->status());

        $events = $this->events($this->consume($this->get('/admin/services/' . $this->own . '/live/stream', ['tab' => 'abcdefgh08'])));
        self::assertSame([$this->own], array_column($events[0]['services'], 'id'));

        unset($this->serverOverrides['HTTP_ACCEPT']);
        $page = $this->get('/admin/services/' . $this->second)->body();
        self::assertStringContainsString('data-live-stream="/admin/services/' . $this->second . '/live/stream"', $page);
        self::assertMatchesRegularExpression('#<progress class="live-progress" max="100" value="60" aria-label="Your server is being set up">60 %</progress>#', $page);
        self::assertStringContainsString('Configuring the server · 60 %', $page);
    }

    private function getJson(string $uri): Response
    {
        $accept = $this->serverOverrides['HTTP_ACCEPT'] ?? null;
        $this->serverOverrides['HTTP_ACCEPT'] = 'application/json';
        $response = $this->get($uri);
        if ($accept !== null) {
            $this->serverOverrides['HTTP_ACCEPT'] = $accept;
        } else {
            unset($this->serverOverrides['HTTP_ACCEPT']);
        }

        return $response;
    }

    private function settings(): SettingsRepository
    {
        return $this->app->container()->get(SettingsRepository::class);
    }
}
