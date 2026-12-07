<?php

declare(strict_types=1);

namespace Nebrix\Provisioning;

use Nebrix\Billing\InvoiceService;
use Nebrix\Queue\JobHandler;

final class JobRegistry
{
    /**
     * @return array<string, class-string<JobHandler>>
     */
    public static function handlers(): array
    {
        return [
            \Nebrix\Mail\Mailer::JOB_TYPE => \Nebrix\Mail\SendMailJob::class,
            InvoiceService::JOB_FULFIL_ORDER => FulfilOrderJob::class,
            ProvisioningService::JOB_PROVISION => ProvisionServiceJob::class,
            ProvisioningService::JOB_SUSPEND => SuspendServiceJob::class,
            InvoiceService::JOB_UNSUSPEND_SERVICE => UnsuspendServiceJob::class,
            ProvisioningService::JOB_TERMINATE => TerminateServiceJob::class,
            \Nebrix\Discord\DiscordService::JOB_SYNC => \Nebrix\Discord\DiscordSyncJob::class,
            \Nebrix\Discord\Bot\DiscordMessenger::JOB => \Nebrix\Discord\Bot\DiscordMessageJob::class,
            \Nebrix\Discord\Tickets\TicketSync::JOB => \Nebrix\Discord\Tickets\TicketThreadJob::class,
            \Nebrix\Discord\Roles\RolePanelService::JOB => \Nebrix\Discord\Roles\RolePanelJob::class,
            InvoiceService::JOB_APPLY_CHANGE => \Nebrix\Service\ServiceChangeJob::class,
            \Nebrix\Notification\NotificationRouter::JOB_DISCORD_DM => \Nebrix\Notification\DiscordDirectMessageJob::class,
            \Nebrix\Notification\StaffNotifier::JOB => \Nebrix\Notification\StaffWebhookJob::class,
            \Nebrix\Server\Snapshots\SnapshotService::JOB_TYPE => \Nebrix\Server\Snapshots\SnapshotJob::class,
            \Nebrix\Server\AdditionalIpv4Job::JOB_TYPE => \Nebrix\Server\AdditionalIpv4Job::class,
            \Nebrix\Server\ReverseDns\ReverseDnsCleanupJob::JOB_TYPE => \Nebrix\Server\ReverseDns\ReverseDnsCleanupJob::class,
            \Nebrix\Marketing\NewsletterCampaigns::JOB_BATCH => \Nebrix\Marketing\NewsletterBatchJob::class,
            \Nebrix\Service\Addon\AddonService::JOB_PROVISION => \Nebrix\Service\Addon\ProvisionAddonJob::class,
            \Nebrix\Service\Addon\AddonService::JOB_DEPROVISION => \Nebrix\Service\Addon\DeprovisionAddonJob::class,
            \Nebrix\Game\SoftwareChangeService::JOB => \Nebrix\Game\SoftwareChangeJob::class,
        ];
    }
}
