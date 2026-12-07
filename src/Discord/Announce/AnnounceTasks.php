<?php

declare(strict_types=1);

namespace Nebrix\Discord\Announce;

/**
 * Scheduler tasks of the Discord announcements.
 */
final class AnnounceTasks
{
    public function __construct(
        private readonly NewsAnnouncer $news,
        private readonly StatusAnnouncer $status,
    ) {
    }

    /**
     * @return array<string, array{0: int, 1: callable(): string}> task => [interval minutes, callback]
     */
    public function tasks(): array
    {
        return [
            // Scheduled blog posts and changelog entries once they are due; edits and removals the admin hook missed.
            'discord.news' => [5, function (): string {
                $result = $this->news->syncAll();

                return sprintf('%d blog post(s) and %d changelog entr(ies) checked for Discord', $result['blog'], $result['changelog']);
            }],
            // Status board and incident messages (unchanged messages are not sent again).
            'discord.status' => [1, function (): string {
                $result = $this->status->sync();

                return $result['board']
                    ? sprintf('Status board checked, %d incident message(s) checked, %d removed', $result['incidents'], $result['removed'])
                    : sprintf('Status in Discord switched off, %d incident message(s) removed', $result['removed']);
            }],
        ];
    }
}
