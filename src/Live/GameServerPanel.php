<?php

declare(strict_types=1);

namespace Nebrix\Live;

use Nebrix\Auth\User;
use Nebrix\Service\Service;

/**
 * Data of the game server section on the customer service page
 * (customer/services/_game_server.twig): console link.
 */
class GameServerPanel
{
    public function __construct(
        private readonly GameConsole $console,
        private readonly ServiceAccess $access,
    ) {
    }

    /**
     * @return array<string, mixed>|null null for other services
     */
    public function forPage(Service $service, User $user): ?array
    {
        if ($service->category !== 'minecraft') {
            return null;
        }

        return [
            'console' => $this->console->supports($service),
            'can_command' => $this->access->mayManage($user, $service),
        ];
    }
}
