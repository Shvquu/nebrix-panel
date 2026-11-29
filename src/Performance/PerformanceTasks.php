<?php

declare(strict_types=1);

namespace Nebrix\Performance;

use Nebrix\Cache\DatabaseCacheStore;
use Nebrix\Marketing\ImageVariantBackfill;

/**
 * Scheduler tasks of the performance area.
 */
final class PerformanceTasks
{
    public function __construct(
        private readonly ImageVariantBackfill $imageVariants,
        private readonly WebVitals $vitals,
        private readonly DatabaseCacheStore $publicCache,
    ) {
    }

    /**
     * @return array<string, array{0: int, 1: callable(): string}> task => [interval minutes, callback]
     */
    public function tasks(): array
    {
        return [
            // Responsive AVIF/WebP variants of images that have none yet.
            'media.variants' => [15, fn (): string => sprintf('%d image(s) prepared in responsive sizes', $this->imageVariants->run())],
            // Web Vitals histograms older than WebVitals::RETENTION_DAYS, expired entries of nx_public_cache.
            'performance.cleanup' => [1440, fn (): string => sprintf('%d old Web Vitals row(s) and %d expired cache entr(ies) removed', $this->vitals->prune(), $this->publicCache->prune())],
        ];
    }
}
