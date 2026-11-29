<?php

declare(strict_types=1);

namespace Nebrix\Game;

use Nebrix\Core\Config;
use Nebrix\Marketing\MediaStore;
use Psr\Log\LoggerInterface;

/**
 * Cover images of games. Same safe handling as the images of the marketing
 * area (PNG/JPEG detected from the content, max. 2 MB and 4096×4096 px,
 * metadata removed, random names), stored under storage/uploads/games –
 * outside the document root – and served by GameImageController only while
 * the image belongs to an active game (staff with products.view also see
 * those of inactive games).
 */
final class GameImageStore extends MediaStore
{
    /**
     * @param bool $requireHttpUpload false only in tests and the demo seed (files that were not uploaded through PHP)
     */
    public function __construct(Config $config, ?string $directory = null, bool $requireHttpUpload = true, ?LoggerInterface $logger = null)
    {
        parent::__construct($config, $directory ?? $config->string('paths.base') . '/storage/uploads/games', $requireHttpUpload, $logger);
    }
}
