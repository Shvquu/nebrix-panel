<?php

declare(strict_types=1);

namespace Nebrix\Live;

/**
 * Which services a live stream may report: the user's own services plus
 * the services other accounts shared with the user with "services.view"
 * (team access), or – for staff on the admin service page – one service.
 *
 * The scope is computed when a stream starts (streams last only a few
 * seconds), so a revoked membership ends with the next reconnect.
 */
final class LiveScope
{
    /**
     * @param list<int> $ownerIds accounts whose services are read
     * @param array<int, array{all: bool, ids: list<int>}> $shared owner => shared services
     */
    private function __construct(
        public readonly array $ownerIds,
        public readonly ?int $ownUserId,
        public readonly array $shared,
        public readonly ?int $serviceId,
    ) {
    }

    /**
     * @param array<int, array{all: bool, ids: list<int>}> $shared
     */
    public static function forUser(int $userId, array $shared): self
    {
        unset($shared[$userId]);

        return new self(array_values(array_unique([$userId, ...array_keys($shared)])), $userId, $shared, null);
    }

    /** A single service (staff). */
    public static function forService(int $serviceId): self
    {
        return new self([], null, [], $serviceId);
    }

    public function covers(int $serviceId, int $ownerId): bool
    {
        if ($this->serviceId !== null) {
            return $serviceId === $this->serviceId;
        }
        if ($ownerId === $this->ownUserId) {
            return true;
        }
        $membership = $this->shared[$ownerId] ?? null;

        return $membership !== null && ($membership['all'] || in_array($serviceId, $membership['ids'], true));
    }
}
