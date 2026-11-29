<?php

declare(strict_types=1);

namespace Nebrix\Live;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;

/**
 * Limits open live streams: one per user and browser tab (a newer stream
 * of the same tab takes the slot over and the older one ends at its next
 * tick) and at most N tabs per user. Each open stream holds a PHP worker,
 * so the limit protects the web server. Slots expire on their own when a
 * worker dies without releasing them.
 */
class StreamSlots
{
    public const TAB_PATTERN = '/^[A-Za-z0-9_-]{8,32}$/';

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return string|null the slot token, or null when the user has too many open streams
     */
    public function acquire(int $userId, string $tab, int $maxPerUser, int $ttlSeconds): ?string
    {
        if (preg_match(self::TAB_PATTERN, $tab) !== 1) {
            return null;
        }

        return $this->db->transaction(function () use ($userId, $tab, $maxPerUser, $ttlSeconds): ?string {
            // Serializes the slot bookkeeping per user.
            $this->db->fetchValue('SELECT `id` FROM `nx_users` WHERE `id` = ? FOR UPDATE', [$userId]);
            $now = $this->clock->now();
            $this->db->run('DELETE FROM `nx_live_streams` WHERE `user_id` = ? AND `expires_at` <= ?', [$userId, $now->format('Y-m-d H:i:s')]);
            $tabs = array_map('strval', array_column($this->db->fetchAll('SELECT `tab` FROM `nx_live_streams` WHERE `user_id` = ?', [$userId]), 'tab'));
            if (!in_array($tab, $tabs, true) && count($tabs) >= max(1, $maxPerUser)) {
                return null;
            }
            $token = bin2hex(random_bytes(16));
            $this->db->run(
                'INSERT INTO `nx_live_streams` (`user_id`, `tab`, `token`, `expires_at`) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE `token` = VALUES(`token`), `expires_at` = VALUES(`expires_at`)',
                [$userId, $tab, $token, $now->modify('+' . max(1, $ttlSeconds) . ' seconds')->format('Y-m-d H:i:s')],
            );

            return $token;
        });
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
