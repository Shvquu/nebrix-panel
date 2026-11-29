<?php

declare(strict_types=1);

namespace Nebrix\Live;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;

/**
 * Limits open live streams: one per user and browser tab, at most N tabs
 * per user and at most M streams in total. Each open stream holds a PHP
 * worker, so the limits protect the web server.
 *
 * A newer stream of the same tab takes the slot over (the older one ends at
 * its next tick), but only once the slot is TAKEOVER_AFTER_SECONDS old:
 * repeated requests for one tab cannot pile up workers. Slots expire on
 * their own when a worker dies without releasing them.
 *
 * The bookkeeping of a user is serialized with a named database lock (not a
 * row lock on nx_users, which other requests of the user need).
 */
class StreamSlots
{
    public const TAB_PATTERN = '/^[A-Za-z0-9_-]{8,32}$/';

    /** A newer stream of a tab may take the slot over after this many seconds. */
    public const TAKEOVER_AFTER_SECONDS = 5;

    /** Refusal reasons. */
    public const REFUSED_TAB = 'tab';
    public const REFUSED_TABS = 'tabs';
    public const REFUSED_RECENT = 'recent';
    public const REFUSED_TOTAL = 'total';
    public const REFUSED_BUSY = 'busy';

    /** Seconds to wait for the user's lock. */
    private const LOCK_SECONDS = 1;

    /**
     * Name of the user's lock (named locks are server-wide: the database
     * name keeps installations on one server apart; hashed to stay short).
     */
    public const LOCK_NAME_SQL = "CONCAT('nxls:', LEFT(SHA1(CONCAT(DATABASE(), ':', ?)), 40))";

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Takes the slot of a tab.
     *
     * @param int $maxTotal open streams of all users (0 = unlimited)
     * @return array{token: string|null, refused: string|null} the slot token, or the reason (REFUSED_*)
     */
    public function acquire(int $userId, string $tab, int $maxPerUser, int $ttlSeconds, int $maxTotal = 0): array
    {
        if (preg_match(self::TAB_PATTERN, $tab) !== 1) {
            return ['token' => null, 'refused' => self::REFUSED_TAB];
        }

        if ((int) $this->db->fetchValue('SELECT GET_LOCK(' . self::LOCK_NAME_SQL . ', ?)', [$userId, self::LOCK_SECONDS]) !== 1) {
            return ['token' => null, 'refused' => self::REFUSED_BUSY];
        }
        try {
            $now = $this->clock->now();
            $nowString = $now->format('Y-m-d H:i:s');
            $this->db->run('DELETE FROM `nx_live_streams` WHERE `user_id` = ? AND `expires_at` <= ?', [$userId, $nowString]);
            $slots = $this->db->fetchAll('SELECT `tab`, `acquired_at` FROM `nx_live_streams` WHERE `user_id` = ?', [$userId]);
            $current = null;
            foreach ($slots as $slot) {
                if ((string) $slot['tab'] === $tab) {
                    $current = $slot;
                }
            }

            if ($current !== null) {
                // Takeover (reconnect, reload): not while the slot is brand new.
                $acquired = $current['acquired_at'] ?? null;
                if (is_string($acquired) && $acquired > $now->modify('-' . self::TAKEOVER_AFTER_SECONDS . ' seconds')->format('Y-m-d H:i:s')) {
                    return ['token' => null, 'refused' => self::REFUSED_RECENT];
                }
            } elseif (count($slots) >= max(1, $maxPerUser)) {
                return ['token' => null, 'refused' => self::REFUSED_TABS];
            } elseif ($maxTotal > 0 && $this->openStreams() >= $maxTotal) {
                return ['token' => null, 'refused' => self::REFUSED_TOTAL];
            }

            $token = bin2hex(random_bytes(16));
            $this->db->run(
                'INSERT INTO `nx_live_streams` (`user_id`, `tab`, `token`, `acquired_at`, `expires_at`) VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE `token` = VALUES(`token`), `acquired_at` = VALUES(`acquired_at`), `expires_at` = VALUES(`expires_at`)',
                [$userId, $tab, $token, $nowString, $now->modify('+' . max(1, $ttlSeconds) . ' seconds')->format('Y-m-d H:i:s')],
            );

            return ['token' => $token, 'refused' => null];
        } finally {
            $this->db->fetchValue('SELECT RELEASE_LOCK(' . self::LOCK_NAME_SQL . ')', [$userId]);
        }
    }

    /** Streams of all users that have not expired. */
    public function openStreams(): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_live_streams` WHERE `expires_at` > ?', [$this->clock->nowString()]);
    }

    /** Frees the slot unless a newer stream of the tab took it over. */
    public function release(int $userId, string $tab, string $token): void
    {
        $this->db->run('DELETE FROM `nx_live_streams` WHERE `user_id` = ? AND `tab` = ? AND `token` = ?', [$userId, $tab, $token]);
    }

    /** Removes expired slots (scheduler). */
    public function prune(): int
    {
        return $this->db->run('DELETE FROM `nx_live_streams` WHERE `expires_at` <= ?', [$this->clock->nowString()])->rowCount();
    }
}
