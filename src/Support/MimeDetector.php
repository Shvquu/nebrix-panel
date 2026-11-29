<?php

declare(strict_types=1);

namespace Nebrix\Support;

/**
 * MIME type detection by content (finfo) with one shared finfo instance per
 * process: creating finfo loads the whole magic database (several MB) each time.
 */
final class MimeDetector
{
    private static ?\finfo $finfo = null;

    public static function file(string $path): ?string
    {
        $mime = (self::$finfo ??= new \finfo(FILEINFO_MIME_TYPE))->file($path);

        return is_string($mime) ? $mime : null;
    }

    public static function buffer(string $content): ?string
    {
        $mime = (self::$finfo ??= new \finfo(FILEINFO_MIME_TYPE))->buffer($content);

        return is_string($mime) ? $mime : null;
    }
}
