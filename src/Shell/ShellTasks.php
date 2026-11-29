<?php

declare(strict_types=1);

namespace Nebrix\Shell;

/**
 * Scheduler tasks of the interface frame (registered in Scheduler::tasks()).
 */
final class ShellTasks
{
    public function __construct(
        private readonly InAppCollector $collector,
        private readonly InAppNotifications $notifications,
    ) {
    }

    /**
     * @return array<string, array{0: int, 1: callable(): string}> task => [interval minutes, callback]
     */
    public function tasks(): array
    {
        return [
            'notifications.in_app' => [1, fn (): string => sprintf('%d in-app notification(s) created', $this->collector->collect())],
            'notifications.in_app_prune' => [1440, fn (): string => sprintf('%d old in-app notification(s) removed', $this->notifications->prune())],
        ];
    }
}
