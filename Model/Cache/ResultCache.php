<?php
/**
 * Taxcloud_Magento2
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/osl-3.0.php
 *
 * @package    Taxcloud_Magento2
 * @author     TaxCloud <service@taxcloud.net>
 * @copyright  2021 The Federal Tax Authority, LLC d/b/a TaxCloud
 * @license    http://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 */

namespace Taxcloud\Magento2\Model\Cache;

use Magento\Framework\Cache\FrontendInterface;
use Magento\Framework\Serialize\SerializerInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Taxcloud\Magento2\Model\Api;
use Taxcloud\Magento2\Model\Config\TaxcloudConfig;
use Taxcloud\Magento2\Model\Gateway\CacheKeyBuilder;
use Taxcloud\Magento2\Model\LineTax\LineRate;

/**
 * Serialize-and-store cache for TaxCloud response payloads (Lookup rates and
 * address verification outcomes).
 *
 * Caching is off entirely when the configured lifetime is <= 0: reads never
 * serve a hit and writes are skipped, so a disabled cache leaves nothing behind
 * for a later lifetime change to start serving.
 *
 * Rate lifetimes are additionally capped at the store's next local midnight.
 * The Lookup key is a hash of the request payload, so payload-driven changes
 * (TIC, exemption, address) invalidate on their own, but a rate change or a
 * sales-tax-holiday boundary does not — both take effect on a calendar-day
 * boundary in the jurisdiction, so a cached rate must never outlive one.
 * Verified addresses carry no such boundary and keep the configured lifetime;
 * failed verifications are cached for a shorter time, see
 * {@see getVerification()}.
 *
 * Lookup entries hold tax, and TaxCloud's rate where it gave one, per request
 * line position, and are rebuilt under the caller's item codes on read; see
 * {@see getLookup()}.
 *
 * Callers supply the cache key (see
 * {@see \Taxcloud\Magento2\Model\Gateway\CacheKeyBuilder}) and the tags.
 */
class ResultCache
{
    /**
     * Keys of a cached Lookup entry: tax per request line index, and the
     * shipping tax.
     */
    private const LOOKUP_LINES = 'lines';
    private const LOOKUP_SHIPPING = 'shipping';

    /**
     * Optional keys of a cached Lookup entry: TaxCloud's rate per request line
     * index, and on shipping. Absent from entries written without rates.
     */
    private const LOOKUP_RATES = 'rates';
    private const LOOKUP_SHIPPING_RATE = 'shipping_rate';

    /**
     * Longest time, in seconds, a definitive verification failure is cached.
     */
    public const VERIFY_FAILURE_MAX_TTL = 3600;

    /**
     * Most verification outcomes held in memory at once.
     */
    public const VERIFY_MEMO_LIMIT = 50;

    /**
     * Cache tag for address verification entries.
     */
    private const TAG_ADDRESS = 'taxcloud_address';

    /**
     * Key marking a cached entry as a verification failure. Failures need a
     * non-empty value: {@see get()} reads an empty one as a miss.
     */
    private const VERIFY_FAILURE_MARKER = 'taxcloud_unverifiable';

    /**
     * Verification outcomes seen in this request: cache key => verified
     * address, or false for a failure.
     *
     * @var array<string, array|false>
     */
    private $verificationMemo = [];

    /**
     * @var FrontendInterface
     */
    private $cacheType;

    /**
     * @var SerializerInterface
     */
    private $serializer;

    /**
     * @var CacheKeyBuilder
     */
    private $cacheKeyBuilder;

    /**
     * @var TaxcloudConfig
     */
    private $config;

    /**
     * @var TimezoneInterface
     */
    private $timezone;

    /**
     * @param FrontendInterface   $cacheType Bound to the TaxCloud cache type in di.xml
     * @param SerializerInterface $serializer
     * @param CacheKeyBuilder     $cacheKeyBuilder
     * @param TaxcloudConfig      $config
     * @param TimezoneInterface   $timezone  Resolves the store's local day boundary
     */
    public function __construct(
        FrontendInterface $cacheType,
        SerializerInterface $serializer,
        CacheKeyBuilder $cacheKeyBuilder,
        TaxcloudConfig $config,
        TimezoneInterface $timezone
    ) {
        $this->cacheType = $cacheType;
        $this->serializer = $serializer;
        $this->cacheKeyBuilder = $cacheKeyBuilder;
        $this->config = $config;
        $this->timezone = $timezone;
    }

    /**
     * Cached Lookup (tax rate) result for a request payload, or null.
     *
     * Entries are stored by request line position, not by Magento's item code
     * (`sequence-N`): the code comes from a counter that restarts with every
     * request and is not part of the payload, so the same cart can reach a
     * lookup under different codes. The result is rebuilt here under the codes
     * the CALLER uses, which is what the tax collector reads it by.
     *
     * An entry without the positional shape — one written before entries were
     * positional, or anything unreadable — is a miss: the lookup runs live and
     * its result replaces the entry.
     *
     * Rates are optional. An entry written without them (V1 SOAP, which has
     * none, or one written before rates were kept) still serves its amounts,
     * and the tax collector works each percent out from the amount, as it does
     * for every V1 lookup. Such an entry expires by the store's next local
     * midnight at the latest, so treating it as a miss would only buy an
     * extra lookup per cart for at most a day.
     *
     * @param array $params Lookup request params (post-observer)
     * @param array $indexedItems Request line index => item code, for this request
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store Store whose cache lifetime applies
     * @return array|null ['product' => [code => tax], 'shipping' => tax], plus
     *                    'product_rate' => [code => rate] and 'shipping_rate'
     *                    for the rates the entry holds
     */
    public function getLookup(array $params, array $indexedItems, $store = null)
    {
        $entry = $this->get($this->cacheKeyBuilder->forLookup($params), $store);
        if (!is_array($entry)
            || !isset($entry[self::LOOKUP_LINES], $entry[self::LOOKUP_SHIPPING])
            || !is_array($entry[self::LOOKUP_LINES])
            || !is_numeric($entry[self::LOOKUP_SHIPPING])
        ) {
            return null;
        }

        $storedRates = isset($entry[self::LOOKUP_RATES]) && is_array($entry[self::LOOKUP_RATES])
            ? $entry[self::LOOKUP_RATES]
            : [];

        $product = [];
        $rates = [];
        foreach ($indexedItems as $index => $code) {
            if (array_key_exists($index, $entry[self::LOOKUP_LINES])) {
                $product[$code] = $entry[self::LOOKUP_LINES][$index];
                $rate = LineRate::read($storedRates[$index] ?? null);
                if ($rate !== null) {
                    $rates[$code] = $rate;
                }
            }
        }

        $result = [
            Api::ITEM_TYPE_PRODUCT => $product,
            Api::ITEM_TYPE_SHIPPING => $entry[self::LOOKUP_SHIPPING],
        ];
        if ($rates !== []) {
            $result[Api::RATE_PRODUCT] = $rates;
        }
        $shippingRate = LineRate::read($entry[self::LOOKUP_SHIPPING_RATE] ?? null);
        if ($shippingRate !== null) {
            $result[Api::RATE_SHIPPING] = $shippingRate;
        }

        return $result;
    }

    /**
     * Persist a Lookup result keyed on its request payload, by line position,
     * with any rates it carries.
     *
     * @param array $params
     * @param array $result ['product' => [code => tax], 'shipping' => tax], and
     *                      optionally 'product_rate' and 'shipping_rate'
     * @param array $indexedItems Request line index => item code, as the result was built
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store
     * @return void
     */
    public function saveLookup(array $params, array $result, array $indexedItems, $store = null)
    {
        $productTax = $result[Api::ITEM_TYPE_PRODUCT] ?? [];
        $productRates = $result[Api::RATE_PRODUCT] ?? [];
        $lines = [];
        $rates = [];
        foreach ($indexedItems as $index => $code) {
            if (array_key_exists($code, $productTax)) {
                $lines[$index] = $productTax[$code];
                $rate = LineRate::read($productRates[$code] ?? null);
                if ($rate !== null) {
                    $rates[$index] = $rate;
                }
            }
        }

        $this->save(
            $this->cacheKeyBuilder->forLookup($params),
            [
                self::LOOKUP_LINES => $lines,
                self::LOOKUP_SHIPPING => $result[Api::ITEM_TYPE_SHIPPING] ?? 0,
                self::LOOKUP_RATES => $rates,
                self::LOOKUP_SHIPPING_RATE => LineRate::read($result[Api::RATE_SHIPPING] ?? null),
            ],
            ['taxcloud_rates'],
            $store,
            $this->getLookupLifetime($store)
        );
    }

    /**
     * Whether a V1 Lookup request is the latest one TaxCloud received for
     * its cart.
     *
     * A V1 capture (AuthorizedWithCapture) names only the cart, and TaxCloud
     * files the latest Lookup it received for that cart. A cached answer is
     * only safe to apply when it IS that Lookup: if a different Lookup for the
     * same cart went out live since (an estimate at the ZIP5, an unverified
     * address), applying the cached answer would charge one tax and file
     * another. The record is written by {@see markLatestLookup()} after every
     * live Lookup.
     *
     * No record (never written, expired, cache flushed) counts as not the
     * latest, so the next pricing goes live and writes one. Params without a
     * cart ID cannot be compared and count as the latest.
     *
     * @param array $params V1 Lookup params (post-observer)
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store
     * @return bool
     */
    public function isLatestLookup(array $params, $store = null): bool
    {
        $markerKey = $this->cartLookupKey($params);
        if ($markerKey === null) {
            return true;
        }

        return $this->get($markerKey, $store) === $this->cacheKeyBuilder->forLookup($params);
    }

    /**
     * Record a V1 Lookup that was just sent live as the latest one TaxCloud
     * holds for its cart. Kept as long as the Lookup's own cached answer.
     *
     * @param array $params V1 Lookup params as sent
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store
     * @return void
     */
    public function markLatestLookup(array $params, $store = null)
    {
        $markerKey = $this->cartLookupKey($params);
        if ($markerKey === null) {
            return;
        }

        $this->save(
            $markerKey,
            $this->cacheKeyBuilder->forLookup($params),
            ['taxcloud_rates'],
            $store,
            $this->getLookupLifetime($store)
        );
    }

    /**
     * @param array $params
     * @return string|null
     */
    private function cartLookupKey(array $params)
    {
        $cartId = (string) ($params['cartID'] ?? '');
        if ($cartId === '') {
            return null;
        }

        return $this->cacheKeyBuilder->forCartLookup((string) ($params['apiLoginID'] ?? ''), $cartId);
    }

    /**
     * Cached outcome of an address verification.
     *
     * Successes and failures are both remembered, so an address TaxCloud
     * cannot verify is not sent again on every totals pass of a checkout:
     *  - every outcome is held in memory for the rest of the request, even
     *    when Cache Lifetime is 0 or the TaxCloud cache type is disabled;
     *  - a success is also stored in the cache for the Cache Lifetime;
     *  - a definitive failure (TaxCloud answered that the address cannot be
     *    verified) is stored for the Cache Lifetime, at most
     *    {@see VERIFY_FAILURE_MAX_TTL} seconds;
     *  - a transient failure (no answer, timeout, server or credential error)
     *    is held in memory only, so the next request tries again.
     *
     * The key is built from the address as entered, the store, the transport
     * and the TaxCloud account; see {@see CacheKeyBuilder::forVerification()}.
     *
     * @param string $transport `soap` or `rest` (see ApiType)
     * @param string $account   TaxCloud API login ID (SOAP) or connection ID (REST)
     * @param array  $address   v1-shaped address as entered
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store
     * @return array|false|null The verified address, false for a remembered
     *                          failure, or null when nothing is remembered
     */
    public function getVerification(string $transport, string $account, array $address, $store = null)
    {
        $key = $this->verificationKey($transport, $account, $address, $store);
        if (array_key_exists($key, $this->verificationMemo)) {
            return $this->verificationMemo[$key];
        }

        $entry = $this->get($key, $store);
        if (!is_array($entry)) {
            return null;
        }
        $outcome = empty($entry[self::VERIFY_FAILURE_MARKER]) ? $entry : false;
        $this->remember($key, $outcome);

        return $outcome;
    }

    /**
     * Remember a successful verification: in memory for the request and in
     * the cache for the Cache Lifetime.
     *
     * @param string $transport
     * @param string $account
     * @param array  $address  v1-shaped address as entered (the key, not the result)
     * @param array  $verified The verified address
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store
     * @return void
     */
    public function saveVerification(string $transport, string $account, array $address, array $verified, $store = null)
    {
        $key = $this->verificationKey($transport, $account, $address, $store);
        $this->remember($key, $verified);
        $this->save($key, $verified, [self::TAG_ADDRESS], $store);
    }

    /**
     * Remember a failed verification.
     *
     * Always held in memory for the rest of the request. A definitive failure
     * is also stored in the cache for the Cache Lifetime, capped at
     * {@see VERIFY_FAILURE_MAX_TTL} seconds; a transient one is not.
     *
     * @param string $transport
     * @param string $account
     * @param array  $address    v1-shaped address as entered
     * @param bool   $definitive TaxCloud answered that the address cannot be verified
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store
     * @return int Seconds the failure is stored in the cache; 0 when held in memory only
     */
    public function saveVerificationFailure(
        string $transport,
        string $account,
        array $address,
        bool $definitive,
        $store = null
    ): int {
        $key = $this->verificationKey($transport, $account, $address, $store);
        $this->remember($key, false);
        if (!$definitive) {
            return 0;
        }

        $lifetime = min($this->config->getCacheLifetime($store), self::VERIFY_FAILURE_MAX_TTL);
        if ($lifetime <= 0) {
            return 0;
        }
        $this->save($key, [self::VERIFY_FAILURE_MARKER => true], [self::TAG_ADDRESS], $store, $lifetime);

        return $lifetime;
    }

    /**
     * @param string $transport
     * @param string $account
     * @param array  $address
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store
     * @return string
     */
    private function verificationKey(string $transport, string $account, array $address, $store)
    {
        $storeId = $store instanceof StoreInterface ? $store->getId() : $store;

        return $this->cacheKeyBuilder->forVerification(
            $transport,
            $account,
            $address,
            $storeId === null ? '' : (string) $storeId
        );
    }

    /**
     * Hold a verification outcome in memory for the rest of the request,
     * dropping the oldest entry once {@see VERIFY_MEMO_LIMIT} is reached (cron
     * and queue consumers keep this instance alive for a long time).
     *
     * @param string      $key
     * @param array|false $outcome
     * @return void
     */
    private function remember(string $key, $outcome)
    {
        unset($this->verificationMemo[$key]);
        if (count($this->verificationMemo) >= self::VERIFY_MEMO_LIMIT) {
            array_shift($this->verificationMemo);
        }
        $this->verificationMemo[$key] = $outcome;
    }

    /**
     * Return the cached, unserialized value for a key, or null when the cache
     * is empty or caching is disabled (lifetime <= 0).
     *
     * @param string $cacheKey
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store
     * @return mixed|null
     */
    public function get($cacheKey, $store = null)
    {
        if ($this->config->getCacheLifetime($store) <= 0) {
            return null;
        }
        $raw = $this->cacheType->load($cacheKey);
        if (!$raw) {
            return null;
        }
        $value = $this->serializer->unserialize($raw);

        return $value ?: null;
    }

    /**
     * Persist a value under a key, serialized, with the configured cache
     * lifetime as the TTL.
     *
     * Nothing is written when the effective lifetime is <= 0. A 0 TTL means
     * "never expire" on the cache frontend rather than "do not cache", so
     * writing with caching disabled would leave entries that never age out and
     * that a later lifetime change would start serving.
     *
     * @param string   $cacheKey
     * @param mixed    $data
     * @param array    $tags
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store
     * @param int|null $lifetime TTL override; defaults to the configured lifetime
     * @return void
     */
    public function save($cacheKey, $data, array $tags, $store = null, $lifetime = null)
    {
        $lifetime = $lifetime === null ? $this->config->getCacheLifetime($store) : (int) $lifetime;
        if ($lifetime <= 0) {
            return;
        }

        $this->cacheType->save(
            $this->serializer->serialize($data),
            $cacheKey,
            $tags,
            $lifetime
        );
    }

    /**
     * TTL for a cached Lookup result: the configured lifetime, shortened so the
     * entry cannot survive past the store's next local midnight.
     *
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store
     * @return int
     */
    public function getLookupLifetime($store = null)
    {
        $lifetime = $this->config->getCacheLifetime($store);
        if ($lifetime <= 0) {
            return 0;
        }

        return min($lifetime, $this->getSecondsUntilNextLocalMidnight($store));
    }

    /**
     * Seconds remaining until midnight in the store's configured timezone.
     *
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store
     * @return int
     */
    private function getSecondsUntilNextLocalMidnight($store = null)
    {
        try {
            $timezone = new \DateTimeZone(
                (string) $this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, $store)
            );
        } catch (\Throwable $e) {
            $timezone = new \DateTimeZone('UTC');
        }

        $now = new \DateTime('now', $timezone);
        $midnight = (clone $now)->modify('tomorrow midnight');

        return max(1, $midnight->getTimestamp() - $now->getTimestamp());
    }
}
