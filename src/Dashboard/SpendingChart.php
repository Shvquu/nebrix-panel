<?php

declare(strict_types=1);

namespace Nebrix\Dashboard;

use DateTimeImmutable;
use DateTimeZone;
use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Settings\SettingsRepository;

/**
 * Monthly spending of a customer for the invoice overview: paid invoices
 * (gross) of the last 12 months by month of payment in the configured
 * time zone, in the shop currency. Credit top-ups are left out (the
 * invoices paid with that credit are counted); refunded invoices too.
 * Geometry of the SVG bars is computed here, so the template needs no
 * inline styles or scripts.
 */
class SpendingChart
{
    public const MONTHS = 12;
    private const WIDTH = 900;
    private const HEIGHT = 170;
    private const BAR_GAP = 14;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
        private readonly SettingsRepository $settings,
    ) {
    }

    /**
     * @return array{currency: string, total: int, max: int, months: list<array{key: string, label_month: int, label_year: int, amount: int, x: float, y: float, width: float, height: float}>, width: int, height: int, other_currencies: bool}
     */
    public function forUser(int $userId): array
    {
        $currency = $this->settings->string('general.default_currency') ?: 'EUR';
        try {
            $zone = new DateTimeZone($this->settings->string('general.timezone') ?: 'UTC');
        } catch (\Exception) {
            $zone = new DateTimeZone('UTC');
        }
        $current = $this->clock->now()->setTimezone($zone)->modify('first day of this month')->setTime(0, 0);
        $start = $current->modify('-' . (self::MONTHS - 1) . ' months');

        $months = [];
        for ($i = 0; $i < self::MONTHS; $i++) {
            $month = $start->modify('+' . $i . ' months');
            $months[$month->format('Y-m')] = ['month' => (int) $month->format('n'), 'year' => (int) $month->format('Y'), 'amount' => 0];
        }

        $rows = $this->db->fetchAll(
            "SELECT `total`, `currency`, `paid_at` FROM `nx_invoices`
              WHERE `user_id` = ? AND `status` = 'paid' AND `type` <> 'credit' AND `paid_at` IS NOT NULL AND `paid_at` >= ?",
            [$userId, $start->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')],
        );
        $other = false;
        foreach ($rows as $row) {
            if (strtoupper((string) $row['currency']) !== $currency) {
                $other = true;
                continue;
            }
            $key = (new DateTimeImmutable((string) $row['paid_at'], new DateTimeZone('UTC')))->setTimezone($zone)->format('Y-m');
            if (isset($months[$key])) {
                $months[$key]['amount'] += (int) $row['total'];
            }
        }

        $max = max(0, ...array_column($months, 'amount'));
        $slot = self::WIDTH / self::MONTHS;
        $bars = [];
        $index = 0;
        foreach ($months as $key => $month) {
            $height = $max > 0 ? round($month['amount'] / $max * (self::HEIGHT - 4), 2) : 0.0;
            if ($month['amount'] > 0) {
                $height = max(2.0, $height);
            }
            $bars[] = [
                'key' => $key,
                'label_month' => $month['month'],
                'label_year' => $month['year'],
                'amount' => $month['amount'],
                'x' => round($index * $slot + self::BAR_GAP / 2, 2),
                'y' => round(self::HEIGHT - $height, 2),
                'width' => round($slot - self::BAR_GAP, 2),
                'height' => $height,
            ];
            $index++;
        }

        return [
            'currency' => $currency,
            'total' => array_sum(array_column($months, 'amount')),
            'max' => $max,
            'months' => $bars,
            'width' => self::WIDTH,
            'height' => self::HEIGHT,
            'other_currencies' => $other,
        ];
    }
}
