<?php
/**
 * Taxcloud_Magento2
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 */

namespace Taxcloud\Magento2\Test\Unit\Model\Cache;

use Magento\Framework\Cache\FrontendInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Taxcloud\Magento2\Model\Cache\ResultCache;
use Taxcloud\Magento2\Model\Config\TaxcloudConfig;
use Taxcloud\Magento2\Model\Gateway\CacheKeyBuilder;

/**
 * Covers the serialize-and-store response cache extracted from Model\Api:
 * reads are gated on caching being enabled, writes are skipped entirely when it
 * is disabled, and a cached rate never outlives the store's local day.
 */
#[AllowMockObjectsWithoutExpectations]
class ResultCacheTest extends TestCase
{
    private $cacheType;
    private $serializer;
    private $config;
    private $timezone;

    protected function setUp(): void
    {
        $this->cacheType = $this->createMock(FrontendInterface::class);
        $this->serializer = $this->createMock(SerializerInterface::class);
        $this->config = $this->createMock(TaxcloudConfig::class);
        $this->timezone = $this->createMock(TimezoneInterface::class);
        $this->timezone->method('getConfigTimezone')->willReturn('America/New_York');
    }

    private function cache(): ResultCache
    {
        return new ResultCache(
            $this->cacheType,
            $this->serializer,
            new CacheKeyBuilder(),
            $this->config,
            $this->timezone
        );
    }

    /**
     * Seconds from now until the next midnight in the store timezone the mock
     * reports — the ceiling a cached rate lifetime is held to.
     */
    private function secondsUntilStoreMidnight(): int
    {
        $now = new \DateTime('now', new \DateTimeZone('America/New_York'));
        return (clone $now)->modify('tomorrow midnight')->getTimestamp() - $now->getTimestamp();
    }

    public function testGetReturnsNullOnCacheMiss()
    {
        $this->cacheType->method('load')->willReturn(false);

        $this->assertNull($this->cache()->get('key'));
    }

    public function testGetReturnsUnserializedValueWhenEnabledAndPresent()
    {
        $this->cacheType->method('load')->willReturn('serialized');
        $this->serializer->method('unserialize')->with('serialized')->willReturn(['product' => []]);
        $this->config->method('getCacheLifetime')->willReturn(3600);

        $this->assertSame(['product' => []], $this->cache()->get('key'));
    }

    public function testGetReturnsNullWhenCachingDisabled()
    {
        $this->cacheType->method('load')->willReturn('serialized');
        $this->serializer->method('unserialize')->willReturn(['product' => []]);
        $this->config->method('getCacheLifetime')->willReturn(0);

        $this->assertNull($this->cache()->get('key'), 'lifetime 0 must not serve a cached value');
    }

    public function testSavePersistsSerializedValueWithConfiguredLifetime()
    {
        $this->config->method('getCacheLifetime')->willReturn(1800);
        $this->serializer->method('serialize')->with(['x' => 1])->willReturn('serialized-x');

        $this->cacheType->expects($this->once())
            ->method('save')
            ->with('serialized-x', 'key', ['taxcloud_rates'], 1800);

        $this->cache()->save('key', ['x' => 1], ['taxcloud_rates']);
    }

    /**
     * A 0 lifetime means "do not cache", but the cache frontend reads a 0 TTL as
     * "never expire". Writing anyway would leave entries that never age out and
     * that a later lifetime bump would start serving.
     */
    public function testSaveWritesNothingWhenCachingDisabled()
    {
        $this->config->method('getCacheLifetime')->willReturn(0);

        $this->cacheType->expects($this->never())->method('save');

        $this->cache()->save('key', ['x' => 1], ['taxcloud_rates']);
    }

    public function testSaveWritesNothingWhenLifetimeIsNegative()
    {
        $this->config->method('getCacheLifetime')->willReturn(-1);

        $this->cacheType->expects($this->never())->method('save');

        $this->cache()->save('key', ['x' => 1], ['taxcloud_rates']);
    }

    public function testSaveLookupWritesNothingWhenCachingDisabled()
    {
        $this->config->method('getCacheLifetime')->willReturn(0);

        $this->cacheType->expects($this->never())->method('save');

        $this->cache()->saveLookup(['cartItems' => []], ['product' => [], 'shipping' => 0], []);
    }

    public function testGetLookupKeysOnPayloadHash()
    {
        $params = ['cartItems' => [['ItemID' => 'sku']]];
        $expectedKey = (new CacheKeyBuilder())->forLookup($params);
        $this->config->method('getCacheLifetime')->willReturn(3600);
        $this->cacheType->method('load')->with($expectedKey)->willReturn('serialized');
        $this->serializer->method('unserialize')->willReturn(['lines' => [0 => 1.5], 'shipping' => 0.25]);

        $this->assertSame(
            ['product' => ['sequence-1' => 1.5], 'shipping' => 0.25],
            $this->cache()->getLookup($params, [0 => 'sequence-1'])
        );
    }

    /**
     * Wire load/save to an array and the serializer to JSON, so a save can be
     * read back through the real code.
     */
    private function useInMemoryBackend(): void
    {
        $store = [];
        $this->config->method('getCacheLifetime')->willReturn(3600);
        $this->cacheType->method('load')->willReturnCallback(static function ($key) use (&$store) {
            return $store[$key] ?? false;
        });
        $this->cacheType->method('save')->willReturnCallback(static function ($data, $key) use (&$store) {
            $store[$key] = $data;
            return true;
        });
        $this->serializer->method('serialize')->willReturnCallback('json_encode');
        $this->serializer->method('unserialize')->willReturnCallback(static function ($raw) {
            return json_decode($raw, true);
        });
    }

    public function testLookupRoundTripsUnderTheSameCodes()
    {
        $this->useInMemoryBackend();
        $params = ['cartItems' => [['ItemID' => 'a'], ['ItemID' => 'b']]];
        $result = ['product' => ['sequence-1' => 1.5, 'sequence-2' => 0.75], 'shipping' => 0.25];
        $map = [0 => 'sequence-1', 1 => 'sequence-2'];

        $cache = $this->cache();
        $cache->saveLookup($params, $result, $map);

        $this->assertSame($result, $cache->getLookup($params, $map));
    }

    /**
     * Ticket 66649. Magento's item codes restart with every request and are
     * not part of the payload, so the reader's codes can differ from the
     * writer's. Each line must keep the tax of its own position — not vanish
     * (shipping-only tax) and not take a neighbour's amount.
     */
    public function testLookupHitIsRebuiltUnderTheReadersCodes()
    {
        $this->useInMemoryBackend();
        $params = ['cartItems' => [['ItemID' => 'a'], ['ItemID' => 'b']]];

        $cache = $this->cache();
        $cache->saveLookup(
            $params,
            ['product' => ['sequence-2' => 1.5, 'sequence-3' => 0.75], 'shipping' => 0.25],
            [0 => 'sequence-2', 1 => 'sequence-3']
        );

        $this->assertSame(
            ['product' => ['sequence-1' => 1.5, 'sequence-2' => 0.75], 'shipping' => 0.25],
            $cache->getLookup($params, [0 => 'sequence-1', 1 => 'sequence-2'])
        );
    }

    /**
     * DEV-7579: a cached answer must give the collector the same rates the
     * live one did, each under the reader's code for its line position.
     */
    public function testLookupRatesRoundTripByLinePosition()
    {
        $this->useInMemoryBackend();
        $params = ['items' => [['lineItems' => [['itemId' => 'a'], ['itemId' => 'b']]]]];

        $cache = $this->cache();
        $cache->saveLookup(
            $params,
            [
                'product' => ['sequence-2' => 3.11, 'sequence-3' => 0.36],
                'shipping' => 0.58,
                'product_rate' => ['sequence-2' => 0.0725, 'sequence-3' => 0.06],
                'shipping_rate' => 0.0725,
            ],
            [0 => 'sequence-2', 1 => 'sequence-3']
        );

        $this->assertSame(
            [
                'product' => ['sequence-1' => 3.11, 'sequence-2' => 0.36],
                'shipping' => 0.58,
                'product_rate' => ['sequence-1' => 0.0725, 'sequence-2' => 0.06],
                'shipping_rate' => 0.0725,
            ],
            $cache->getLookup($params, [0 => 'sequence-1', 1 => 'sequence-2'])
        );
    }

    public function testLookupKeepsTheRatesItHasAndLeavesOutTheRest()
    {
        $this->useInMemoryBackend();
        $params = ['items' => [['lineItems' => [['itemId' => 'a'], ['itemId' => 'b']]]]];

        $cache = $this->cache();
        // Second line came back without a rate; shipping lines disagreed.
        $cache->saveLookup(
            $params,
            [
                'product' => ['x' => 3.11, 'y' => 1.25],
                'shipping' => 0.88,
                'product_rate' => ['x' => 0.0725],
                'shipping_rate' => null,
            ],
            [0 => 'x', 1 => 'y']
        );

        $this->assertSame(
            ['product' => ['p' => 3.11, 'q' => 1.25], 'shipping' => 0.88, 'product_rate' => ['p' => 0.0725]],
            $cache->getLookup($params, [0 => 'p', 1 => 'q'])
        );
    }

    /**
     * An entry with no rates (V1 SOAP, or written before rates were kept)
     * still serves its amounts; the collector works the percent out from them.
     */
    public function testLookupEntryWithoutRatesStillServesItsAmounts()
    {
        $this->config->method('getCacheLifetime')->willReturn(3600);
        $this->cacheType->method('load')->willReturn('serialized');
        $this->serializer->method('unserialize')->willReturn(['lines' => [0 => 1.5], 'shipping' => 0.25]);

        $this->assertSame(
            ['product' => ['sequence-1' => 1.5], 'shipping' => 0.25],
            $this->cache()->getLookup(['cartItems' => []], [0 => 'sequence-1'])
        );
    }

    /**
     * Unreadable rates are dropped one by one, never turning the entry into a
     * miss or a rate of zero.
     */
    public function testLookupIgnoresUnreadableRates()
    {
        $this->config->method('getCacheLifetime')->willReturn(3600);
        $this->cacheType->method('load')->willReturn('serialized');
        $this->serializer->method('unserialize')->willReturn([
            'lines' => [0 => 1.5, 1 => 0.7],
            'shipping' => 0.25,
            'rates' => [0 => 'x', 1 => 0.07],
            'shipping_rate' => 'x',
        ]);

        $this->assertSame(
            ['product' => ['a' => 1.5, 'b' => 0.7], 'shipping' => 0.25, 'product_rate' => ['b' => 0.07]],
            $this->cache()->getLookup(['cartItems' => []], [0 => 'a', 1 => 'b'])
        );
    }

    public function testLookupLineWithoutACachedAmountStaysAbsent()
    {
        $this->useInMemoryBackend();
        $params = ['cartItems' => [['ItemID' => 'a'], ['ItemID' => 'b']]];

        $cache = $this->cache();
        // The live result had no amount for the second line.
        $cache->saveLookup($params, ['product' => ['x' => 1.5], 'shipping' => 0], [0 => 'x', 1 => 'y']);

        $this->assertSame(
            ['product' => ['p' => 1.5], 'shipping' => 0],
            $cache->getLookup($params, [0 => 'p', 1 => 'q'])
        );
    }

    /**
     * @dataProvider unusableLookupEntryProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unusableLookupEntryProvider')]
    public function testLookupEntryThatCannotBeMappedIsAMiss($entry)
    {
        $this->config->method('getCacheLifetime')->willReturn(3600);
        $this->cacheType->method('load')->willReturn('serialized');
        $this->serializer->method('unserialize')->willReturn($entry);

        $this->assertNull($this->cache()->getLookup(['cartItems' => []], [0 => 'sequence-1']));
    }

    public static function unusableLookupEntryProvider(): array
    {
        return [
            'written before entries were positional' => [['product' => ['sequence-2' => 1.5], 'shipping' => 0.25]],
            'not an array' => ['garbage'],
            'lines is not an array' => [['lines' => 'x', 'shipping' => 0.25]],
            'no shipping amount' => [['lines' => [0 => 1.5]]],
            'shipping is not a number' => [['lines' => [0 => 1.5], 'shipping' => 'x']],
        ];
    }

    public function testSaveLookupPersistsUnderRatesTag()
    {
        $params = ['cartItems' => []];
        $expectedKey = (new CacheKeyBuilder())->forLookup($params);
        $this->config->method('getCacheLifetime')->willReturn(600);
        $this->serializer->method('serialize')->willReturn('blob');

        $this->cacheType->expects($this->once())
            ->method('save')
            ->with('blob', $expectedKey, ['taxcloud_rates'], 600);

        $this->cache()->saveLookup($params, ['product' => [], 'shipping' => 0], []);
    }

    /**
     * Rates change on a calendar-day boundary in the jurisdiction (rate updates,
     * sales-tax holidays) and the payload hash cannot see that, so the default
     * day-long lifetime must not let an entry straddle local midnight.
     */
    public function testSaveLookupCapsLifetimeAtTheStoresNextLocalMidnight()
    {
        $this->config->method('getCacheLifetime')->willReturn(86400);
        $this->serializer->method('serialize')->willReturn('blob');
        $expected = $this->secondsUntilStoreMidnight();

        $this->cacheType->expects($this->once())
            ->method('save')
            ->with(
                'blob',
                $this->anything(),
                ['taxcloud_rates'],
                $this->logicalAnd(
                    $this->greaterThanOrEqual($expected - 5),
                    $this->lessThanOrEqual($expected)
                )
            );

        $this->cache()->saveLookup(['cartItems' => []], ['product' => [], 'shipping' => 0], []);
    }

    public function testSaveLookupKeepsAShortConfiguredLifetime()
    {
        $this->config->method('getCacheLifetime')->willReturn(300);
        $this->serializer->method('serialize')->willReturn('blob');

        $this->cacheType->expects($this->once())
            ->method('save')
            ->with('blob', $this->anything(), ['taxcloud_rates'], 300);

        $this->cache()->saveLookup(['cartItems' => []], ['product' => [], 'shipping' => 0], []);
    }

    private const ADDRESS = [
        'Address1' => '100 Main St', 'Address2' => '', 'City' => 'Bronx',
        'State' => 'NY', 'Zip5' => '10451', 'Zip4' => '',
    ];
    private const VERIFIED = [
        'Address1' => '100 MAIN ST', 'Address2' => '', 'City' => 'BRONX',
        'State' => 'NY', 'Zip5' => '10451', 'Zip4' => '1234',
    ];

    /**
     * Back the cache frontend with an array and a JSON serializer, recording
     * every save into $saves as [key, tags, lifetime].
     */
    private function inMemoryBackend(array &$storage, array &$saves): void
    {
        $this->cacheType->method('load')->willReturnCallback(function ($key) use (&$storage) {
            return $storage[$key] ?? false;
        });
        $this->cacheType->method('save')->willReturnCallback(
            function ($data, $key, $tags, $lifetime) use (&$storage, &$saves) {
                $storage[$key] = $data;
                $saves[] = [$key, $tags, $lifetime];
                return true;
            }
        );
        $this->serializer->method('serialize')->willReturnCallback('json_encode');
        $this->serializer->method('unserialize')->willReturnCallback(static function ($raw) {
            return json_decode($raw, true);
        });
    }

    public function testVerificationMissReturnsNull()
    {
        $storage = $saves = [];
        $this->inMemoryBackend($storage, $saves);
        $this->config->method('getCacheLifetime')->willReturn(3600);

        $this->assertNull($this->cache()->getVerification('soap', 'api-1', self::ADDRESS, 1));
    }

    /**
     * A verified address keeps the full configured lifetime: it carries no
     * day boundary.
     */
    public function testVerifiedAddressIsStoredForTheFullLifetimeUnderTheAddressTag()
    {
        $storage = $saves = [];
        $this->inMemoryBackend($storage, $saves);
        $this->config->method('getCacheLifetime')->willReturn(86400);

        $this->cache()->saveVerification('soap', 'api-1', self::ADDRESS, self::VERIFIED, 1);

        $this->assertCount(1, $saves);
        $this->assertSame(
            (new CacheKeyBuilder())->forVerification('soap', 'api-1', self::ADDRESS, '1'),
            $saves[0][0]
        );
        $this->assertSame(['taxcloud_address'], $saves[0][1]);
        $this->assertSame(86400, $saves[0][2]);
        // A fresh instance (a later request) reads it back from the cache.
        $this->assertSame(self::VERIFIED, $this->cache()->getVerification('soap', 'api-1', self::ADDRESS, 1));
    }

    /**
     * A definitive failure survives into later requests as a known failure —
     * false, not a miss — for at most an hour.
     */
    public function testDefinitiveFailureIsStoredForAtMostAnHour()
    {
        $storage = $saves = [];
        $this->inMemoryBackend($storage, $saves);
        $this->config->method('getCacheLifetime')->willReturn(86400);

        $ttl = $this->cache()->saveVerificationFailure('rest', 'conn-1', self::ADDRESS, true, 1);

        $this->assertSame(ResultCache::VERIFY_FAILURE_MAX_TTL, $ttl);
        $this->assertCount(1, $saves);
        $this->assertSame(['taxcloud_address'], $saves[0][1]);
        $this->assertSame(3600, $saves[0][2]);
        $this->assertFalse($this->cache()->getVerification('rest', 'conn-1', self::ADDRESS, 1));
    }

    public function testDefinitiveFailureKeepsAShorterConfiguredLifetime()
    {
        $storage = $saves = [];
        $this->inMemoryBackend($storage, $saves);
        $this->config->method('getCacheLifetime')->willReturn(300);

        $this->assertSame(300, $this->cache()->saveVerificationFailure('soap', 'api-1', self::ADDRESS, true, 1));
        $this->assertSame(300, $saves[0][2]);
    }

    /**
     * A transient failure (timeout, server error) may not repeat on the next
     * request, so it is never written to the cache — but the current request
     * does not try again.
     */
    public function testTransientFailureIsHeldInMemoryOnly()
    {
        $storage = $saves = [];
        $this->inMemoryBackend($storage, $saves);
        $this->config->method('getCacheLifetime')->willReturn(86400);
        $cache = $this->cache();

        $this->assertSame(0, $cache->saveVerificationFailure('soap', 'api-1', self::ADDRESS, false, 1));

        $this->assertSame([], $saves);
        $this->assertFalse($cache->getVerification('soap', 'api-1', self::ADDRESS, 1));
        $this->assertNull($this->cache()->getVerification('soap', 'api-1', self::ADDRESS, 1));
    }

    /**
     * Within one request every outcome is reused even with Cache Lifetime 0,
     * and nothing is written to the cache.
     */
    public function testOutcomesAreReusedWithinTheRequestWhenCachingIsOff()
    {
        $this->config->method('getCacheLifetime')->willReturn(0);
        $this->cacheType->expects($this->never())->method('save');
        $this->cacheType->expects($this->never())->method('load');
        $cache = $this->cache();

        $cache->saveVerification('soap', 'api-1', self::ADDRESS, self::VERIFIED, 1);
        $this->assertSame(0, $cache->saveVerificationFailure('soap', 'api-1', ['Zip5' => '00000'] + self::ADDRESS, true, 1));

        $this->assertSame(self::VERIFIED, $cache->getVerification('soap', 'api-1', self::ADDRESS, 1));
        $this->assertFalse($cache->getVerification('soap', 'api-1', ['Zip5' => '00000'] + self::ADDRESS, 1));
    }

    public function testRememberedOutcomeIsServedWithoutReadingTheCache()
    {
        $this->config->method('getCacheLifetime')->willReturn(3600);
        $this->serializer->method('serialize')->willReturn('blob');
        $this->cacheType->expects($this->never())->method('load');
        $cache = $this->cache();

        $cache->saveVerification('soap', 'api-1', self::ADDRESS, self::VERIFIED, 1);

        $this->assertSame(self::VERIFIED, $cache->getVerification('soap', 'api-1', self::ADDRESS, 1));
    }

    /**
     * Every outcome is per store: a failure remembered for one store is not
     * served to another, whose account or settings may differ.
     */
    public function testOutcomesAreKeptPerStore()
    {
        $this->config->method('getCacheLifetime')->willReturn(0);
        $cache = $this->cache();

        $cache->saveVerificationFailure('soap', 'api-1', self::ADDRESS, true, 1);

        $this->assertNull($cache->getVerification('soap', 'api-1', self::ADDRESS, 2));
    }

    public function testStoreObjectAndStoreIdShareOneEntry()
    {
        $this->config->method('getCacheLifetime')->willReturn(0);
        $store = $this->createMock(\Magento\Store\Api\Data\StoreInterface::class);
        $store->method('getId')->willReturn(3);
        $cache = $this->cache();

        $cache->saveVerification('rest', 'conn-1', self::ADDRESS, self::VERIFIED, $store);

        $this->assertSame(self::VERIFIED, $cache->getVerification('rest', 'conn-1', self::ADDRESS, '3'));
    }

    /**
     * Long-running processes (cron, queue consumers) keep one instance: the
     * in-memory list is capped and drops its oldest entry first.
     */
    public function testInMemoryOutcomesAreCappedOldestFirst()
    {
        $this->config->method('getCacheLifetime')->willReturn(0);
        $cache = $this->cache();
        $address = static function (int $i): array {
            return ['Address1' => $i . ' Main St'] + self::ADDRESS;
        };

        for ($i = 0; $i <= ResultCache::VERIFY_MEMO_LIMIT; $i++) {
            $cache->saveVerificationFailure('soap', 'api-1', $address($i), false, 1);
        }

        $this->assertNull($cache->getVerification('soap', 'api-1', $address(0), 1), 'oldest entry dropped');
        $this->assertFalse($cache->getVerification('soap', 'api-1', $address(1), 1));
        $this->assertFalse($cache->getVerification('soap', 'api-1', $address(ResultCache::VERIFY_MEMO_LIMIT), 1));
    }

    /**
     * A later success for the same address replaces a remembered transient
     * failure.
     */
    public function testSuccessReplacesARememberedFailure()
    {
        $this->config->method('getCacheLifetime')->willReturn(0);
        $cache = $this->cache();

        $cache->saveVerificationFailure('soap', 'api-1', self::ADDRESS, false, 1);
        $cache->saveVerification('soap', 'api-1', self::ADDRESS, self::VERIFIED, 1);

        $this->assertSame(self::VERIFIED, $cache->getVerification('soap', 'api-1', self::ADDRESS, 1));
    }

    public function testGetLookupLifetimeIsZeroWhenCachingDisabled()
    {
        $this->config->method('getCacheLifetime')->willReturn(0);

        $this->assertSame(0, $this->cache()->getLookupLifetime());
    }

    /**
     * An unusable timezone setting must not break caching — it falls back to UTC
     * rather than throwing out of a tax lookup.
     */
    public function testUnparseableStoreTimezoneFallsBackToUtcBoundary()
    {
        $timezone = $this->createMock(TimezoneInterface::class);
        $timezone->method('getConfigTimezone')->willReturn('Not/AZone');
        $cache = new ResultCache(
            $this->cacheType,
            $this->serializer,
            new CacheKeyBuilder(),
            $this->config,
            $timezone
        );
        $this->config->method('getCacheLifetime')->willReturn(86400);

        $now = new \DateTime('now', new \DateTimeZone('UTC'));
        $expected = (clone $now)->modify('tomorrow midnight')->getTimestamp() - $now->getTimestamp();

        $this->assertEqualsWithDelta($expected, $cache->getLookupLifetime(), 5);
    }

    /**
     * An in-memory cache frontend and a JSON serializer, with Cache Lifetime
     * $lifetime. Returns the storage array by reference.
     *
     * @return array
     */
    private function &wireInMemoryCache(int $lifetime): array
    {
        $storage = [];
        $this->config->method('getCacheLifetime')->willReturn($lifetime);
        $this->cacheType->method('load')->willReturnCallback(function ($key) use (&$storage) {
            return $storage[$key]['data'] ?? false;
        });
        $this->cacheType->method('save')->willReturnCallback(
            function ($data, $key, $tags = [], $ttl = null) use (&$storage) {
                $storage[$key] = ['data' => $data, 'tags' => $tags, 'ttl' => $ttl];
                return true;
            }
        );
        $this->serializer->method('serialize')->willReturnCallback(fn($v) => json_encode($v));
        $this->serializer->method('unserialize')->willReturnCallback(fn($v) => json_decode($v, true));

        return $storage;
    }

    public function testALookupIsTheLatestForItsCartOnlyOnceMarked()
    {
        $this->wireInMemoryCache(3600);
        $cache = $this->cache();
        $params = ['apiLoginID' => 'acct', 'cartID' => '42', 'destination' => ['Zip5' => '10001']];

        $this->assertFalse($cache->isLatestLookup($params), 'no record means TaxCloud may hold another lookup');

        $cache->markLatestLookup($params);

        $this->assertTrue($cache->isLatestLookup($params));
    }

    public function testMarkingAnotherLookupOfTheSameCartSupersedesTheFirst()
    {
        $this->wireInMemoryCache(3600);
        $cache = $this->cache();
        $zip5 = ['apiLoginID' => 'acct', 'cartID' => '42', 'destination' => ['Zip5' => '10001']];
        $zip9 = ['apiLoginID' => 'acct', 'cartID' => '42', 'destination' => ['Zip5' => '10001', 'Zip4' => '2345']];
        $otherCart = ['apiLoginID' => 'acct', 'cartID' => '43', 'destination' => ['Zip5' => '10001']];

        $cache->markLatestLookup($zip9);
        $cache->markLatestLookup($zip5);
        $cache->markLatestLookup($otherCart);

        $this->assertFalse($cache->isLatestLookup($zip9));
        $this->assertTrue($cache->isLatestLookup($zip5));
        $this->assertTrue($cache->isLatestLookup($otherCart), 'carts are tracked independently');
    }

    public function testTheLatestLookupRecordIsKeptPerAccount()
    {
        $this->wireInMemoryCache(3600);
        $cache = $this->cache();

        $cache->markLatestLookup(['apiLoginID' => 'acct-1', 'cartID' => '42', 'x' => 1]);

        $this->assertFalse($cache->isLatestLookup(['apiLoginID' => 'acct-2', 'cartID' => '42', 'x' => 1]));
    }

    public function testTheLatestLookupRecordLivesAsLongAsTheLookupEntry()
    {
        $storage = &$this->wireInMemoryCache(3600);
        $params = ['apiLoginID' => 'acct', 'cartID' => '42'];

        $this->cache()->markLatestLookup($params);

        $entry = $storage[(new CacheKeyBuilder())->forCartLookup('acct', '42')] ?? null;
        $this->assertNotNull($entry);
        $this->assertSame(['taxcloud_rates'], $entry['tags']);
        $this->assertEqualsWithDelta(min(3600, $this->secondsUntilStoreMidnight()), $entry['ttl'], 2);
    }

    public function testNothingIsRecordedWhenCachingIsOff()
    {
        $this->config->method('getCacheLifetime')->willReturn(0);
        $this->cacheType->expects($this->never())->method('save');

        $this->cache()->markLatestLookup(['apiLoginID' => 'acct', 'cartID' => '42']);
    }

    public function testParamsWithoutACartIdCannotBeComparedAndCountAsTheLatest()
    {
        $this->wireInMemoryCache(3600);

        $this->assertTrue($this->cache()->isLatestLookup(['apiLoginID' => 'acct']));
    }
}
