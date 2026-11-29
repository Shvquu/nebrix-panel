<?php

declare(strict_types=1);

namespace Nebrix\Controller\Admin;

use Nebrix\Http\Controller;
use Nebrix\Http\Request;
use Nebrix\Http\Response;
use Nebrix\Performance\ProductionChecks;
use Nebrix\Performance\WebVitals;
use Nebrix\Settings\SettingsRepository;
use Nebrix\Website\CatalogCache;

/**
 * Admin → Performance (permission settings.system): Web Vitals of real
 * visitors per page type (p75, share of good values, daily trend), the
 * state of the catalog cache and the production checks of the runtime
 * (OPcache, template cache, class map, cache driver, image formats).
 */
final class PerformanceController extends Controller
{
    private const PERIODS = [7, 28, 90];

    public function __construct(
        private readonly WebVitals $vitals,
        private readonly CatalogCache $cache,
        private readonly SettingsRepository $settings,
        private readonly ProductionChecks $checks,
    ) {
    }

    public function index(Request $request): Response
    {
        $days = (int) $request->string('days', '28');
        $days = in_array($days, self::PERIODS, true) ? $days : 28;
        $report = $this->vitals->report($days);
        $decimal = $this->container->get(\Nebrix\View\Translator::class)->locale() === 'de' ? ',' : '.';
        $cards = [];
        foreach (WebVitals::METRICS as $metric => $definition) {
            $summary = $report['overall'][$metric];
            if ($metric === 'fid' && $summary['samples'] === 0) {
                continue; // FID only matters for browsers without INP
            }
            $cards[$metric] = self::present($metric, $summary, $decimal) + ['label' => $definition['label'], 'spark' => self::sparkline(array_values($report['trend'][$metric]))];
        }
        $pages = [];
        foreach ($report['pages'] as $page => $metrics) {
            $row = ['page' => $page, 'samples' => max(array_column($metrics, 'samples'))];
            foreach (array_keys(WebVitals::METRICS) as $metric) {
                $row[$metric] = isset($metrics[$metric]) ? self::present($metric, $metrics[$metric], $decimal) : null;
            }
            $pages[] = $row;
        }

        return $this->render($request, 'admin/performance/index.twig', [
            'days' => $days,
            'periods' => self::PERIODS,
            'cards' => $cards,
            'pages' => array_slice($pages, 0, 100),
            'rum' => [
                'panel' => $this->settings->bool('performance.rum_enabled'),
                'website' => $this->settings->bool('performance.rum_website'),
                'rate' => $this->settings->int('performance.rum_sample_percent'),
            ],
            'cache' => $this->cache->status(),
            'checks' => $this->checks->run(),
            'production' => $this->checks->production(),
        ]);
    }

    public function clearCache(Request $request): Response
    {
        $this->cache->forget();
        $this->audit($request, 'performance.cache_cleared', 'cache', CatalogCache::KEY);
        $this->flash($request, 'success', 'The catalog cache has been cleared. The next page view prepares it again.');

        return $this->redirect('/admin/performance');
    }

    /**
     * @param array{p75: float|null, good: float, poor: float, samples: int} $summary
     * @return array{value: string, rating: string, good: int, samples: int}
     */
    private static function present(string $metric, array $summary, string $decimal): array
    {
        $definition = WebVitals::METRICS[$metric];
        $p75 = $summary['p75'];
        $rating = match (true) {
            $p75 === null => 'none',
            $p75 <= $definition['good'] => 'good',
            $p75 <= $definition['poor'] => 'needs-improvement',
            default => 'poor',
        };
        $value = match (true) {
            $p75 === null => '–',
            $definition['unit'] === 'cls' => number_format($p75 / 1000, 2, $decimal, ''),
            $p75 >= 1000 => number_format($p75 / 1000, 1, $decimal, '') . ' s',
            default => (string) (int) round($p75) . ' ms',
        };

        return ['value' => $value, 'rating' => $rating, 'good' => (int) round($summary['good'] * 100), 'samples' => $summary['samples']];
    }

    /**
     * Points of an SVG polyline (160 × 36) for the daily p75 values; days
     * without measurements are left out.
     *
     * @param list<float|null> $values
     */
    private static function sparkline(array $values): string
    {
        $known = array_filter($values, static fn (?float $v): bool => $v !== null);
        if (count($known) < 2) {
            return '';
        }
        $max = max($known) ?: 1.0;
        $step = 160 / max(1, count($values) - 1);
        $points = [];
        foreach ($values as $i => $value) {
            if ($value !== null) {
                $points[] = sprintf('%.1f,%.1f', $i * $step, 34 - 32 * $value / $max);
            }
        }

        return implode(' ', $points);
    }
}
