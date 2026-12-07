<?php

declare(strict_types=1);

namespace Nebrix\Discord\Giveaways;

/**
 * Scheduler tasks of the giveaways (registered in Scheduler::tasks()).
 */
final class GiveawayTasks
{
    public function __construct(private readonly GiveawayService $giveaways)
    {
    }

    /**
     * @return array<string, array{0: int, 1: callable(): string}> task => [interval minutes, callback]
     */
    public function tasks(): array
    {
        return [
            'discord.giveaways' => [1, function (): string {
                $result = $this->giveaways->tick();

                return sprintf('%d giveaway(s) started, %d drawn, %d message(s) refreshed', $result['started'], $result['drawn'], $result['refreshed']);
            }],
        ];
    }
}
