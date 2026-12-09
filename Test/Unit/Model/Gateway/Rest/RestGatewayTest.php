<?php
/**
 * Taxcloud_Magento2
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 */

namespace Taxcloud\Magento2\Test\Unit\Model\Gateway\Rest;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Taxcloud\Magento2\Model\Address\EstimateAddress;
use Taxcloud\Magento2\Model\Address\TaxDestination;
use Taxcloud\Magento2\Model\Api;
use Taxcloud\Magento2\Model\Cache\ResultCache;
use Taxcloud\Magento2\Model\Config\TaxcloudConfig;
use Taxcloud\Magento2\Model\Event\GatewayEventDispatcher;
use Taxcloud\Magento2\Model\Fallback\MagentoTaxFallback;
use Taxcloud\Magento2\Model\Gateway\RequestBuilder;
use Taxcloud\Magento2\Model\Gateway\Rest\RestClient;
use Taxcloud\Magento2\Model\Gateway\Rest\RestGateway;
use Taxcloud\Magento2\Model\Gateway\Rest\RestRequestBuilder;
use Taxcloud\Magento2\Model\Gateway\Rest\RestResponse;
use Taxcloud\Magento2\Model\Gateway\Rest\RestResponseMapper;
use Taxcloud\Magento2\Model\Gateway\Rest\RestTransportException;
use Taxcloud\Magento2\Model\Gateway\RetryPolicy;
use Taxcloud\Magento2\Model\Logging\GatewayLogger;

/**
 * RestGateway orchestration: pre-flight gates, cache, events (REST names
 * only), fallback, benign-duplicate capture, the refund branches with the
 * tax-only exempt re-create, order details, address verification, and
 * entity-store scoping.
 */
#[AllowMockObjectsWithoutExpectations]
class RestGatewayTest extends TestCase
{
    private const STORE_ID = 3;

    /**
     * @var RestClient&\PHPUnit\Framework\MockObject\MockObject
     */
    private $restClient;

    /**
     * @var RestRequestBuilder&\PHPUnit\Framework\MockObject\MockObject
     */
    private $restRequestBuilder;

    /**
     * @var RequestBuilder&\PHPUnit\Framework\MockObject\MockObject
     */
    private $requestBuilder;

    /**
     * @var ResultCache&\PHPUnit\Framework\MockObject\MockObject
     */
    private $resultCache;

    /**
     * @var MagentoTaxFallback&\PHPUnit\Framework\MockObject\MockObject
     */
    private $fallback;

    /**
     * @var GatewayEventDispatcher&\PHPUnit\Framework\MockObject\MockObject
     */
    private $events;

    /**
     * @var TaxcloudConfig&\PHPUnit\Framework\MockObject\MockObject
     */
    private $config;

    /**
     * @var GatewayLogger&\PHPUnit\Framework\MockObject\MockObject
     */
    private $gatewayLogger;

    /**
     * @var string[] Event names dispatched (before and after), in order
     */
    private $dispatchedEvents = [];

    /**
     * Optional per-test override for before-event payload mutation:
     * fn(string $name, array $params): array
     *
     * @var callable|null
     */
    private $beforeEventOverride;

    /**
     * @var \Taxcloud\Magento2\Model\Certificate\Certificate[] What the stubbed
     *      repository reports the customer holds
     */
    private $customerCertificates = [];

    /**
     * A resolver over a STUBBED repository. Lookups unrelated to exemptions must
     * not gain an extra REST call, which would disturb the request expectations
     * most tests in this file are built on. Exemption tests populate
     * {@see $customerCertificates}.
     */
    private function certificateResolver(): \Taxcloud\Magento2\Model\Certificate\CertificateResolver
    {
        $repository = $this->createStub(\Taxcloud\Magento2\Model\Certificate\CertificateRepository::class);
        $repository->method('forCustomer')->willReturnCallback(function () {
            return $this->customerCertificates;
        });

        return new \Taxcloud\Magento2\Model\Certificate\CertificateResolver(
            $repository,
            new \Taxcloud\Magento2\Model\Certificate\TaxCloudCustomerIdentity()
        );
    }

    private function gateway(): RestGateway
    {
        $this->beforeEventOverride = null;
        $this->restClient = $this->createMock(RestClient::class);
        $this->restRequestBuilder = $this->createMock(RestRequestBuilder::class);
        $this->requestBuilder = $this->createMock(RequestBuilder::class);
        $this->resultCache = $this->createMock(ResultCache::class);
        $this->fallback = $this->createMock(MagentoTaxFallback::class);
        $this->config = $this->createMock(TaxcloudConfig::class);

        $this->dispatchedEvents = [];
        $this->events = $this->createMock(GatewayEventDispatcher::class);
        $this->events->method('dispatchBefore')->willReturnCallback(
            function ($name, array $params, array $context = []) {
                $this->dispatchedEvents[] = $name;
                if ($this->beforeEventOverride !== null) {
                    return ($this->beforeEventOverride)($name, $params);
                }
                return $params;
            }
        );
        $this->events->method('dispatchAfter')->willReturnCallback(
            function ($name, $result, array $context = []) {
                $this->dispatchedEvents[] = $name;
                return $result;
            }
        );

        $this->gatewayLogger = $this->createMock(GatewayLogger::class);

        return new RestGateway(
            $this->gatewayLogger,
            $this->config,
            $this->restClient,
            $this->restRequestBuilder,
            new RestResponseMapper(),
            $this->requestBuilder,
            new \Taxcloud\Magento2\Model\Certificate\RestCertificateGateway(
                $this->restClient,
                $this->config,
                new \Taxcloud\Magento2\Model\Certificate\RestCertificateMapper()
            ),
            $this->certificateResolver(),
            $this->resultCache,
            $this->fallback,
            $this->events,
            new RetryPolicy($this->createMock(LoggerInterface::class), 0)
        );
    }

    private const V1_ORIGIN = [
        'Address1' => '162 East Ave', 'Address2' => '', 'City' => 'Norwalk',
        'State' => 'CT', 'Zip5' => '06851', 'Zip4' => '',
    ];
    private const V1_DESTINATION = [
        'Address1' => '100 Main St', 'Address2' => '', 'City' => 'Bronx',
        'State' => 'NY', 'Zip5' => '10451', 'Zip4' => '',
    ];
    private const CART_PAYLOAD = ['items' => [['cartId' => '77', 'lineItems' => []]]];

    /**
     * @return array{0: array, 1: object, 2: object} [$itemsByType, $shippingAssignment, $quote]
     */
    private function lookupInputs(?string $certValue = null, array $addressOverrides = []): array
    {
        $customer = $this->createStub(\Magento\Customer\Api\Data\CustomerInterface::class);
        $customer->method('getId')->willReturn(42);
        $attribute = $this->createStub(\Magento\Framework\Api\AttributeInterface::class);
        $attribute->method('getValue')->willReturn($certValue);
        // Two attributes are read now: the attached certificate, and the
        // TaxCloud customer identity (left unset, so it defaults to the
        // entity id).
        $customer->method('getCustomAttribute')->willReturnCallback(
            function ($code) use ($certValue, $attribute) {
                if ($code === \Taxcloud\Magento2\Model\Certificate\CertificateResolver::ATTACHED_ATTRIBUTE) {
                    return $certValue !== null ? $attribute : null;
                }
                return null;
            }
        );

        $quote = $this->createMock(\Magento\Quote\Model\Quote::class);
        $quote->method('getStoreId')->willReturn(self::STORE_ID);
        $quote->method('getId')->willReturn(77);
        $quote->method('getCustomer')->willReturn($customer);

        $defaults = [
            'getPostcode' => '10451',
            'getStreet' => ['100 Main St'],
            'getCity' => 'Bronx',
            'getRegionId' => 43,
            'getCountryId' => 'US',
        ];
        $address = $this->getMockBuilder(\Taxcloud\Magento2\Test\Unit\Double\QuoteAddressDouble::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getCity', 'getCountryId', 'getPostcode', 'getRegionId', 'getStreet'])
            ->getMock();
        foreach ($addressOverrides + $defaults as $method => $value) {
            $address->method($method)->willReturn($value);
        }

        $shipping = $this->getMockBuilder(\Taxcloud\Magento2\Test\Unit\Double\QuoteAddressDouble::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getAddress'])
            ->getMock();
        $shipping->method('getAddress')->willReturn($address);

        $shippingAssignment = $this->createMock(\Magento\Quote\Api\Data\ShippingAssignmentInterface::class);
        $shippingAssignment->method('getShipping')->willReturn($shipping);
        $shippingAssignment->method('getItems')->willReturn([]);

        return [[], $shippingAssignment, $quote];
    }

    private function stubLookupBuilders(array $lineItems = [['index' => 0]], array $indexed = [0 => 'code-a']): void
    {
        $this->requestBuilder->method('buildLookupDestination')->willReturn(self::V1_DESTINATION);
        $this->requestBuilder->method('buildOrigin')->willReturn(self::V1_ORIGIN);
        $this->restRequestBuilder->method('buildCartLineItems')->willReturn([
            'lineItems' => $lineItems,
            'indexedItems' => $indexed,
        ]);
        $this->restRequestBuilder->method('buildCartPayload')->willReturn(self::CART_PAYLOAD);
    }

    /**
     * A real ResultCache over an array, with caching enabled.
     */
    private function inMemoryResultCache(): ResultCache
    {
        $store = [];
        $backend = $this->createStub(\Magento\Framework\Cache\FrontendInterface::class);
        $backend->method('load')->willReturnCallback(static function ($key) use (&$store) {
            return $store[$key] ?? false;
        });
        $backend->method('save')->willReturnCallback(static function ($data, $key) use (&$store) {
            $store[$key] = $data;
            return true;
        });
        $serializer = $this->createStub(\Magento\Framework\Serialize\SerializerInterface::class);
        $serializer->method('serialize')->willReturnCallback('json_encode');
        $serializer->method('unserialize')->willReturnCallback(static function ($raw) {
            return json_decode($raw, true);
        });
        $config = $this->createStub(TaxcloudConfig::class);
        $config->method('getCacheLifetime')->willReturn(3600);
        $timezone = $this->createStub(\Magento\Framework\Stdlib\DateTime\TimezoneInterface::class);
        $timezone->method('getConfigTimezone')->willReturn('America/New_York');

        return new ResultCache(
            $backend,
            $serializer,
            new \Taxcloud\Magento2\Model\Gateway\CacheKeyBuilder(),
            $config,
            $timezone
        );
    }

    private function cartResponse(array $lineItems): RestResponse
    {
        return new RestResponse(200, (string) json_encode(['items' => [['cartId' => '77', 'lineItems' => $lineItems]]]));
    }

    public function testLookupGatesShortCircuitWithoutApiCall()
    {
        foreach ([
            'no postcode' => ['getPostcode' => null],
            'invalid zip' => ['getPostcode' => 'ABCDE'],
            'non-US' => ['getCountryId' => 'CA'],
            'no region' => ['getRegionId' => 0],
        ] as $label => $override) {
            $gateway = $this->gateway();
            $this->stubLookupBuilders();
            $this->restClient->expects($this->never())->method('request');

            [$itemsByType, $assignment, $quote] = $this->lookupInputs(null, $override);
            $result = $gateway->lookupTaxes($itemsByType, $assignment, $quote);

            $this->assertSame(
                [Api::ITEM_TYPE_PRODUCT => [], Api::ITEM_TYPE_SHIPPING => 0],
                $result,
                $label
            );
        }
    }

    // ─── Estimate addresses (cart-page estimator: region + ZIP, no street/city) ───

    /**
     * Destination builders stubbed to return $destination as the real ones
     * would for the address under test; the destination handed to the payload
     * builder (post-estimate) is captured into $sent.
     */
    private function stubEstimateBuilders(array $destination, ?array &$sent, bool $canadian = false): void
    {
        $this->requestBuilder->method($canadian ? 'buildCanadianDestination' : 'buildLookupDestination')
            ->willReturn($destination);
        $this->requestBuilder->method('buildOrigin')->willReturn(self::V1_ORIGIN);
        $this->restRequestBuilder->method('buildCartLineItems')->willReturn([
            'lineItems' => [['index' => 0]],
            'indexedItems' => [0 => 'code-a'],
        ]);
        $this->restRequestBuilder->method('buildCartPayload')->willReturnCallback(
            static function ($customer, $quote, $lineItems, $origin, $dest) use (&$sent) {
                $sent = $dest;
                return self::CART_PAYLOAD;
            }
        );
        $this->resultCache->method('getLookup')->willReturn(false);
    }

    /**
     * @var string[] Messages logged at info level, once captureInfoLog() is on
     */
    private $infoLog = [];

    private function captureInfoLog(): void
    {
        $this->infoLog = [];
        $this->gatewayLogger->method('info')->willReturnCallback(function ($message) {
            $this->infoLog[] = $message;
        });
    }

    public function testEstimateAddressIsPricedWithPlaceholderStreetAndCity()
    {
        $gateway = $this->gateway();
        $sent = null;
        $this->stubEstimateBuilders(['Address1' => '', 'City' => null] + self::V1_DESTINATION, $sent);
        $this->captureInfoLog();
        $this->restClient->expects($this->once())->method('request')->willReturn($this->cartResponse([
            ['index' => 0, 'itemId' => 'sku-1', 'tax' => ['amount' => 8.88]],
        ]));

        [$itemsByType, $assignment, $quote] = $this->lookupInputs(null, ['getStreet' => null, 'getCity' => null]);
        $result = $gateway->lookupTaxes($itemsByType, $assignment, $quote);

        $this->assertSame(['code-a' => 8.88], $result[Api::ITEM_TYPE_PRODUCT]);
        $this->assertSame(
            ['Address1' => EstimateAddress::PLACEHOLDER, 'City' => EstimateAddress::PLACEHOLDER] + self::V1_DESTINATION,
            $sent
        );
        $this->assertContains(EstimateAddress::LOG_MESSAGE, $this->infoLog);
    }

    public function testMissingStreetAloneFillsOnlyTheStreet()
    {
        $gateway = $this->gateway();
        $sent = null;
        $this->stubEstimateBuilders(['Address1' => ''] + self::V1_DESTINATION, $sent);
        $this->restClient->expects($this->once())->method('request')->willReturn($this->cartResponse([]));

        [$itemsByType, $assignment, $quote] = $this->lookupInputs(null, ['getStreet' => ['']]);
        $gateway->lookupTaxes($itemsByType, $assignment, $quote);

        $this->assertSame(EstimateAddress::PLACEHOLDER, $sent['Address1']);
        $this->assertSame('Bronx', $sent['City']);
    }

    public function testCompleteAddressCarriesNoPlaceholder()
    {
        $gateway = $this->gateway();
        $sent = null;
        $this->stubEstimateBuilders(self::V1_DESTINATION, $sent);
        $this->captureInfoLog();
        $this->restClient->method('request')->willReturn($this->cartResponse([]));

        [$itemsByType, $assignment, $quote] = $this->lookupInputs();
        $gateway->lookupTaxes($itemsByType, $assignment, $quote);

        $this->assertSame(self::V1_DESTINATION, $sent);
        $this->assertNotContains(EstimateAddress::LOG_MESSAGE, $this->infoLog);
    }

    public function testCanadianEstimateAddressIsPricedOnACanadaEnabledStore()
    {
        $gateway = $this->gateway();
        $sent = null;
        $this->config->method('isCanadaTaxEnabled')->willReturnMap([[self::STORE_ID, true], [null, false]]);
        $this->stubEstimateBuilders(['Address1' => '', 'City' => ''] + self::V1_CANADIAN_DESTINATION, $sent, true);
        $this->restClient->expects($this->once())->method('request')->willReturn($this->cartResponse([]));

        [$itemsByType, $assignment, $quote] = $this->lookupInputs(
            null,
            ['getStreet' => null, 'getCity' => null] + self::CANADIAN_ADDRESS
        );
        $gateway->lookupTaxes($itemsByType, $assignment, $quote);

        $this->assertSame(
            ['Address1' => EstimateAddress::PLACEHOLDER, 'City' => EstimateAddress::PLACEHOLDER]
                + self::V1_CANADIAN_DESTINATION,
            $sent
        );
    }

    public function testEstimateAddressStillShortCircuitsOnOtherGates()
    {
        $partial = ['getStreet' => null, 'getCity' => null];
        foreach ([
            'no region' => $partial + ['getRegionId' => 0],
            'invalid zip' => $partial + ['getPostcode' => 'ABCDE'],
            'unsupported country' => $partial + ['getCountryId' => 'MX', 'getPostcode' => '01000'],
            'canada disabled' => $partial + self::CANADIAN_ADDRESS,
        ] as $label => $override) {
            $gateway = $this->gateway();
            $this->stubLookupBuilders();
            $this->config->method('isCanadaTaxEnabled')->willReturn(false);
            $this->restClient->expects($this->never())->method('request');

            [$itemsByType, $assignment, $quote] = $this->lookupInputs(null, $override);

            $this->assertSame(
                [Api::ITEM_TYPE_PRODUCT => [], Api::ITEM_TYPE_SHIPPING => 0],
                $gateway->lookupTaxes($itemsByType, $assignment, $quote),
                $label
            );
        }
    }

    public function testLookupWithNoLineItemsShortCircuits()
    {
        $gateway = $this->gateway();
        $this->stubLookupBuilders([], []);
        $this->restClient->expects($this->never())->method('request');

        [$itemsByType, $assignment, $quote] = $this->lookupInputs();
        $result = $gateway->lookupTaxes($itemsByType, $assignment, $quote);

        $this->assertSame([Api::ITEM_TYPE_PRODUCT => [], Api::ITEM_TYPE_SHIPPING => 0], $result);
    }

    public function testLookupAppliesTaxCachesAndFiresRestEvents()
    {
        $gateway = $this->gateway();
        $this->stubLookupBuilders(
            [['index' => 0], ['index' => 1, 'itemId' => 'shipping']],
            [0 => 'code-a']
        );
        $this->resultCache->method('getLookup')->willReturn(false);

        $requestArgs = null;
        $this->restClient->method('request')->willReturnCallback(
            function (...$args) use (&$requestArgs) {
                $requestArgs = $args;
                return $this->cartResponse([
                    ['index' => 0, 'itemId' => 'sku-1', 'tax' => ['amount' => 3.83]],
                    ['index' => 1, 'itemId' => 'shipping', 'tax' => ['amount' => 0.51]],
                ]);
            }
        );

        $saved = null;
        $savedMap = null;
        $this->resultCache->expects($this->once())->method('saveLookup')->willReturnCallback(
            static function ($params, $data, $indexedItems) use (&$saved, &$savedMap) {
                $saved = $data;
                $savedMap = $indexedItems;
                return true;
            }
        );

        [$itemsByType, $assignment, $quote] = $this->lookupInputs();
        $result = $gateway->lookupTaxes($itemsByType, $assignment, $quote);

        $this->assertSame(['code-a' => 3.83], $result[Api::ITEM_TYPE_PRODUCT]);
        $this->assertSame(0.51, $result[Api::ITEM_TYPE_SHIPPING]);
        $this->assertSame($result, $saved);
        // The line map travels with the result, so the cache can store by position.
        $this->assertSame([0 => 'code-a'], $savedMap);

        // The call went to the v3 carts endpoint with the quote's store.
        $this->assertSame(['POST', '/carts', self::CART_PAYLOAD, self::STORE_ID, true], $requestArgs);

        // REST event names only — the SOAP taxcloud_* events never fire here.
        $this->assertSame(['taxcloud_rest_lookup_before', 'taxcloud_rest_lookup_after'], $this->dispatchedEvents);
    }

    public function testLookupUsesCacheAfterBeforeEvent()
    {
        $gateway = $this->gateway();
        $this->stubLookupBuilders();
        $cached = [Api::ITEM_TYPE_PRODUCT => ['code-a' => 9.99], Api::ITEM_TYPE_SHIPPING => 1.0];
        $this->resultCache->method('getLookup')->willReturn($cached);
        $this->restClient->expects($this->never())->method('request');

        [$itemsByType, $assignment, $quote] = $this->lookupInputs();
        $result = $gateway->lookupTaxes($itemsByType, $assignment, $quote);

        $this->assertSame($cached, $result);
        // The before event still fired (cache key uses post-observer payload).
        $this->assertSame(['taxcloud_rest_lookup_before'], $this->dispatchedEvents);
    }

    /**
     * Reproduction for ticket 66649 (tax charged on shipping only).
     *
     * Magento labels cart lines `sequence-N` from a counter that lives for one
     * request, and the label is not part of the lookup payload. The same cart
     * can therefore reach the gateway under different labels — within one
     * request, when it is priced through two separately loaded copies (core
     * does this when carts are merged at login), the second copy's lines are
     * labelled after the first's. Both send the identical payload, so the
     * second is a cache hit — and must still report the line's tax under the
     * label the caller asked about.
     */
    public function testCachedLookupIsReturnedUnderTheCurrentItemCodes()
    {
        $gateway = $this->gateway();
        $this->requestBuilder->method('buildLookupDestination')->willReturn(self::V1_DESTINATION);
        $this->requestBuilder->method('buildOrigin')->willReturn(self::V1_ORIGIN);
        $this->restRequestBuilder->method('buildCartPayload')->willReturn(self::CART_PAYLOAD);

        // Same line items both times; only Magento's per-request label differs.
        $codes = ['sequence-2', 'sequence-1'];
        $call = 0;
        $this->restRequestBuilder->method('buildCartLineItems')->willReturnCallback(
            static function () use (&$call, $codes) {
                return [
                    'lineItems' => [['index' => 0], ['index' => 1, 'itemId' => 'shipping']],
                    'indexedItems' => [0 => $codes[$call++]],
                ];
            }
        );

        // The real cache over an in-memory backend, so the test covers what
        // is stored and how it is read back, not a double's idea of it.
        $realCache = $this->inMemoryResultCache();
        $this->resultCache->method('getLookup')->willReturnCallback(
            static function (...$args) use ($realCache) {
                return $realCache->getLookup(...$args);
            }
        );
        $this->resultCache->method('saveLookup')->willReturnCallback(
            static function (...$args) use ($realCache) {
                $realCache->saveLookup(...$args);
            }
        );

        $this->restClient->expects($this->once())->method('request')->willReturn($this->cartResponse([
            ['index' => 0, 'itemId' => 'sku-b', 'tax' => ['amount' => 3.83]],
            ['index' => 1, 'itemId' => 'shipping', 'tax' => ['amount' => 0.51]],
        ]));

        [$itemsByType, $assignment, $quote] = $this->lookupInputs();
        $first = $gateway->lookupTaxes($itemsByType, $assignment, $quote);
        $second = $gateway->lookupTaxes($itemsByType, $assignment, $quote);

        $this->assertSame(['sequence-2' => 3.83], $first[Api::ITEM_TYPE_PRODUCT]);
        $this->assertSame(0.51, $second[Api::ITEM_TYPE_SHIPPING]);
        $this->assertSame(
            ['sequence-1' => 3.83],
            $second[Api::ITEM_TYPE_PRODUCT],
            'A cache hit returned product tax under a previous request\'s item codes; '
            . 'the collector finds no tax for the line and charges shipping tax only.'
        );
    }

    /**
     * DEV-7579: TaxCloud's per-line rates come back with the amounts, live and
     * from the cache alike, so a cart priced from the cache records the same
     * percent as one priced live.
     */
    public function testLiveAndCachedLookupsCarryTaxCloudsRates()
    {
        $gateway = $this->gateway();
        $this->requestBuilder->method('buildLookupDestination')->willReturn(self::V1_DESTINATION);
        $this->requestBuilder->method('buildOrigin')->willReturn(self::V1_ORIGIN);
        $this->restRequestBuilder->method('buildCartPayload')->willReturn(self::CART_PAYLOAD);

        $codes = ['sequence-2', 'sequence-1'];
        $call = 0;
        $this->restRequestBuilder->method('buildCartLineItems')->willReturnCallback(
            static function () use (&$call, $codes) {
                return [
                    'lineItems' => [['index' => 0], ['index' => 1, 'itemId' => 'shipping']],
                    'indexedItems' => [0 => $codes[$call++]],
                ];
            }
        );

        $realCache = $this->inMemoryResultCache();
        $this->resultCache->method('getLookup')->willReturnCallback(
            static function (...$args) use ($realCache) {
                return $realCache->getLookup(...$args);
            }
        );
        $this->resultCache->method('saveLookup')->willReturnCallback(
            static function (...$args) use ($realCache) {
                $realCache->saveLookup(...$args);
            }
        );

        $this->restClient->expects($this->once())->method('request')->willReturn($this->cartResponse([
            ['index' => 0, 'itemId' => 'sku-b', 'tax' => ['amount' => 3.11, 'rate' => 0.0725]],
            ['index' => 1, 'itemId' => 'shipping', 'tax' => ['amount' => 0.58, 'rate' => 0.0725]],
        ]));

        [$itemsByType, $assignment, $quote] = $this->lookupInputs();
        $live = $gateway->lookupTaxes($itemsByType, $assignment, $quote);
        $cached = $gateway->lookupTaxes($itemsByType, $assignment, $quote);

        $this->assertSame(['sequence-2' => 0.0725], $live[Api::RATE_PRODUCT]);
        $this->assertSame(0.0725, $live[Api::RATE_SHIPPING]);
        $this->assertSame(['sequence-1' => 0.0725], $cached[Api::RATE_PRODUCT]);
        $this->assertSame(0.0725, $cached[Api::RATE_SHIPPING]);
    }

    public function testLookupBeforeEventMutationReachesTheApi()
    {
        $gateway = $this->gateway();
        $this->stubLookupBuilders();
        $this->resultCache->method('getLookup')->willReturn(false);

        $mutated = ['items' => [['cartId' => '77', 'lineItems' => [], 'destination' => ['line1' => 'verified']]]];
        $this->beforeEventOverride = static function ($name, array $params) use ($mutated) {
            return $name === 'taxcloud_rest_lookup_before' ? $mutated : $params;
        };

        $sentPayload = null;
        $this->restClient->method('request')->willReturnCallback(
            function ($method, $path, $payload) use (&$sentPayload) {
                $sentPayload = $payload;
                return $this->cartResponse([]);
            }
        );

        [$itemsByType, $assignment, $quote] = $this->lookupInputs();
        $gateway->lookupTaxes($itemsByType, $assignment, $quote);

        $this->assertSame($mutated, $sentPayload);
    }

    public function testLookupValidatesExemptionAndPassesCertificate()
    {
        $gateway = $this->gateway();
        $this->stubLookupBuilders();
        $this->resultCache->method('getLookup')->willReturn(false);
        $this->restClient->method('request')->willReturn($this->cartResponse([]));

        // The customer holds cert-9 and it covers the destination.
        $this->customerCertificates = [
            new \Taxcloud\Magento2\Model\Certificate\Certificate('cert-9', '42', ['NY']),
        ];
        $this->restRequestBuilder->expects($this->once())
            ->method('buildCartPayload')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->anything(),
                self::V1_ORIGIN,
                self::V1_DESTINATION,
                'cert-9'
            )
            ->willReturn(self::CART_PAYLOAD);

        [$itemsByType, $assignment, $quote] = $this->lookupInputs('cert-9');
        $gateway->lookupTaxes($itemsByType, $assignment, $quote);
    }

    /**
     * Captures the lookup source the gateway records on the quote.
     */
    private function recordSource($quote): \ArrayObject
    {
        $marks = new \ArrayObject();
        $quote->method('setData')->willReturnCallback(function ($key, $value = null) use ($marks, $quote) {
            if ($key === \Taxcloud\Magento2\Model\LineTax\LookupSource::QUOTE_KEY) {
                $marks[] = $value;
            }
            return $quote;
        });

        return $marks;
    }

    public function testLiveLookupMarksTheQuoteLive()
    {
        $gateway = $this->gateway();
        $this->stubLookupBuilders([['index' => 0]], [0 => 'code-a']);
        $this->resultCache->method('getLookup')->willReturn(false);
        $this->restClient->method('request')->willReturn($this->cartResponse([
            ['index' => 0, 'itemId' => 'sku-1', 'tax' => ['amount' => 3.83]],
        ]));

        [$itemsByType, $assignment, $quote] = $this->lookupInputs();
        $marks = $this->recordSource($quote);
        $gateway->lookupTaxes($itemsByType, $assignment, $quote);

        $this->assertSame(['live'], $marks->getArrayCopy());
    }

    public function testCacheHitMarksTheQuoteCache()
    {
        $gateway = $this->gateway();
        $this->stubLookupBuilders();
        $this->resultCache->method('getLookup')
            ->willReturn([Api::ITEM_TYPE_PRODUCT => ['code-a' => 9.99], Api::ITEM_TYPE_SHIPPING => 1.0]);

        [$itemsByType, $assignment, $quote] = $this->lookupInputs();
        $marks = $this->recordSource($quote);
        $gateway->lookupTaxes($itemsByType, $assignment, $quote);

        $this->assertSame(['cache'], $marks->getArrayCopy());
    }

    /**
     * A failed lookup without fallback records nothing: the collector reports
     * the source as `none`.
     */
    public function testFailedLookupWithoutFallbackRecordsNoSource()
    {
        $gateway = $this->gateway();
        $this->stubLookupBuilders();
        $this->resultCache->method('getLookup')->willReturn(false);
        $this->restClient->method('request')->willThrowException(new RestTransportException('Operation timed out'));
        $this->config->method('isFallbackToMagentoEnabled')->willReturn(false);

        [$itemsByType, $assignment, $quote] = $this->lookupInputs();
        $marks = $this->recordSource($quote);
        $gateway->lookupTaxes($itemsByType, $assignment, $quote);

        $this->assertSame([], $marks->getArrayCopy());
    }

    public function testLookupFailureFallsBackWhenEnabled()
    {
        $gateway = $this->gateway();
        $this->stubLookupBuilders();
        $this->resultCache->method('getLookup')->willReturn(false);
        $this->restClient->method('request')->willReturn(new RestResponse(422, '{"title":"Unprocessable"}'));
        $this->config->method('isFallbackToMagentoEnabled')->willReturn(true);

        $fallbackResult = [Api::ITEM_TYPE_PRODUCT => ['code-a' => 1.23], Api::ITEM_TYPE_SHIPPING => 0];
        $this->fallback->expects($this->once())->method('calculate')->willReturn($fallbackResult);

        [$itemsByType, $assignment, $quote] = $this->lookupInputs();
        $this->assertSame($fallbackResult, $gateway->lookupTaxes($itemsByType, $assignment, $quote));
    }

    public function testLookupFailureReturnsZeroWhenFallbackDisabled()
    {
        $gateway = $this->gateway();
        $this->stubLookupBuilders();
        $this->resultCache->method('getLookup')->willReturn(false);
        $this->restClient->method('request')->willThrowException(new RestTransportException('Operation timed out'));
        $this->config->method('isFallbackToMagentoEnabled')->willReturn(false);
        $this->fallback->expects($this->never())->method('calculate');

        [$itemsByType, $assignment, $quote] = $this->lookupInputs();
        $this->assertSame(
            [Api::ITEM_TYPE_PRODUCT => [], Api::ITEM_TYPE_SHIPPING => 0],
            $gateway->lookupTaxes($itemsByType, $assignment, $quote)
        );
    }

    /**
     * Every way a lookup can fail, crossed with the store's fallback setting.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function failedLookupProvider(): array
    {
        return [
            'error response, fallback on' => ['response', true],
            'error response, fallback off' => ['response', false],
            'transport error, fallback on' => ['exception', true],
            'transport error, fallback off' => ['exception', false],
        ];
    }

    private function failLookup(string $failure): void
    {
        if ($failure === 'exception') {
            $this->restClient->method('request')->willThrowException(new RestTransportException('Operation timed out'));
            return;
        }
        $this->restClient->method('request')->willReturn(new RestResponse(500, '{"title":"Server Error"}'));
    }

    /**
     * Magento's rates know nothing of certificates, so falling back would tax
     * a customer TaxCloud was about to exempt (CXRE-232). A failed lookup for
     * an exempt cart is answered with no tax, whatever the fallback setting.
     *
     * @dataProvider failedLookupProvider
     */
    #[DataProvider('failedLookupProvider')]
    public function testFailedLookupForAnExemptCartChargesNoTax(string $failure, bool $fallbackEnabled)
    {
        $gateway = $this->gateway();
        $this->stubLookupBuilders();
        $this->resultCache->method('getLookup')->willReturn(false);
        $this->failLookup($failure);
        $this->config->method('isFallbackToMagentoEnabled')->willReturn($fallbackEnabled);
        $this->fallback->expects($this->never())->method('calculate');
        $this->resultCache->expects($this->never())->method('saveLookup');
        $this->customerCertificates = [
            new \Taxcloud\Magento2\Model\Certificate\Certificate('cert-9', '42', ['NY']),
        ];

        $warnings = [];
        $this->gatewayLogger->method('warning')->willReturnCallback(function ($message) use (&$warnings) {
            $warnings[] = $message;
        });

        [$itemsByType, $assignment, $quote] = $this->lookupInputs('cert-9');
        $this->assertSame(
            [Api::ITEM_TYPE_PRODUCT => [], Api::ITEM_TYPE_SHIPPING => 0],
            $gateway->lookupTaxes($itemsByType, $assignment, $quote)
        );
        $this->assertSame(
            ['TaxCloud lookup failed; certificate cert-9 is applied, so charging no tax instead of Magento tax rates'],
            $warnings
        );
    }

    /**
     * An attached certificate that does not cover the destination exempts
     * nothing, so the cart is an ordinary taxed cart and still falls back.
     */
    public function testFailedLookupWithANonCoveringCertificateStillFallsBack()
    {
        $gateway = $this->gateway();
        $this->stubLookupBuilders();
        $this->resultCache->method('getLookup')->willReturn(false);
        $this->failLookup('response');
        $this->config->method('isFallbackToMagentoEnabled')->willReturn(true);
        $this->customerCertificates = [
            new \Taxcloud\Magento2\Model\Certificate\Certificate('cert-9', '42', ['NJ']),
        ];

        $fallbackResult = [Api::ITEM_TYPE_PRODUCT => ['code-a' => 1.23], Api::ITEM_TYPE_SHIPPING => 0];
        $this->fallback->expects($this->once())->method('calculate')->willReturn($fallbackResult);

        [$itemsByType, $assignment, $quote] = $this->lookupInputs('cert-9');
        $this->assertSame($fallbackResult, $gateway->lookupTaxes($itemsByType, $assignment, $quote));
    }

    private const V1_CANADIAN_DESTINATION = [
        'Address1' => '100 Queen St W', 'Address2' => '', 'City' => 'Toronto', 'State' => 'ON',
        'Zip5' => '', 'Zip4' => '', 'Country' => 'CA', 'PostalCode' => 'M5H 2N2',
    ];

    private const CANADIAN_ADDRESS = [
        'getPostcode' => 'm5h2n2',
        'getStreet' => ['100 Queen St W'],
        'getCity' => 'Toronto',
        'getRegionId' => 74,
        'getCountryId' => 'CA',
    ];

    /**
     * Canadian tax enabled for the QUOTE's store only, so a lookup that read
     * the ambient store would see it off.
     */
    private function enableCanadaForQuoteStore(): void
    {
        $this->config->method('isCanadaTaxEnabled')->willReturnMap([[self::STORE_ID, true], [null, false]]);
        $this->requestBuilder->method('buildCanadianDestination')->willReturn(self::V1_CANADIAN_DESTINATION);
    }

    public function testCanadianLookupGatesShortCircuitWithoutApiCall()
    {
        foreach ([
            'invalid postal code' => ['getPostcode' => '12345'],
            'no province' => ['getRegionId' => 0],
            'another country' => ['getCountryId' => 'MX', 'getPostcode' => '01000'],
        ] as $label => $override) {
            $gateway = $this->gateway();
            $this->stubLookupBuilders();
            $this->enableCanadaForQuoteStore();
            $this->restClient->expects($this->never())->method('request');

            [$itemsByType, $assignment, $quote] = $this->lookupInputs(null, $override + self::CANADIAN_ADDRESS);

            $this->assertSame(
                [Api::ITEM_TYPE_PRODUCT => [], Api::ITEM_TYPE_SHIPPING => 0],
                $gateway->lookupTaxes($itemsByType, $assignment, $quote),
                $label
            );
        }
    }

    public function testCanadianDestinationIsUntaxedWhenCanadianTaxIsOffForTheStore()
    {
        $gateway = $this->gateway();
        $this->stubLookupBuilders();
        $this->config->method('isCanadaTaxEnabled')->willReturn(false);
        $this->restClient->expects($this->never())->method('request');

        [$itemsByType, $assignment, $quote] = $this->lookupInputs(null, self::CANADIAN_ADDRESS);

        $this->assertSame(
            [Api::ITEM_TYPE_PRODUCT => [], Api::ITEM_TYPE_SHIPPING => 0],
            $gateway->lookupTaxes($itemsByType, $assignment, $quote)
        );
    }

    /**
     * An enabled Canadian destination is priced: built from the normalized
     * postal code, sent to the carts endpoint, and the returned tax applied.
     * An attached certificate is never sent — certificates cover US states —
     * even one that claims the destination province.
     */
    public function testCanadianLookupIsPricedWithoutACertificate()
    {
        $gateway = $this->gateway();
        $this->stubLookupBuilders();
        $this->enableCanadaForQuoteStore();
        $this->resultCache->method('getLookup')->willReturn(false);
        $this->customerCertificates = [
            new \Taxcloud\Magento2\Model\Certificate\Certificate('cert-9', '42', ['ON']),
        ];

        $this->requestBuilder->expects($this->once())
            ->method('buildCanadianDestination')
            ->with($this->anything(), 'M5H 2N2');
        $this->requestBuilder->expects($this->never())->method('buildLookupDestination');
        $this->restRequestBuilder->expects($this->once())
            ->method('buildCartPayload')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->anything(),
                self::V1_ORIGIN,
                self::V1_CANADIAN_DESTINATION,
                null
            )
            ->willReturn(self::CART_PAYLOAD);
        $this->restClient->expects($this->once())->method('request')->willReturn($this->cartResponse([
            ['index' => 0, 'itemId' => 'sku-1', 'tax' => ['amount' => 13.0]],
        ]));

        [$itemsByType, $assignment, $quote] = $this->lookupInputs('cert-9', self::CANADIAN_ADDRESS);
        $result = $gateway->lookupTaxes($itemsByType, $assignment, $quote);

        $this->assertSame(['code-a' => 13.0], $result[Api::ITEM_TYPE_PRODUCT]);
    }

    /**
     * An account without Canada is the likeliest reason a Canadian lookup is
     * refused, so the log says so — and the store's fallback still applies.
     */
    public function testFailedCanadianLookupLogsTheAccountAccessHint()
    {
        $gateway = $this->gateway();
        $this->stubLookupBuilders();
        $this->enableCanadaForQuoteStore();
        $this->resultCache->method('getLookup')->willReturn(false);
        $this->restClient->method('request')->willReturn(new RestResponse(403, '{"title":"Forbidden"}'));
        $this->config->method('isFallbackToMagentoEnabled')->willReturn(true);
        $this->fallback->expects($this->once())->method('calculate')->willReturn([]);

        $errors = [];
        $this->gatewayLogger->method('error')->willReturnCallback(function ($message) use (&$errors) {
            $errors[] = $message;
        });

        [$itemsByType, $assignment, $quote] = $this->lookupInputs(null, self::CANADIAN_ADDRESS);
        $gateway->lookupTaxes($itemsByType, $assignment, $quote);

        $this->assertCount(1, $errors);
        $this->assertStringContainsString('HTTP 403 Forbidden', $errors[0]);
        $this->assertStringContainsString('contact TaxCloud support', $errors[0]);
    }

    /**
     * A failed US lookup does not carry the Canada hint.
     */
    public function testFailedUsLookupHasNoCanadaHint()
    {
        $gateway = $this->gateway();
        $this->stubLookupBuilders();
        $this->resultCache->method('getLookup')->willReturn(false);
        $this->restClient->method('request')->willReturn(new RestResponse(422, '{"title":"Unprocessable"}'));

        $errors = [];
        $this->gatewayLogger->method('error')->willReturnCallback(function ($message) use (&$errors) {
            $errors[] = $message;
        });

        [$itemsByType, $assignment, $quote] = $this->lookupInputs();
        $gateway->lookupTaxes($itemsByType, $assignment, $quote);

        $this->assertCount(1, $errors);
        $this->assertStringNotContainsString('Canad', $errors[0]);
    }

    private function orderMock(int $storeId = self::STORE_ID): Order
    {
        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn($storeId);
        $order->method('getIncrementId')->willReturn('100000042');
        $order->method('getAllVisibleItems')->willReturn([]);

        return $order;
    }

    private const ORDER_PAYLOAD = ['orderId' => '100000042', 'lineItems' => [['index' => 0]]];

    public function testAuthorizeCaptureSucceedsAndFiresCaptureEvents()
    {
        $gateway = $this->gateway();
        $this->restRequestBuilder->method('buildOrderPayload')->willReturn(self::ORDER_PAYLOAD);

        $requestArgs = null;
        $this->restClient->method('request')->willReturnCallback(function (...$args) use (&$requestArgs) {
            $requestArgs = $args;
            return new RestResponse(201, '{"orderId":"100000042"}');
        });

        $this->assertTrue($gateway->authorizeCapture($this->orderMock()));
        $this->assertSame(['POST', '/orders', self::ORDER_PAYLOAD, self::STORE_ID, true], $requestArgs);
        $this->assertSame(['taxcloud_rest_capture_before', 'taxcloud_rest_capture_after'], $this->dispatchedEvents);
    }

    public function testAuthorizeCaptureUsesTheEntityStoreNotTheAmbientOne()
    {
        $gateway = $this->gateway();
        $this->restRequestBuilder->method('buildOrderPayload')->willReturn(self::ORDER_PAYLOAD);

        $storeArg = null;
        $this->restClient->method('request')->willReturnCallback(
            function ($method, $path, $body, $store) use (&$storeArg) {
                $storeArg = $store;
                return new RestResponse(201, '');
            }
        );

        $gateway->authorizeCapture($this->orderMock(8));
        $this->assertSame(8, $storeArg, 'the order\'s store must scope the call');
    }

    public function testAuthorizeCaptureTreatsDuplicateAsSuccess()
    {
        // Exact wording observed live (2026-08-06): re-POSTing an existing
        // orderId answers 400 with this ErrorModel detail.
        $gateway = $this->gateway();
        $this->restRequestBuilder->method('buildOrderPayload')->willReturn(self::ORDER_PAYLOAD);
        $this->restClient->method('request')->willReturn(new RestResponse(
            400,
            '{"title":"Bad Request","status":400,"detail":"completed order already exists for this store"}'
        ));

        $this->assertTrue($gateway->authorizeCapture($this->orderMock()));

        // Tolerant on status for equivalent wordings (409/422 both plausible).
        $gateway = $this->gateway();
        $this->restRequestBuilder->method('buildOrderPayload')->willReturn(self::ORDER_PAYLOAD);
        $this->restClient->method('request')->willReturn(new RestResponse(
            409,
            '{"title":"Conflict","detail":"An order with this orderId already exists"}'
        ));

        $this->assertTrue($gateway->authorizeCapture($this->orderMock()));
    }

    public function testAuthorizeCaptureFailsClosed()
    {
        // Unrecognized failure: a missed capture can be re-tried, a double
        // filing cannot be undone — so anything unrecognized is a failure.
        $gateway = $this->gateway();
        $this->restRequestBuilder->method('buildOrderPayload')->willReturn(self::ORDER_PAYLOAD);
        $this->restClient->method('request')->willReturn(new RestResponse(422, '{"detail":"zip is invalid"}'));
        $this->assertFalse($gateway->authorizeCapture($this->orderMock()));

        // Transport failure.
        $gateway = $this->gateway();
        $this->restRequestBuilder->method('buildOrderPayload')->willReturn(self::ORDER_PAYLOAD);
        $this->restClient->method('request')->willThrowException(new RestTransportException('Operation timed out'));
        $this->assertFalse($gateway->authorizeCapture($this->orderMock()));

        // Unbuildable payload (no valid addresses).
        $gateway = $this->gateway();
        $this->restRequestBuilder->method('buildOrderPayload')->willReturn(null);
        $this->restClient->expects($this->never())->method('request');
        $this->assertFalse($gateway->authorizeCapture($this->orderMock()));
    }

    private function creditmemoMock(Order $order): Creditmemo
    {
        $creditmemo = $this->createMock(Creditmemo::class);
        $creditmemo->method('getOrder')->willReturn($order);
        $creditmemo->method('getIncrementId')->willReturn('CM-1');
        $creditmemo->method('getAllItems')->willReturn([]);

        return $creditmemo;
    }

    public function testReturnOrderNamesTheOrderWhenTheCreditMemoIsNotYetNumbered()
    {
        $gateway = $this->gateway();
        $this->restRequestBuilder->method('buildRefundItems')->willReturn(
            ['items' => [], 'wasTaxOnlyRefund' => false, 'skip' => true, 'fullRefund' => false]
        );
        $messages = [];
        $this->gatewayLogger->method('info')->willReturnCallback(function ($message) use (&$messages) {
            $messages[] = $message;
        });
        $creditmemo = $this->createMock(Creditmemo::class);
        $creditmemo->method('getOrder')->willReturn($this->orderMock());
        $creditmemo->method('getIncrementId')->willReturn(null);

        $gateway->returnOrder($creditmemo);

        $this->assertContains('Calling returnOrder (v3 REST) for order 100000042', $messages);
    }

    public function testReturnOrderSkipCaseSucceedsWithoutApiCall()
    {
        $gateway = $this->gateway();
        $this->restRequestBuilder->method('buildRefundItems')->willReturn([
            'items' => [], 'wasTaxOnlyRefund' => false, 'skip' => true, 'fullRefund' => false,
            'skipReason' => 'credit memo refunds no items or shipping',
        ]);
        $this->restClient->expects($this->never())->method('request');
        $creditmemo = $this->creditmemoMock($this->orderMock());
        // The reason travels on the memo to the refund observer's log line.
        $creditmemo->expects($this->once())->method('setData')->with(
            \Taxcloud\Magento2\Model\Gateway\RequestBuilder::RETURN_SKIPPED_KEY,
            'credit memo refunds no items or shipping'
        );

        $this->assertTrue($gateway->returnOrder($creditmemo));
        $this->assertSame([], $this->dispatchedEvents);
    }

    public function testReturnOrderSubmitsQuantityRefundAndFiresRefundEvents()
    {
        $gateway = $this->gateway();
        $items = [['itemId' => 'sku-1', 'quantity' => 2.0], ['itemId' => 'shipping', 'quantity' => 0.4]];
        $this->restRequestBuilder->method('buildRefundItems')->willReturn(
            ['items' => $items, 'wasTaxOnlyRefund' => false, 'skip' => false, 'fullRefund' => false]
        );

        $requestArgs = null;
        $this->restClient->method('request')->willReturnCallback(function (...$args) use (&$requestArgs) {
            $requestArgs = $args;
            return new RestResponse(201, '[]');
        });

        $this->assertTrue($gateway->returnOrder($this->creditmemoMock($this->orderMock())));
        $this->assertSame(
            ['POST', '/orders/refunds/100000042', ['items' => $items], self::STORE_ID, true],
            $requestArgs
        );
        $this->assertSame(['taxcloud_rest_refund_before', 'taxcloud_rest_refund_after'], $this->dispatchedEvents);
    }

    public function testReturnOrderTaxOnlyRefundRecreatesOrderAsExempt()
    {
        $gateway = $this->gateway();
        $this->restRequestBuilder->method('buildRefundItems')->willReturn(
            ['items' => [], 'wasTaxOnlyRefund' => true, 'skip' => false, 'fullRefund' => true]
        );
        $exemptPayload = ['orderId' => '100000042-exempt', 'exemption' => ['isExempt' => true]];
        $this->restRequestBuilder->expects($this->once())
            ->method('buildOrderPayload')
            ->with($this->anything(), '100000042-exempt', true)
            ->willReturn($exemptPayload);

        $calls = [];
        $this->restClient->method('request')->willReturnCallback(
            function ($method, $path, $payload) use (&$calls) {
                $calls[] = [$path, $payload];
                return new RestResponse(201, '');
            }
        );

        $this->assertTrue($gateway->returnOrder($this->creditmemoMock($this->orderMock())));
        $this->assertSame(
            [
                ['/orders/refunds/100000042', ['items' => []]], // full refund first
                ['/orders', $exemptPayload],                    // then exempt re-create
            ],
            $calls
        );
    }

    public function testReturnOrderExemptRecreateFailureStillReportsSuccess()
    {
        // v1 parity: the return succeeded; a failed re-create is a warning.
        $gateway = $this->gateway();
        $this->restRequestBuilder->method('buildRefundItems')->willReturn(
            ['items' => [], 'wasTaxOnlyRefund' => true, 'skip' => false, 'fullRefund' => true]
        );
        $this->restRequestBuilder->method('buildOrderPayload')->willReturn(['orderId' => 'x-exempt']);
        $this->restClient->method('request')->willReturnCallback(
            static function ($method, $path) {
                return $path === '/orders'
                    ? new RestResponse(422, '{"detail":"nope"}')
                    : new RestResponse(201, '');
            }
        );

        $this->assertTrue($gateway->returnOrder($this->creditmemoMock($this->orderMock())));
    }

    public function testReturnOrderFailureReportsFalse()
    {
        $gateway = $this->gateway();
        $this->restRequestBuilder->method('buildRefundItems')->willReturn(
            ['items' => [['itemId' => 's', 'quantity' => 1.0]], 'wasTaxOnlyRefund' => false, 'skip' => false, 'fullRefund' => false]
        );
        $this->restClient->method('request')->willReturn(
            new RestResponse(404, '{"title":"Not Found"}')
        );

        $this->assertFalse($gateway->returnOrder($this->creditmemoMock($this->orderMock())));
    }

    public function testReturnOrderCancellationSubmitsFullRefund()
    {
        $gateway = $this->gateway();

        $requestArgs = null;
        $this->restClient->method('request')->willReturnCallback(function (...$args) use (&$requestArgs) {
            $requestArgs = $args;
            return new RestResponse(201, '[]');
        });

        $this->assertTrue($gateway->returnOrderCancellation($this->orderMock()));
        $this->assertSame(
            ['POST', '/orders/refunds/100000042', ['items' => []], self::STORE_ID, true],
            $requestArgs
        );
        $this->assertSame(['taxcloud_rest_refund_before', 'taxcloud_rest_refund_after'], $this->dispatchedEvents);
    }

    public function testGetOrderDetailsMapsTheOrderResource()
    {
        $gateway = $this->gateway();

        $requestArgs = null;
        $this->restClient->method('request')->willReturnCallback(function (...$args) use (&$requestArgs) {
            $requestArgs = $args;
            return new RestResponse(200, (string) json_encode([
                'orderId' => '100000042',
                'completedDate' => '2026-08-02T09:00:00Z',
            ]));
        });

        $details = $gateway->getOrderDetails($this->orderMock());

        $this->assertSame('2026-08-02T09:00:00Z', $details['CapturedDate']);
        $this->assertSame(
            ['GET', '/orders/100000042?expand=refunds', null, self::STORE_ID, true],
            $requestArgs
        );
    }

    public function testGetOrderDetailsReturnsNullOnNotFoundAndErrors()
    {
        // 404 — unknown order, callers treat as never captured.
        $gateway = $this->gateway();
        $this->restClient->method('request')->willReturn(new RestResponse(404, ''));
        $this->assertNull($gateway->getOrderDetails($this->orderMock()));

        // Other error.
        $gateway = $this->gateway();
        $this->restClient->method('request')->willReturn(new RestResponse(403, '{"title":"Forbidden"}'));
        $this->assertNull($gateway->getOrderDetails($this->orderMock()));

        // Transport failure.
        $gateway = $this->gateway();
        $this->restClient->method('request')->willThrowException(new RestTransportException('boom'));
        $this->assertNull($gateway->getOrderDetails($this->orderMock()));
    }

    private const V1_ADDRESS_INPUT = [
        'Address1' => '100 main st', 'Address2' => '', 'City' => 'bronx',
        'State' => 'NY', 'Zip5' => '10451', 'Zip4' => '',
    ];
    private const V3_VERIFY_PAYLOAD = ['line1' => '100 main st', 'city' => 'bronx', 'state' => 'NY', 'zip' => '10451'];

    public function testVerifyAddressReturnsContractShapeAndCaches()
    {
        $gateway = $this->gateway();
        $this->restRequestBuilder->method('buildVerifyAddressPayload')->willReturn(self::V3_VERIFY_PAYLOAD);
        $this->resultCache->method('getVerification')->willReturn(null);
        $this->config->method('getRestConnectionId')->willReturn('conn-1');

        $requestArgs = null;
        $this->restClient->method('request')->willReturnCallback(function (...$args) use (&$requestArgs) {
            $requestArgs = $args;
            return new RestResponse(200, (string) json_encode([
                'line1' => '100 Main St', 'city' => 'Bronx', 'state' => 'NY', 'zip' => '10451-1234',
            ]));
        });
        $this->resultCache->expects($this->once())->method('saveVerification')
            ->with('rest', 'conn-1', self::V1_ADDRESS_INPUT, $this->callback('is_array'), self::STORE_ID);

        $result = $gateway->verifyAddress(self::V1_ADDRESS_INPUT, self::STORE_ID);

        $this->assertSame(
            [
                'Address1' => '100 Main St', 'Address2' => '', 'City' => 'Bronx',
                'State' => 'NY', 'Zip5' => '10451', 'Zip4' => '1234',
            ],
            $result
        );
        // Account-level endpoint: not connection-scoped.
        $this->assertSame(
            ['POST', '/tax/verify-address', self::V3_VERIFY_PAYLOAD, self::STORE_ID, false],
            $requestArgs
        );
        $this->assertSame(
            ['taxcloud_rest_verify_address_before', 'taxcloud_rest_verify_address_after'],
            $this->dispatchedEvents
        );
    }

    public function testVerifyAddressUsesCache()
    {
        $gateway = $this->gateway();
        $this->restRequestBuilder->method('buildVerifyAddressPayload')->willReturn(self::V3_VERIFY_PAYLOAD);
        $cached = ['Address1' => '100 Main St', 'City' => 'Bronx'];
        $this->resultCache->method('getVerification')->willReturn($cached);
        $this->restClient->expects($this->never())->method('request');

        $this->assertSame($cached, $gateway->verifyAddress(self::V1_ADDRESS_INPUT, self::STORE_ID));
    }

    public function testVerifyAddressRemembersFailureWithoutRequest()
    {
        $gateway = $this->gateway();
        $this->resultCache->method('getVerification')->willReturn(false);
        $this->restClient->expects($this->never())->method('request');
        $this->resultCache->expects($this->never())->method('saveVerificationFailure');

        $this->assertFalse($gateway->verifyAddress(self::V1_ADDRESS_INPUT, self::STORE_ID));
        $this->assertSame([], $this->dispatchedEvents, 'no before/after events without a live call');
    }

    /**
     * Each failure is returned as false and remembered; only a failure that
     * says TaxCloud cannot verify the address is definitive (cached for later
     * requests). Rate limiting, server errors, credential rejections and
     * transport errors are remembered for the request only. None is retried.
     *
     * @dataProvider verifyFailureProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('verifyFailureProvider')]
    public function testVerifyAddressFailuresAreRememberedAndNotRetried($outcome, bool $definitive)
    {
        $gateway = $this->gateway();
        $this->restRequestBuilder->method('buildVerifyAddressPayload')->willReturn(self::V3_VERIFY_PAYLOAD);
        $this->resultCache->method('getVerification')->willReturn(null);
        $this->config->method('getRestConnectionId')->willReturn('conn-1');
        $calls = $this->exactly(1);
        if ($outcome instanceof \Throwable) {
            $this->restClient->expects($calls)->method('request')->willThrowException($outcome);
        } else {
            $this->restClient->expects($calls)->method('request')->willReturn($outcome);
        }
        $this->resultCache->expects($this->once())->method('saveVerificationFailure')
            ->with('rest', 'conn-1', self::V1_ADDRESS_INPUT, $definitive, self::STORE_ID)
            ->willReturn($definitive ? 3600 : 0);
        $this->resultCache->expects($this->never())->method('saveVerification');

        $this->assertFalse($gateway->verifyAddress(self::V1_ADDRESS_INPUT, self::STORE_ID));
    }

    public static function verifyFailureProvider(): array
    {
        return [
            'unverifiable (422)' => [new RestResponse(422, '{"detail":"unverifiable"}'), true],
            'bad request (400)' => [new RestResponse(400, '{"detail":"bad zip"}'), true],
            'usable status, unusable body' => [new RestResponse(200, '{}'), true],
            'unauthorized (401)' => [new RestResponse(401, '{"title":"Unauthorized"}'), false],
            'forbidden (403)' => [new RestResponse(403, '{"title":"Forbidden"}'), false],
            'rate limited (429)' => [new RestResponse(429, ''), false],
            'server error (500)' => [new RestResponse(500, ''), false],
            'unavailable (503)' => [new RestResponse(503, ''), false],
            'transport error' => [new RestTransportException('boom'), false],
        ];
    }

    /**
     * End to end over a real ResultCache: an unverifiable address costs one
     * request however many totals passes run, in one request.
     */
    public function testVerifyAddressSendsAnUnverifiableAddressOnce()
    {
        $gateway = $this->gateway();
        $this->delegateVerificationToRealCache();
        $this->restRequestBuilder->method('buildVerifyAddressPayload')->willReturn(self::V3_VERIFY_PAYLOAD);
        $this->config->method('getRestConnectionId')->willReturn('conn-1');
        $this->restClient->expects($this->once())->method('request')
            ->willReturn(new RestResponse(422, '{"detail":"unverifiable"}'));

        for ($pass = 0; $pass < 5; $pass++) {
            $this->assertFalse($gateway->verifyAddress(self::V1_ADDRESS_INPUT, self::STORE_ID));
        }
    }

    /**
     * Outcomes are per store: the same address on another store is verified
     * again.
     */
    public function testVerifyAddressOutcomeIsPerStore()
    {
        $gateway = $this->gateway();
        $this->delegateVerificationToRealCache();
        $this->restRequestBuilder->method('buildVerifyAddressPayload')->willReturn(self::V3_VERIFY_PAYLOAD);
        $this->config->method('getRestConnectionId')->willReturn('conn-1');
        $this->restClient->expects($this->exactly(2))->method('request')
            ->willReturn(new RestResponse(422, '{"detail":"unverifiable"}'));

        $this->assertFalse($gateway->verifyAddress(self::V1_ADDRESS_INPUT, 1));
        $this->assertFalse($gateway->verifyAddress(self::V1_ADDRESS_INPUT, 2));
        $this->assertFalse($gateway->verifyAddress(self::V1_ADDRESS_INPUT, 1));
    }

    /**
     * Route the verification calls on the mocked ResultCache to a real one
     * over an in-memory backend.
     */
    private function delegateVerificationToRealCache(): void
    {
        $realCache = $this->inMemoryResultCache();
        foreach (['getVerification', 'saveVerification', 'saveVerificationFailure'] as $method) {
            $this->resultCache->method($method)->willReturnCallback(
                static function (...$args) use ($realCache, $method) {
                    return $realCache->$method(...$args);
                }
            );
        }
    }

    // ─── The order is filed where its lookup taxed it ──────────────────────

    /**
     * A lookup records on the quote the destination it sent, after the
     * before-event (address verification) changed it, cached or live.
     */
    public function testLookupRecordsTheVerifiedDestinationItSent()
    {
        $gateway = $this->gateway();
        $this->stubLookupBuilders();
        $verified = [
            'line1' => '100 MAIN ST', 'city' => 'BRONX', 'state' => 'NY', 'zip' => '10451-1234', 'countryCode' => 'US',
        ];
        $this->beforeEventOverride = static function ($name, array $params) use ($verified) {
            $params['items'][0]['destination'] = $verified;
            return $params;
        };
        $this->resultCache->method('getLookup')->willReturn([Api::ITEM_TYPE_PRODUCT => [], Api::ITEM_TYPE_SHIPPING => 0]);

        [$itemsByType, $assignment, $quote] = $this->lookupInputs();
        $recorded = [];
        $quote->method('setData')->willReturnCallback(function ($key, $value = null) use (&$recorded, $quote) {
            if ($key === TaxDestination::FIELD) {
                $recorded[] = $value;
            }
            return $quote;
        });

        $gateway->lookupTaxes($itemsByType, $assignment, $quote);

        $this->assertSame(
            [null, TaxDestination::fromV3($verified)],
            $recorded,
            'cleared first, then the destination the (cached) pricing used'
        );
    }

    /**
     * An order resolved by the gateway. $taxed is what the order carries;
     * $fromOrder what its own address builds.
     */
    private function stubOrderDestination(?array $taxed, array $fromOrder): void
    {
        $this->requestBuilder->method('buildDestinationFromOrder')->willReturn($taxed ?? $fromOrder);
        $this->requestBuilder->method('hasTaxedDestination')->willReturn($taxed !== null);
    }

    /**
     * @return array|null The destination handed to buildOrderPayload()
     */
    private function captureOrderDestination(RestGateway $gateway): ?array
    {
        $destination = 'not called';
        $this->restRequestBuilder->method('buildOrderPayload')->willReturnCallback(
            function ($order, $id = null, $exempt = false, $completedAt = null, $dest = null) use (&$destination) {
                $destination = $dest;
                return self::ORDER_PAYLOAD;
            }
        );
        $this->restClient->method('request')->willReturn(new RestResponse(201, ''));

        $this->assertTrue($gateway->authorizeCapture($this->orderMock()));

        return $destination;
    }

    public function testCaptureFilesTheOrderWhereItsLookupTaxedIt()
    {
        $gateway = $this->gateway();
        $taxed = self::V1_DESTINATION + [];
        $taxed['Zip4'] = '1234';
        $this->stubOrderDestination($taxed, self::V1_DESTINATION);
        $this->config->method('isVerifyAddressEnabled')->willReturn(true);
        $this->resultCache->expects($this->never())->method('getVerification');

        $this->assertSame($taxed, $this->captureOrderDestination($gateway));
    }

    public function testCaptureVerifiesTheOrderAddressWhenNoTaxedDestinationIsRecorded()
    {
        $gateway = $this->gateway();
        $this->stubOrderDestination(null, self::V1_DESTINATION);
        $this->config->method('isVerifyAddressEnabled')->willReturn(true);
        $this->config->method('getRestConnectionId')->willReturn('conn-1');
        // Verified at checkout, so answered from the verification cache.
        $this->resultCache->method('getVerification')->willReturn([
            'Address1' => '100 MAIN ST', 'Address2' => '', 'City' => 'BRONX',
            'State' => 'NY', 'Zip5' => '10451', 'Zip4' => '1234',
        ]);

        $destination = $this->captureOrderDestination($gateway);

        $this->assertSame('1234', $destination['Zip4']);
        $this->assertSame('100 MAIN ST', $destination['Address1']);
    }

    public function testCaptureUsesTheOrderAddressAsEnteredWhenVerificationFails()
    {
        $gateway = $this->gateway();
        $this->stubOrderDestination(null, self::V1_DESTINATION);
        $this->config->method('isVerifyAddressEnabled')->willReturn(true);
        $this->resultCache->method('getVerification')->willReturn(false);

        $this->assertSame(self::V1_DESTINATION, $this->captureOrderDestination($gateway));
    }

    public function testCaptureDoesNotVerifyWhenVerifyAddressIsOff()
    {
        $gateway = $this->gateway();
        $this->stubOrderDestination(null, self::V1_DESTINATION);
        $this->config->method('isVerifyAddressEnabled')->willReturn(false);
        $this->resultCache->expects($this->never())->method('getVerification');

        $this->assertSame(self::V1_DESTINATION, $this->captureOrderDestination($gateway));
    }

    public function testCaptureNeverVerifiesACanadianAddress()
    {
        $gateway = $this->gateway();
        $canadian = [
            'Address1' => '1 Rue', 'Address2' => '', 'City' => 'Montreal', 'State' => 'QC',
            'Zip5' => '', 'Zip4' => '', 'Country' => 'CA', 'PostalCode' => 'H2X 1Y4',
        ];
        $this->stubOrderDestination(null, $canadian);
        $this->config->method('isVerifyAddressEnabled')->willReturn(true);
        $this->config->method('isCanadaTaxEnabled')->willReturn(true);
        $this->resultCache->expects($this->never())->method('getVerification');

        $this->assertSame($canadian, $this->captureOrderDestination($gateway));
    }
}
