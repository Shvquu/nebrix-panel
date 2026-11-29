<?php

declare(strict_types=1);

namespace Nebrix\Live;

use Nebrix\Account\TeamService;
use Nebrix\Auth\User;
use Nebrix\Repository\CustomerGroupRepository;
use Nebrix\Repository\UserRepository;
use Nebrix\Service\Service;

/**
 * Access checks for the customer pages of the live area, the same rules as
 * the customer service page: own services allow everything, shared ones
 * what the owner granted (team access); managing additionally needs a
 * customer group (of the owner) that may manage services.
 */
class ServiceAccess
{
    public function __construct(
        private readonly TeamService $team,
        private readonly UserRepository $users,
        private readonly CustomerGroupRepository $groups,
    ) {
    }

    /** An own service or one shared with the user with the permission (IDOR protection). */
    public function find(User $user, int $id, string $permission = 'services.view'): ?Service
    {
        return $this->team->service($id, $user, $permission);
    }

    public function allows(User $user, Service $service, string $permission): bool
    {
        return $service->userId === $user->id || in_array($permission, $this->team->sharedPermissions($service, $user), true);
    }

    public function mayManage(User $user, Service $service): bool
    {
        if (!$this->allows($user, $service, 'services.manage')) {
            return false;
        }
        $groupId = $service->userId === $user->id ? $user->customerGroupId : $this->users->find($service->userId)?->customerGroupId;
        if ($groupId === null) {
            return true;
        }
        $group = $this->groups->find($groupId);

        return $group === null || (bool) $group['can_manage_services'];
    }
}
