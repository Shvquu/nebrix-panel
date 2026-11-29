<?php

declare(strict_types=1);

namespace Nebrix\Tests\Support;

/**
 * Removes temporary test directories including subdirectories (e.g. the
 * "variants" directory of an image store).
 */
final class TemporaryFiles
{
    public static function remove(string $directory): void
    {
        if ($directory === '' || !is_dir($directory) || !str_starts_with(realpath($directory) ?: '', realpath(sys_get_temp_dir()) ?: '/nonexistent')) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}
