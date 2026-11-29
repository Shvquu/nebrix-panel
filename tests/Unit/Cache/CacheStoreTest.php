<?php

declare(strict_types=1);

namespace Nebrix\Tests\Unit\Cache;

use Nebrix\Cache\DatabaseCacheStore;
use Nebrix\Cache\NullCacheStore;
use PHPUnit\Framework\TestCase;

/**
 * Encoding of the public-data cache: arrays only, no objects restored,
 * damaged payloads count as missing.
 */
final class CacheStoreTest extends TestCase
{
    public function testPayloadRoundTripAndCompression(): void
    {
        $value = ['products' => array_fill(0, 50, ['name' => 'vServer S', 'price_gross' => 356, 'promo' => null, 'cycles' => [['cycle' => 'monthly']]])];
        $payload = DatabaseCacheStore::encode($value);
        self::assertSame($value, DatabaseCacheStore::decode($payload));
        self::assertLessThan(strlen(serialize($value)) / 5, strlen($payload));
    }

    public function testObjectsAreNeverRestoredAndGarbageIsMissing(): void
    {
        $payload = (string) gzcompress(serialize(['x' => new \ArrayObject([1])]), 1);
        $decoded = DatabaseCacheStore::decode($payload);
        self::assertIsArray($decoded);
        self::assertInstanceOf(\__PHP_Incomplete_Class::class, $decoded['x']);

        self::assertNull(DatabaseCacheStore::decode('not compressed'));
        self::assertNull(DatabaseCacheStore::decode((string) gzcompress('s:3:"abc";')), 'Only arrays.');
        self::assertNull((new NullCacheStore())->get('any'));
    }
}
