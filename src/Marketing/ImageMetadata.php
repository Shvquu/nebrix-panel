<?php

declare(strict_types=1);

namespace Nebrix\Marketing;

use UnexpectedValueException;

/**
 * Removes metadata from uploaded images without decoding or re-encoding
 * them (GD is not available on every installation): camera and software
 * data, GPS position, author, captions and comments must not be published
 * with a blog cover.
 *
 * - JPEG: drops the segments APP1 (Exif, XMP), APP13 (IPTC/Photoshop) and
 *   COM, the APP2 "MPF" index and everything after the end of the image
 *   (phones append further pictures with their own Exif data there). The
 *   Exif orientation is kept in a minimal Exif segment of its own (one
 *   entry, nothing else), so portrait photos are not shown rotated. All
 *   other segments (JFIF, ICC profile, Adobe, quantisation and Huffman
 *   tables, frame and scan headers) and the compressed image data are
 *   copied byte for byte.
 * - PNG: drops the chunks eXIf, tEXt, zTXt and iTXt and anything after
 *   IEND; all other chunks are copied unchanged with their CRC.
 *
 * Malformed structures (lengths beyond the end of the file, missing end
 * marker) are rejected instead of being copied.
 */
final class ImageMetadata
{
    /** PNG chunks with metadata: Exif and texts (author, description, software, XMP, …). */
    private const PNG_METADATA_CHUNKS = ['eXIf', 'tEXt', 'zTXt', 'iTXt'];

    private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    /** Exif tag "Orientation". */
    private const EXIF_ORIENTATION = 0x0112;

    /**
     * @param int $imageType IMAGETYPE_JPEG or IMAGETYPE_PNG
     *
     * @throws UnexpectedValueException for malformed images and other types
     */
    public static function strip(string $data, int $imageType): string
    {
        return match ($imageType) {
            IMAGETYPE_JPEG => self::stripJpeg($data),
            IMAGETYPE_PNG => self::stripPng($data),
            default => throw new UnexpectedValueException('Only JPEG and PNG images are supported.'),
        };
    }

    private static function stripPng(string $data): string
    {
        if (!str_starts_with($data, self::PNG_SIGNATURE)) {
            throw new UnexpectedValueException('Not a PNG image.');
        }
        $length = strlen($data);
        $out = self::PNG_SIGNATURE;
        $pos = strlen(self::PNG_SIGNATURE);
        while ($pos + 12 <= $length) {
            $chunkLength = self::uint32($data, $pos, false);
            $type = substr($data, $pos + 4, 4);
            if ($chunkLength > 0x7FFFFFFF || preg_match('/^[A-Za-z]{4}$/', $type) !== 1 || $chunkLength > $length - $pos - 12) {
                throw new UnexpectedValueException('Malformed PNG chunk.');
            }
            if ($pos === strlen(self::PNG_SIGNATURE) && $type !== 'IHDR') {
                throw new UnexpectedValueException('The PNG image does not start with IHDR.');
            }
            if (!in_array($type, self::PNG_METADATA_CHUNKS, true)) {
                $out .= substr($data, $pos, 12 + $chunkLength);
            }
            $pos += 12 + $chunkLength;
            if ($type === 'IEND') {
                return $out;
            }
        }

        throw new UnexpectedValueException('The PNG image has no end (IEND).');
    }

    private static function stripJpeg(string $data): string
    {
        $length = strlen($data);
        if ($length < 4 || !str_starts_with($data, "\xFF\xD8")) {
            throw new UnexpectedValueException('Not a JPEG image.');
        }
        $out = "\xFF\xD8";
        $pos = 2;
        $orientationKept = false;
        while ($pos < $length) {
            if ($data[$pos] !== "\xFF") {
                throw new UnexpectedValueException('Malformed JPEG segment.');
            }
            while ($pos < $length && $data[$pos] === "\xFF") {
                $pos++; // fill bytes before a marker
            }
            if ($pos >= $length) {
                break;
            }
            $marker = ord($data[$pos++]);
            if ($marker === 0xD9) {
                return $out . "\xFF\xD9"; // end of image: anything after it is dropped
            }
            if ($marker === 0x00 || $marker === 0xD8) {
                throw new UnexpectedValueException('Malformed JPEG segment.');
            }
            if (($marker >= 0xD0 && $marker <= 0xD7) || $marker === 0x01) {
                $out .= "\xFF" . chr($marker); // markers without a length
                continue;
            }
            if ($pos + 2 > $length) {
                throw new UnexpectedValueException('Malformed JPEG segment.');
            }
            $segmentLength = (ord($data[$pos]) << 8) | ord($data[$pos + 1]);
            if ($segmentLength < 2 || $segmentLength > $length - $pos) {
                throw new UnexpectedValueException('Malformed JPEG segment.');
            }
            $payload = substr($data, $pos + 2, $segmentLength - 2);
            $segment = "\xFF" . chr($marker) . substr($data, $pos, $segmentLength);
            $pos += $segmentLength;

            if ($marker === 0xE1) { // APP1: Exif or XMP – only the orientation survives
                $orientation = str_starts_with($payload, "Exif\0\0") ? self::exifOrientation(substr($payload, 6)) : null;
                if ($orientation !== null && !$orientationKept) {
                    $out .= self::orientationSegment($orientation);
                    $orientationKept = true;
                }
                continue;
            }
            if ($marker === 0xED || $marker === 0xFE || ($marker === 0xE2 && str_starts_with($payload, "MPF\0"))) {
                continue; // APP13 (IPTC/Photoshop), COM, the index of appended pictures
            }
            $out .= $segment;

            if ($marker === 0xDA) {
                // Start of scan: the compressed data runs up to the next marker; 0xFF is only followed by
                // 0x00 (stuffing), a restart marker or further fill bytes inside it.
                $start = $pos;
                while (true) {
                    $ff = strpos($data, "\xFF", $pos);
                    if ($ff === false || $ff + 1 >= $length) {
                        throw new UnexpectedValueException('The JPEG image has no end (EOI).');
                    }
                    $next = ord($data[$ff + 1]);
                    if ($next === 0x00 || ($next >= 0xD0 && $next <= 0xD7)) {
                        $pos = $ff + 2;
                    } elseif ($next === 0xFF) {
                        $pos = $ff + 1;
                    } else {
                        $out .= substr($data, $start, $ff - $start);
                        $pos = $ff;
                        break;
                    }
                }
            }
        }

        throw new UnexpectedValueException('The JPEG image has no end (EOI).');
    }

    /** The orientation (2–8) of an Exif block (TIFF structure), or null for none, normal or unreadable. */
    private static function exifOrientation(string $tiff): ?int
    {
        $length = strlen($tiff);
        $order = substr($tiff, 0, 2);
        if ($length < 8 || ($order !== 'II' && $order !== 'MM')) {
            return null;
        }
        $little = $order === 'II';
        if (self::uint16($tiff, 2, $little) !== 42) {
            return null;
        }
        $ifd = self::uint32($tiff, 4, $little);
        if ($ifd < 8 || $ifd > $length - 2) {
            return null;
        }
        $entries = self::uint16($tiff, $ifd, $little);
        for ($i = 0; $i < $entries; $i++) {
            $entry = $ifd + 2 + $i * 12;
            if ($entry + 12 > $length) {
                return null;
            }
            if (self::uint16($tiff, $entry, $little) !== self::EXIF_ORIENTATION) {
                continue;
            }
            $type = self::uint16($tiff, $entry + 2, $little);
            $count = self::uint32($tiff, $entry + 4, $little);
            $value = self::uint16($tiff, $entry + 8, $little);

            return $type === 3 && $count === 1 && $value >= 2 && $value <= 8 ? $value : null;
        }

        return null;
    }

    /** An APP1 segment with an Exif block that holds nothing but the orientation. */
    private static function orientationSegment(int $orientation): string
    {
        $payload = "Exif\0\0"
            . "MM\x00\x2A" . pack('N', 8)                                  // TIFF header (big endian), IFD0 at offset 8
            . pack('n', 1)                                                 // one entry
            . pack('nnNnn', self::EXIF_ORIENTATION, 3, 1, $orientation, 0) // Orientation, SHORT, 1 value
            . pack('N', 0);                                                // no further IFD

        return "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
    }

    private static function uint16(string $data, int $offset, bool $littleEndian): int
    {
        $a = ord($data[$offset]);
        $b = ord($data[$offset + 1]);

        return $littleEndian ? $a | ($b << 8) : ($a << 8) | $b;
    }

    private static function uint32(string $data, int $offset, bool $littleEndian): int
    {
        $high = self::uint16($data, $littleEndian ? $offset + 2 : $offset, $littleEndian);
        $low = self::uint16($data, $littleEndian ? $offset : $offset + 2, $littleEndian);

        return ($high << 16) | $low;
    }
}
