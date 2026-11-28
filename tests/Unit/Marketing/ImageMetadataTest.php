<?php

declare(strict_types=1);

namespace Nebrix\Tests\Unit\Marketing;

use Nebrix\Marketing\ImageMetadata;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * Metadata removal without GD. The fixtures in tests/Fixtures/Marketing
 * were made with Pillow: each "*-clean" image and the same image with
 * metadata spliced in – Exif (camera, artist, software, GPS position,
 * orientation), XMP, IPTC (APP13), comments, an MPF index, data appended
 * after the end of the image, PNG tEXt/zTXt/iTXt/eXIf chunks before and
 * after the image data. Removing the metadata must give back the clean
 * image byte for byte (plus the minimal orientation segment).
 */
final class ImageMetadataTest extends TestCase
{
    /** APP1 with an Exif block holding only Orientation = 6 (big endian). */
    private const ORIENTATION_6 = 'ffe100224578696600004d4d002a00000008000101120003000000010006000000000000';

    /** End of the JFIF APP0 segment in the JPEG fixtures. */
    private const APP0_END = 20;

    /** Texts that only occur in the metadata of the fixtures. */
    private const SECRETS = ['Mustermann', 'secret', 'Photoshop 3.0', 'http://ns.adobe.com/xap', "MPF\0", 'ExampleCam'];

    private static function fixture(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/Marketing/' . $name);
    }

    public function testJpegLosesExifGpsXmpIptcCommentsAndAppendedPicturesButKeepsTheImage(): void
    {
        $original = self::fixture('photo-metadata.jpg');
        $clean = self::fixture('photo-clean.jpg');
        foreach (self::SECRETS as $secret) {
            self::assertStringContainsString($secret, $original, 'The fixture carries the metadata.');
        }
        self::assertNotFalse(getimagesizefromstring($original));

        $stripped = ImageMetadata::strip($original, IMAGETYPE_JPEG);

        // The clean image (JFIF, ICC profile, tables, frame, scan, compressed data) plus only the orientation.
        self::assertSame(bin2hex(substr($clean, 0, self::APP0_END)) . self::ORIENTATION_6 . bin2hex(substr($clean, self::APP0_END)), bin2hex($stripped));
        foreach (self::SECRETS as $secret) {
            self::assertStringNotContainsString($secret, $stripped);
        }
        self::assertStringContainsString("ICC_PROFILE\0", $stripped, 'The colour profile is image data, not metadata.');
        self::assertStringEndsWith("\xFF\xD9", $stripped, 'Nothing after the end of the image.');
        $size = getimagesizefromstring($stripped);
        self::assertNotFalse($size);
        self::assertSame([16, 12, IMAGETYPE_JPEG], [$size[0], $size[1], $size[2]]);

        if (function_exists('exif_read_data')) {
            $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($stripped));
            self::assertIsArray($exif);
            self::assertSame(6, $exif['Orientation'] ?? null);
            foreach (['GPSLatitude', 'GPSLongitude', 'GPS_IFD_Pointer', 'Artist', 'Make', 'Model', 'Software', 'COMMENT'] as $key) {
                self::assertArrayNotHasKey($key, $exif);
            }
        }
        $this->assertSamePixels($original, $stripped);
        self::assertSame($stripped, ImageMetadata::strip($stripped, IMAGETYPE_JPEG), 'Idempotent.');
    }

    public function testProgressiveJpegKeepsEveryScan(): void
    {
        $original = self::fixture('progressive-metadata.jpg');
        $stripped = ImageMetadata::strip($original, IMAGETYPE_JPEG);

        self::assertSame(bin2hex(self::fixture('progressive-clean.jpg')), bin2hex($stripped), 'Comments and IPTC between the scans are removed, all scans kept.');
        self::assertGreaterThan(2, substr_count($stripped, "\xFF\xDA"));
        foreach (self::SECRETS as $secret) {
            self::assertStringNotContainsString($secret, $stripped);
        }
        $this->assertSamePixels($original, $stripped);
    }

    public function testPngLosesTextAndExifChunksAndKeepsTheOtherChunksWithTheirCrc(): void
    {
        $original = self::fixture('graphic-metadata.png');
        foreach (['tEXt', 'zTXt', 'iTXt', 'eXIf', 'Mustermann'] as $marker) {
            self::assertStringContainsString($marker, $original);
        }
        $stripped = ImageMetadata::strip($original, IMAGETYPE_PNG);

        self::assertSame(bin2hex(self::fixture('graphic-clean.png')), bin2hex($stripped));
        $chunks = [];
        for ($pos = 8; $pos < strlen($stripped);) {
            $length = (int) unpack('N', substr($stripped, $pos, 4))[1];
            $type = substr($stripped, $pos + 4, 4);
            self::assertSame(crc32($type . substr($stripped, $pos + 8, $length)), (int) unpack('N', substr($stripped, $pos + 8 + $length, 4))[1], $type . ' keeps a valid CRC.');
            $chunks[] = $type;
            $pos += 12 + $length;
        }
        self::assertSame(['IHDR', 'pHYs', 'IDAT', 'IEND'], $chunks, 'Physical size and image data stay; nothing after IEND.');
        self::assertNotFalse(getimagesizefromstring($stripped));
        $this->assertSamePixels($original, $stripped);
    }

    public function testImagesWithoutMetadataStayByteIdentical(): void
    {
        foreach (['photo-clean.jpg' => IMAGETYPE_JPEG, 'progressive-clean.jpg' => IMAGETYPE_JPEG, 'graphic-clean.png' => IMAGETYPE_PNG] as $name => $type) {
            $image = self::fixture($name);
            self::assertSame($image, ImageMetadata::strip($image, $type), $name);
        }
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true);
        self::assertSame($png, ImageMetadata::strip($png, IMAGETYPE_PNG));
    }

    public function testOnlyARealOrientationIsKept(): void
    {
        $clean = self::fixture('photo-clean.jpg');
        $withExif = static function (string $tiff) use ($clean): string {
            $payload = "Exif\0\0" . $tiff;

            return substr($clean, 0, self::APP0_END) . "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($clean, self::APP0_END);
        };
        // Little-endian Exif with the make and orientation 3 (upside down) → kept, written big endian.
        $littleEndian = 'II*' . "\0" . pack('V', 8) . pack('v', 2) . pack('vvV', 0x010F, 2, 4) . "Zq9\0" . pack('vvVvv', 0x0112, 3, 1, 3, 0) . pack('V', 0);
        $stripped = ImageMetadata::strip($withExif($littleEndian), IMAGETYPE_JPEG);
        self::assertSame(bin2hex(substr($clean, 0, self::APP0_END)) . str_replace('00010006', '00010003', self::ORIENTATION_6) . bin2hex(substr($clean, self::APP0_END)), bin2hex($stripped));
        self::assertStringNotContainsString('Zq9', $stripped);

        // Orientation 1 (normal), an out-of-range value, a broken IFD offset: no Exif at all.
        foreach ([1, 9] as $value) {
            $tiff = 'MM' . "\0*" . pack('N', 8) . pack('n', 1) . pack('nnNnn', 0x0112, 3, 1, $value, 0) . pack('N', 0);
            self::assertSame($clean, ImageMetadata::strip($withExif($tiff), IMAGETYPE_JPEG));
        }
        self::assertSame($clean, ImageMetadata::strip($withExif('MM' . "\0*" . pack('N', 4000)), IMAGETYPE_JPEG));
        self::assertSame($clean, ImageMetadata::strip($withExif('II*' . "\0" . pack('V', 8) . pack('v', 500)), IMAGETYPE_JPEG), 'Entry count beyond the block.');
    }

    public function testMalformedImagesAreRejected(): void
    {
        $jpeg = self::fixture('photo-clean.jpg');
        $png = self::fixture('graphic-clean.png');
        $cases = [
            'JPEG cut off in the image data' => [substr($jpeg, 0, -40), IMAGETYPE_JPEG],
            'JPEG segment longer than the file' => [substr($jpeg, 0, self::APP0_END) . "\xFF\xE1\xFF\xF0Exif", IMAGETYPE_JPEG],
            'JPEG garbage between segments' => [substr($jpeg, 0, self::APP0_END) . 'xx' . substr($jpeg, self::APP0_END), IMAGETYPE_JPEG],
            'no JPEG' => [$png, IMAGETYPE_JPEG],
            'PNG without IEND' => [substr($png, 0, -12), IMAGETYPE_PNG],
            'PNG chunk longer than the file' => [substr($png, 0, 33) . "\x7F\xFF\xFF\xFFIDAT" . substr($png, 41), IMAGETYPE_PNG],
            'PNG chunk with an invalid type' => [substr($png, 0, 37) . "ID\0T" . substr($png, 41), IMAGETYPE_PNG],
            'PNG not starting with IHDR' => [substr($png, 0, 12) . 'IDAT' . substr($png, 16), IMAGETYPE_PNG],
            'GIF' => ["GIF89a\x01\x00\x01\x00", IMAGETYPE_GIF],
        ];
        foreach ($cases as $label => [$data, $type]) {
            try {
                ImageMetadata::strip($data, $type);
                self::fail('Accepted: ' . $label);
            } catch (UnexpectedValueException) {
                self::addToAssertionCount(1);
            }
        }
    }

    /** Compares the decoded pixels where GD is available (not on every test image). */
    private function assertSamePixels(string $expected, string $actual): void
    {
        if (!function_exists('imagecreatefromstring')) {
            return;
        }
        $a = imagecreatefromstring($expected);
        $b = imagecreatefromstring($actual);
        self::assertNotFalse($a);
        self::assertNotFalse($b);
        self::assertSame([imagesx($a), imagesy($a)], [imagesx($b), imagesy($b)]);
        for ($x = 0; $x < imagesx($a); $x++) {
            for ($y = 0; $y < imagesy($a); $y++) {
                self::assertSame(imagecolorat($a, $x, $y), imagecolorat($b, $x, $y));
            }
        }
    }
}
