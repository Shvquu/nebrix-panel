<?php

declare(strict_types=1);

namespace Nebrix\Game;

use Nebrix\Queue\FailureAwareJobHandler;

/**
 * Applies a change of the server software (new egg, then reinstall).
 */
final class SoftwareChangeJob implements FailureAwareJobHandler
{
    public function __construct(private readonly SoftwareChangeService $changes)
    {
    }

    public function handle(array $payload): void
    {
        $this->changes->apply((int) ($payload['change_id'] ?? 0));
    }

    public function failed(array $payload, string $error): void
    {
        $this->changes->failed((int) ($payload['change_id'] ?? 0), $error);
    }
}
