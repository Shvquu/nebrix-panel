<?php

declare(strict_types=1);

namespace Nebrix\Discord\Gateway;

use RuntimeException;

/** The gateway connection ended (close code from Discord, 0 = network). */
final class GatewayClosed extends RuntimeException
{
    public function __construct(public readonly int $closeCode, string $reason = '')
    {
        parent::__construct(sprintf('Gateway closed (%d)%s', $closeCode, $reason !== '' ? ': ' . $reason : ''));
    }
}
