<?php

declare(strict_types=1);

namespace Nebrix\Performance;

use Nebrix\Core\Clock;
use Nebrix\Database\Connection;
use Nebrix\Http\Route;

/**
 * Web Vitals of real visitors (RUM), stored only as daily histograms per
 * page type: for every day, page type (route pattern such as
 * "/services/{id}") and metric the number of measurements per value range.
 * Single measurements, addresses, user IDs, cookies or URLs are never
 * stored; p75 and the share of good values are calculated from the
 * histograms (approximated within one range).
 */
class WebVitals
{
    /** Metrics with the upper bounds of their ranges (ms; CLS × 1000), "good" and "poor" thresholds (Google's Core Web Vitals). */
    public const METRICS = [
        'lcp' => ['label' => 'Largest Contentful Paint (LCP)', 'unit' => 'ms', 'good' => 2500, 'poor' => 4000],
        'inp' => ['label' => 'Interaction to Next Paint (INP)', 'unit' => 'ms', 'good' => 200, 'poor' => 500],
        'cls' => ['label' => 'Cumulative Layout Shift (CLS)', 'unit' => 'cls', 'good' => 100, 'poor' => 250],
        'ttfb' => ['label' => 'Time to First Byte (TTFB)', 'unit' => 'ms', 'good' => 800, 'poor' => 1800],
        'fid' => ['label' => 'First Input Delay (FID)', 'unit' => 'ms', 'good' => 100, 'poor' => 300],
    ];

    /** Upper bounds (inclusive) of the ranges of time metrics; the last range is open. */
    private const MS_BOUNDS = [50, 100, 150, 200, 250, 300, 400, 500, 600, 800, 1000, 1200, 1500, 1800, 2000, 2500, 3000, 3500, 4000, 5000, 6000, 8000, 10000, 15000, 20000, 30000];

    /** Upper bounds of the CLS ranges (× 1000). */
    private const CLS_BOUNDS = [0, 10, 25, 50, 75, 100, 150, 200, 250, 300, 400, 500, 750, 1000, 1500, 2500];

    /** Largest accepted value (ms; CLS × 1000) – larger ones are discarded as implausible. */
    private const MAX_VALUE = 120000;

    public const RETENTION_DAYS = 400;

    public function __construct(
        private readonly Connection $db,
        private readonly Clock $clock,
    ) {
    }

    /**
     * The page type of a route: its path with the parameter patterns
     * removed ("/services/{id:\d+}" → "/services/{id}").
     */
    public static function pageType(Route $route): string
    {
        return mb_substr((string) preg_replace('/\{([a-zA-Z_][a-zA-Z0-9_]*):(?:[^{}]+|\{[^{}]*\})+\}/', '{$1}', $route->path), 0, 120);
    }

    /**
     * @return list<int>
     */
    public static function bounds(string $metric): array
    {
        return $metric === 'cls' ? self::CLS_BOUNDS : self::MS_BOUNDS;
    }

    /** Index of the range of a value (ranges are "previous bound < value ≤ bound"). */
    public static function bucket(string $metric, int $value): int
    {
        foreach (self::bounds($metric) as $index => $bound) {
            if ($value <= $bound) {
                return $index;
            }
        }

        return count(self::bounds($metric));
    }

    /**
     * Adds one page view's measurements to today's histograms.
     *
     * @param array<string, int> $values metric => value (ms; CLS × 1000)
     */
    public function record(string $page, array $values): int
    {
        $rows = [];
        $params = [];
        $day = $this->clock->now()->format('Y-m-d');
        foreach ($values as $metric => $value) {
            if (!isset(self::METRICS[$metric]) || $value < 0 || $value > self::MAX_VALUE) {
                continue;
            }
            $rows[] = '(?, ?, ?, ?, 1)';
            array_push($params, $day, $page, $metric, self::bucket($metric, $value));
        }
        if ($rows === []) {
            return 0;
        }
        $this->db->run(
            'INSERT INTO `nx_web_vitals` (`day`, `page`, `metric`, `bucket`, `samples`) VALUES ' . implode(', ', $rows) . ' ON DUPLICATE KEY UPDATE `samples` = `samples` + 1',
            $params,
        );

        return count($rows);
    }

    /**
     * p75, share of good/poor values and the number of measurements per
     * page type and metric for the last $days days (today included).
     *
     * @return array{pages: array<string, array<string, array{p75: float|null, good: float, poor: float, samples: int}>>, overall: array<string, array{p75: float|null, good: float, poor: float, samples: int}>, trend: array<string, array<string, float|null>>, days: list<string>}
     */
    public function report(int $days): array
    {
        $since = $this->clock->now()->modify('-' . max(0, $days - 1) . ' days')->format('Y-m-d');
        $histograms = [];
        $overall = [];
        $daily = [];
        foreach ($this->db->fetchAll('SELECT `day`, `page`, `metric`, `bucket`, `samples` FROM `nx_web_vitals` WHERE `day` >= ?', [$since]) as $row) {
            [$page, $metric, $bucket, $samples, $day] = [(string) $row['page'], (string) $row['metric'], (int) $row['bucket'], (int) $row['samples'], (string) $row['day']];
            if (!isset(self::METRICS[$metric])) {
                continue;
            }
            $histograms[$page][$metric][$bucket] = ($histograms[$page][$metric][$bucket] ?? 0) + $samples;
            $overall[$metric][$bucket] = ($overall[$metric][$bucket] ?? 0) + $samples;
            $daily[$metric][$day][$bucket] = ($daily[$metric][$day][$bucket] ?? 0) + $samples;
        }
        $pages = [];
        foreach ($histograms as $page => $metrics) {
            foreach ($metrics as $metric => $histogram) {
                $pages[$page][$metric] = self::summary($metric, $histogram);
            }
        }
        // Page types with the most measurements first.
        uasort($pages, static fn (array $a, array $b): int => max(array_column($b, 'samples')) <=> max(array_column($a, 'samples')));
        $dayList = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $dayList[] = $this->clock->now()->modify('-' . $i . ' days')->format('Y-m-d');
        }
        $trend = [];
        foreach (self::METRICS as $metric => $definition) {
            foreach ($dayList as $day) {
                $trend[$metric][$day] = isset($daily[$metric][$day]) ? self::summary($metric, $daily[$metric][$day])['p75'] : null;
            }
        }

        return [
            'pages' => $pages,
            'overall' => array_map(static fn (string $metric): array => self::summary($metric, $overall[$metric] ?? []), array_combine(array_keys(self::METRICS), array_keys(self::METRICS))),
            'trend' => $trend,
            'days' => $dayList,
        ];
    }

    /**
     * @param array<int, int> $histogram range index => measurements
     * @return array{p75: float|null, good: float, poor: float, samples: int}
     */
    public static function summary(string $metric, array $histogram): array
    {
        $total = array_sum($histogram);
        if ($total === 0) {
            return ['p75' => null, 'good' => 0.0, 'poor' => 0.0, 'samples' => 0];
        }
        $bounds = self::bounds($metric);
        ksort($histogram);
        $rank = 0.75 * $total;
        $before = 0;
        $p75 = null;
        $good = 0;
        $poor = 0;
        foreach ($histogram as $bucket => $count) {
            $lower = $bucket === 0 ? 0 : $bounds[$bucket - 1];
            $upper = $bounds[$bucket] ?? $lower;
            if ($p75 === null && $before + $count >= $rank) {
                // Linear within the range; the open last range reports its lower bound.
                $p75 = $lower + ($upper - $lower) * ($rank - $before) / max(1, $count);
            }
            $before += $count;
            if ($upper <= self::METRICS[$metric]['good'] && isset($bounds[$bucket])) {
                $good += $count;
            } elseif ($lower >= self::METRICS[$metric]['poor']) {
                $poor += $count;
            }
        }

        return ['p75' => $p75, 'good' => $good / (float) $total, 'poor' => $poor / (float) $total, 'samples' => $total];
    }

    /** Removes histograms older than RETENTION_DAYS (scheduler). */
    public function prune(): int
    {
        return $this->db->run('DELETE FROM `nx_web_vitals` WHERE `day` < ?', [$this->clock->now()->modify('-' . self::RETENTION_DAYS . ' days')->format('Y-m-d')])->rowCount();
    }
}
