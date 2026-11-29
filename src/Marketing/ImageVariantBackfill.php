<?php

declare(strict_types=1);

namespace Nebrix\Marketing;

use Nebrix\Game\GameImageStore;

/**
 * Scheduler task media.variants: creates the responsive variants of images
 * that have none yet (uploaded before this feature, or before the server
 * could write AVIF/WebP) – a few per run, so a run stays short.
 */
final class ImageVariantBackfill
{
    public function __construct(
        private readonly MediaStore $media,
        private readonly GameImageStore $games,
    ) {
    }

    /** Number of images prepared in this run (failures are logged by the store). */
    public function run(int $limit = 20): int
    {
        $done = 0;
        foreach ([$this->games, $this->media] as $store) {
            foreach ($store->names() as $name) {
                if ($done >= $limit) {
                    return $done;
                }
                if ($store->variants()->outdated($name) && $store->generateVariants($name)) {
                    $done++;
                }
            }
        }

        return $done;
    }
}
