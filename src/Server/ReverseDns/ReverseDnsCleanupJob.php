<?php

declare(strict_types=1);

namespace Nebrix\Server\ReverseDns;

use Nebrix\Queue\FailureAwareJobHandler;
use Psr\Log\LoggerInterface;

/**
 * Queue job "service.rdns_cleanup": removes the PTR record of an address
 * that was returned to its IP pool (pool linked to Hetzner Robot reverse
 * DNS). Dispatched by IpPoolService when addresses are released; best
 * effort – a final failure is logged for the staff.
 */
final class ReverseDnsCleanupJob implements FailureAwareJobHandler
{
    public const JOB_TYPE = 'service.rdns_cleanup';

    public function __construct(
        private readonly ReverseDnsService $rdns,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function handle(array $payload): void
    {
        $this->rdns->removeReleased((int) ($payload['service_id'] ?? 0), (string) ($payload['address'] ?? ''), (int) ($payload['integration_id'] ?? 0));
    }

    public function failed(array $payload, string $error): void
    {
        $this->logger->error('The PTR record of a released address could not be removed; remove it in Hetzner Robot', [
            'address' => (string) ($payload['address'] ?? ''),
            'service' => (int) ($payload['service_id'] ?? 0),
            'message' => $error,
        ]);
    }
}
