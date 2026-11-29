<?php

declare(strict_types=1);

namespace Nebrix\Ai;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Settings\SettingsRepository;

/**
 * Usage log of the AI texts (nx_ai_usage): who used which template and model
 * when, with the token counts reported by the provider and the outcome. No
 * prompt or output text is stored.
 *
 * Limits are enforced here before a request is sent: a row is reserved
 * ("pending", counting its maximum size against the daily budget) under a
 * named lock, so concurrent requests cannot exceed the per-user hourly limit
 * or the daily budget of the installation. The reservation keeps counting
 * until the provider reports the real usage – also for a failed request,
 * unless it certainly was not processed (fail closed). The day follows the
 * panel time zone (general.timezone).
 */
class UsageLog
{
    public const PENDING = 'pending';
    public const COMPLETED = 'completed';
    public const UNSTRUCTURED = 'unstructured';
    public const INCOMPLETE = 'incomplete';
    public const REFUSED = 'refused';
    public const FAILED = 'failed';

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly SettingsRepository $settings,
    ) {
    }

    /**
     * Checks the limits and reserves a usage row.
     *
     * @throws AiException rate_limited or budget
     */
    public function reserve(int $userId, string $provider, string $template, string $model, int $reservedTokens, int $hourlyLimit, int $dailyBudget): int
    {
        return $this->db->withLock('nebrix:ai-usage', 10, function () use ($userId, $provider, $template, $model, $reservedTokens, $hourlyLimit, $dailyBudget): int {
            $since = $this->clock->now()->modify('-1 hour')->format('Y-m-d H:i:s');
            $recent = (int) $this->db->fetchValue('SELECT COUNT(*) FROM `nx_ai_usage` WHERE `user_id` = ? AND `created_at` >= ?', [$userId, $since]);
            if ($recent >= $hourlyLimit) {
                throw new AiException('You have reached your limit of :limit AI requests per hour. Please try again later.', 'rate_limited', ['limit' => $hourlyLimit]);
            }
            if ($this->tokensToday() + $reservedTokens > $dailyBudget) {
                throw new AiException('The daily AI budget of this installation is used up. Please try again tomorrow or ask an administrator to raise the budget.', 'budget');
            }

            return $this->db->insert('nx_ai_usage', [
                'user_id' => $userId,
                'provider' => mb_substr($provider, 0, 20),
                'template' => mb_substr($template, 0, 40),
                'model' => mb_substr($model, 0, 64),
                'status' => self::PENDING,
                'reserved_tokens' => max(0, $reservedTokens),
                'created_at' => $this->clock->nowString(),
            ]);
        });
    }

    /**
     * Records the outcome with the token counts reported by the provider.
     *
     * @param bool $releaseReservation the provider certainly did not process the request (never
     *        sent, or rejected with an error answer): the reservation is set to 0 and no longer
     *        counts. Otherwise a row without reported usage keeps counting its reservation.
     */
    public function finish(int $id, string $status, int $inputTokens, int $outputTokens, ?string $requestId, bool $releaseReservation = false): void
    {
        $this->db->update('nx_ai_usage', [
            'status' => $status,
            'input_tokens' => max(0, $inputTokens),
            'output_tokens' => max(0, $outputTokens),
            'request_id' => $requestId !== null ? mb_substr($requestId, 0, 100) : null,
            'finished_at' => $this->clock->nowString(),
        ] + ($releaseReservation ? ['reserved_tokens' => 0] : []), ['id' => $id]);
    }

    /**
     * Tokens of today counted against the daily budget: the usage the
     * provider reported; a request without reported usage (pending, or
     * failed e.g. by a timeout after it was sent – OpenAI has probably
     * processed and billed it) with its reservation, the upper bound of its
     * size. A reservation is released (0) only for requests that were
     * certainly not processed.
     */
    public function tokensToday(): int
    {
        return (int) $this->db->fetchValue(
            'SELECT COALESCE(SUM(CASE WHEN `input_tokens` + `output_tokens` > 0 THEN `input_tokens` + `output_tokens` ELSE `reserved_tokens` END), 0)
             FROM `nx_ai_usage` WHERE `created_at` >= ?',
            [$this->dayStart()],
        );
    }

    /**
     * Usage of today and this month; per staff member for the month.
     *
     * @return array{today: array{requests: int, input_tokens: int, output_tokens: int}, month: array{requests: int, input_tokens: int, output_tokens: int}, used_today: int, users: list<array{user_id: int|null, name: string, email: string, requests: int, input_tokens: int, output_tokens: int, failed: int}>}
     */
    public function summary(?int $onlyUserId = null): array
    {
        $totals = function (string $since) use ($onlyUserId): array {
            $sql = 'SELECT COUNT(*) AS requests, COALESCE(SUM(`input_tokens`), 0) AS input_tokens, COALESCE(SUM(`output_tokens`), 0) AS output_tokens FROM `nx_ai_usage` WHERE `created_at` >= ?';
            $params = [$since];
            if ($onlyUserId !== null) {
                $sql .= ' AND `user_id` = ?';
                $params[] = $onlyUserId;
            }
            $row = $this->db->fetchOne($sql, $params) ?? [];

            return ['requests' => (int) ($row['requests'] ?? 0), 'input_tokens' => (int) ($row['input_tokens'] ?? 0), 'output_tokens' => (int) ($row['output_tokens'] ?? 0)];
        };

        $sql = "SELECT a.`user_id`, u.`first_name`, u.`last_name`, u.`email`, COUNT(*) AS requests,
                    COALESCE(SUM(a.`input_tokens`), 0) AS input_tokens, COALESCE(SUM(a.`output_tokens`), 0) AS output_tokens,
                    SUM(CASE WHEN a.`status` IN ('failed', 'refused', 'incomplete') THEN 1 ELSE 0 END) AS failed
                FROM `nx_ai_usage` a LEFT JOIN `nx_users` u ON u.`id` = a.`user_id`
                WHERE a.`created_at` >= ?";
        $params = [$this->monthStart()];
        if ($onlyUserId !== null) {
            $sql .= ' AND a.`user_id` = ?';
            $params[] = $onlyUserId;
        }
        $sql .= ' GROUP BY a.`user_id`, u.`first_name`, u.`last_name`, u.`email` ORDER BY SUM(a.`input_tokens`) + SUM(a.`output_tokens`) DESC LIMIT 100';

        $users = [];
        foreach ($this->db->fetchAll($sql, $params) as $row) {
            $users[] = [
                'user_id' => $row['user_id'] !== null ? (int) $row['user_id'] : null,
                'name' => trim((string) ($row['first_name'] ?? '') . ' ' . (string) ($row['last_name'] ?? '')),
                'email' => (string) ($row['email'] ?? ''),
                'requests' => (int) $row['requests'],
                'input_tokens' => (int) $row['input_tokens'],
                'output_tokens' => (int) $row['output_tokens'],
                'failed' => (int) $row['failed'],
            ];
        }

        return [
            'today' => $totals($this->dayStart()),
            'month' => $totals($this->monthStart()),
            'used_today' => $this->tokensToday(),
            'users' => $users,
        ];
    }

    /** Start of the current day in the panel time zone, as UTC DATETIME. */
    public function dayStart(): string
    {
        return $this->clock->now()->setTimezone($this->zone())->setTime(0, 0)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Start of the current month in the panel time zone, as UTC DATETIME. */
    public function monthStart(): string
    {
        $local = $this->clock->now()->setTimezone($this->zone());

        return $local->setDate((int) $local->format('Y'), (int) $local->format('n'), 1)->setTime(0, 0)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function zone(): \DateTimeZone
    {
        try {
            return new \DateTimeZone($this->settings->string('general.timezone') ?: 'UTC');
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }
}
