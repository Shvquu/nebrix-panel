<?php

declare(strict_types=1);

namespace Nebrix\Live;

/**
 * Scheduler tasks of the live area.
 */
final class LiveTasks
{
    public function __construct(
        private readonly TrackedTasks $tasks,
        private readonly StreamSlots $slots,
    ) {
    }

    /**
     * @return array<string, array{0: int, 1: callable(): string}> task => [interval minutes, callback]
     */
    public function tasks(): array
    {
        return [
            // Backups and restores started from the panel: ask the remote system whether they are finished.
            'live.tasks' => [1, fn (): string => sprintf('%d tracked task(s) finished', $this->tasks->poll())],
            'live.cleanup' => [60, fn (): string => sprintf('%d expired stream slot(s) and %d old task(s) removed', $this->slots->prune(), $this->tasks->prune())],
        ];
    }
}
