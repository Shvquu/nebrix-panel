<?php

declare(strict_types=1);

namespace Nebrix\Dashboard;

use Nebrix\Account\TeamService;
use Nebrix\Auth\User;
use Nebrix\Billing\InvoiceRepository;
use Nebrix\Integration\IntegrationException;
use Nebrix\Payment\GatewayRegistry;
use Nebrix\Payment\PaymentOutcome;
use Nebrix\Provisioning\ProvisionerRegistry;
use Nebrix\Provisioning\ServiceAction;
use Nebrix\Provisioning\ServiceActionRunner;
use Nebrix\Provisioning\ServiceStateException;
use Nebrix\Repository\CustomerGroupRepository;
use Nebrix\Repository\UserRepository;
use Nebrix\Security\RateLimiter;
use Nebrix\Security\ValidationException;
use Nebrix\Service\Service;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Bulk actions of the service list and the invoice overview. Every item is
 * checked and executed on its own with the rules of the single action:
 *
 * - services: access through TeamService with "services.manage", the
 *   "manage services" switch of the owner's customer group, active service,
 *   the provisioner's own (non-destructive) power action, the per-service
 *   rate limit of ServiceController and the ServiceActionRunner (which
 *   audit-logs every action);
 * - invoices: own invoices only (members of a team cannot spend their credit
 *   on another account), paid through the regular credit gateway, each in
 *   its own transaction, oldest due date first.
 *
 * One failing item never stops the others; the result lists every item.
 */
class BulkActions
{
    public const SERVICE_ACTIONS = ['start', 'stop', 'restart'];
    public const MAX_ITEMS = 25;

    /** Bulk action => keys of the provisioners' actions, in order of preference (destructive ones are skipped). */
    private const ACTION_KEYS = [
        'start' => ['start'],
        'stop' => ['shutdown', 'stop'],
        'restart' => ['restart', 'reboot'],
    ];

    public function __construct(
        private readonly TeamService $team,
        private readonly ProvisionerRegistry $provisioners,
        private readonly ServiceActionRunner $runner,
        private readonly CustomerGroupRepository $groups,
        private readonly UserRepository $users,
        private readonly RateLimiter $limiter,
        private readonly InvoiceRepository $invoices,
        private readonly GatewayRegistry $gateways,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<int> $serviceIds
     * @return list<array{id: int, name: string, result: string, message: string}>
     */
    public function services(User $user, string $action, array $serviceIds, ?string $ip): array
    {
        if (!in_array($action, self::SERVICE_ACTIONS, true)) {
            throw ValidationException::withMessages(['action' => 'Choose one of the offered actions.']);
        }
        $results = [];
        foreach (array_slice(array_values(array_unique($serviceIds)), 0, self::MAX_ITEMS) as $id) {
            $service = $this->team->service($id, $user, 'services.manage');
            if ($service === null) {
                $results[] = self::result($id, '#' . $id, 'skipped', 'Service not found or no permission to manage it.');
                continue;
            }
            $results[] = $this->runServiceAction($service, $user, $action, $ip);
        }

        return $results;
    }

    /**
     * @return array{id: int, name: string, result: string, message: string}
     */
    private function runServiceAction(Service $service, User $user, string $action, ?string $ip): array
    {
        $name = $service->name;
        if (!$this->groupAllows($service, $user)) {
            return self::result($service->id, $name, 'skipped', 'Your customer group does not allow managing services.');
        }
        if (!$service->isActive() || !$this->provisioners->supportsService($service)) {
            return self::result($service->id, $name, 'skipped', 'This action is not available for the service.');
        }
        try {
            $available = $this->runner->available($service);
        } catch (IntegrationException $exception) {
            $this->logger->warning('Bulk action: service actions unavailable', ['service' => $service->id, 'message' => $exception->getMessage()]);

            return self::result($service->id, $name, 'failed', 'The action could not be executed. Please try again later or contact support.');
        }
        $key = null;
        foreach (self::ACTION_KEYS[$action] as $candidate) {
            if (isset($available[$candidate]) && $available[$candidate]->mode === ServiceAction::SYNC && !$available[$candidate]->danger && $available[$candidate]->fields === []) {
                $key = $candidate;
                break;
            }
        }
        if ($key === null) {
            return self::result($service->id, $name, 'skipped', 'This action is not available for the service.');
        }
        // The same limit as a single action on the service page.
        if (!$this->limiter->attempt('service-action:' . $service->id, 10, 300)) {
            return self::result($service->id, $name, 'skipped', 'Too many actions for this service. Please try again in a few minutes.');
        }
        try {
            $outcome = $this->runner->run($service, $key, [], $user->id, $ip);

            return self::result($service->id, $name, 'done', $outcome['message'] !== '' ? $outcome['message'] : 'The action has been executed.');
        } catch (ServiceStateException $exception) {
            return self::result($service->id, $name, 'failed', $exception->getMessage());
        } catch (IntegrationException $exception) {
            $this->logger->warning('Bulk service action failed', ['service' => $service->id, 'action' => $key, 'message' => $exception->getMessage()]);

            return self::result($service->id, $name, 'failed', 'The action could not be executed. Please try again later or contact support.');
        }
    }

    /**
     * Pays the selected own invoices with account credit, oldest due date first.
     *
     * @param list<int> $invoiceIds
     * @return list<array{id: int, name: string, result: string, message: string}>
     */
    public function payWithCredit(User $user, array $invoiceIds): array
    {
        $invoices = [];
        $results = [];
        foreach (array_slice(array_values(array_unique($invoiceIds)), 0, self::MAX_ITEMS) as $id) {
            // Own invoices only: shared invoices of a team are never paid with the member's credit.
            $invoice = $this->invoices->findForUser($id, $user->id);
            if ($invoice === null) {
                $results[] = self::result($id, '#' . $id, 'skipped', 'Invoice not found.');
                continue;
            }
            $invoices[] = $invoice;
        }
        usort($invoices, static fn (array $a, array $b): int => [(string) $a['due_at'], (int) $a['id']] <=> [(string) $b['due_at'], (int) $b['id']]);

        foreach ($invoices as $invoice) {
            $id = (int) $invoice['id'];
            $number = (string) $invoice['number'];
            // Fresh state and balance for every invoice (the previous ones used credit).
            $invoice = $this->invoices->findForUser($id, $user->id) ?? $invoice;
            $user = $this->users->find($user->id) ?? $user;
            if ($invoice['status'] !== InvoiceRepository::STATUS_UNPAID) {
                $results[] = self::result($id, $number, 'skipped', 'This invoice is already settled.');
                continue;
            }
            $gateway = $this->gateways->availableFor($invoice, $user)['credit'] ?? null;
            if ($gateway === null) {
                $results[] = self::result($id, $number, 'skipped', 'Your credit balance does not cover this invoice, or it cannot be paid with credit.');
                continue;
            }
            try {
                $outcome = $gateway->start($invoice, $user, '', '');
            } catch (Throwable $exception) {
                $this->logger->error('Bulk credit payment failed', ['invoice' => $id, 'message' => $exception->getMessage()]);
                $results[] = self::result($id, $number, 'failed', 'The payment could not be completed. Please try again later.');
                continue;
            }
            $results[] = $outcome instanceof PaymentOutcome && $outcome->isSuccessful()
                ? self::result($id, $number, 'done', 'Paid with account credit.')
                : self::result($id, $number, 'failed', $outcome instanceof PaymentOutcome ? $outcome->message : 'The payment could not be completed. Please try again later.');
        }

        return $results;
    }

    /** The "manage services" switch of the service owner's customer group (also for team members). */
    private function groupAllows(Service $service, User $user): bool
    {
        $groupId = $service->userId === $user->id ? $user->customerGroupId : $this->users->find($service->userId)?->customerGroupId;
        if ($groupId === null) {
            return true;
        }
        $group = $this->groups->find($groupId);

        return $group === null || (bool) $group['can_manage_services'];
    }

    /**
     * @return array{id: int, name: string, result: string, message: string}
     */
    private static function result(int $id, string $name, string $result, string $message): array
    {
        return ['id' => $id, 'name' => $name, 'result' => $result, 'message' => $message];
    }
}
