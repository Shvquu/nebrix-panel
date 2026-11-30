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
    public function __construct(
        private readonly Config $settings,
        private readonly ?string $folder = null,
        bool $requireHttpUpload = true,
        private readonly ?LoggerInterface $log = null,
    ) {
        parent::__construct($settings, $folder ?? $settings->string('paths.base') . '/storage/uploads/games', $requireHttpUpload, $log);
    }

    /**
     * The same store for files the panel ships itself (the covers of the
     * game catalog preset) instead of HTTP uploads – same checks otherwise.
     */
    public function localFiles(): self
    {
        return new self($this->settings, $this->folder, false, $this->log);
    }
}
