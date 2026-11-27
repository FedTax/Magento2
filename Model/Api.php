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

namespace Taxcloud\Magento2\Model;

use Taxcloud\Magento2\Api\GatewayInterface;
use Taxcloud\Magento2\Model\Address\EstimateAddress;
use Taxcloud\Magento2\Model\Address\TaxDestination;
use Taxcloud\Magento2\Model\Cache\ResultCache;
use Taxcloud\Magento2\Model\Config\Source\ApiType;
use Taxcloud\Magento2\Model\Config\TaxcloudConfig;
use Taxcloud\Magento2\Model\Event\GatewayEventDispatcher;
use Taxcloud\Magento2\Model\Fallback\MagentoTaxFallback;
use Taxcloud\Magento2\Model\LineTax\LookupSource;
use Taxcloud\Magento2\Model\Gateway\RequestBuilder;
use Taxcloud\Magento2\Model\Gateway\ResponseMapper;
use Taxcloud\Magento2\Model\Gateway\RetryPolicy;
use Taxcloud\Magento2\Model\Gateway\Soap\SoapGateway;
use Taxcloud\Magento2\Model\Logging\GatewayLogger;
use Taxcloud\Magento2\Model\Logging\LogRedactor;
use Taxcloud\Magento2\Model\PostalCodeParser;
use Throwable;

/**
 * Tax calculation gateway — thin orchestrator over focused collaborators.
 *
 * SOAP implementation of the TaxCloud gateway contract. Consumers depend on the
 * finer-grained interfaces under {@see \Taxcloud\Magento2\Api}; this concrete
 * class is what di.xml binds them to. Each responsibility (transport, request
 * building, response mapping, caching, exemption validation, native-tax
 * fallback, event dispatch, retry) lives in its own collaborator; this class
 * wires them together and owns the per-operation flow.
 */
class Api implements GatewayInterface
{

    /**#@+
     * Constants defined for type of items
     */
    public const ITEM_TYPE_SHIPPING = 'shipping';
    public const ITEM_TYPE_PRODUCT = 'product';
    public const ITEM_CODE_SHIPPING = 'shipping';
    /**#@+
     * Constants for array keys
     */
    public const KEY_ITEM = 'item';
    public const KEY_BASE_ITEM = 'base_item';

    /**
     * Default SOAP connection/read timeout in seconds.
     */
    public const DEFAULT_SOAP_TIMEOUT = 10;

    /**
     * Backoff between SOAP retry attempts, in microseconds.
     */
    public const SOAP_RETRY_BACKOFF_US = 250000;

    /**
     * TaxCloud logger (gated by the logging setting, store-scoped per
     * operation via setStore()).
     *
     * @var \Taxcloud\Magento2\Model\Logging\GatewayLogger
     */
    protected $tclogger;

    /**
     * Store-scoped configuration reader.
     *
     * @var \Taxcloud\Magento2\Model\Config\TaxcloudConfig
     */
    private $config;

    /**
     * SOAP transport (client provisioning).
     *
     * @var \Taxcloud\Magento2\Model\Gateway\Soap\SoapGateway
     */
    private $soapGateway;

    /**
     * Request payload construction.
     *
     * @var \Taxcloud\Magento2\Model\Gateway\RequestBuilder
     */
    private $requestBuilder;

    /**
     * Wire-format normalization and extraction.
     *
     * @var \Taxcloud\Magento2\Model\Gateway\ResponseMapper
     */
    private $responseMapper;

    /**
     * Serialize-and-store response cache.
     *
     * @var \Taxcloud\Magento2\Model\Cache\ResultCache
     */
    private $resultCache;

    /**
     * Certificate reads and writes over v1.
     *
     * @var \Taxcloud\Magento2\Model\Certificate\SoapCertificateGateway
     */
    private $certificateGateway;

    /**
     * Which certificate exempts an order, and whether it may.
     *
     * @var \Taxcloud\Magento2\Model\Certificate\CertificateResolver
     */
    private $certificateResolver;

    /**
     * Magento-native tax fallback.
     *
     * @var \Taxcloud\Magento2\Model\Fallback\MagentoTaxFallback
     */
    private $magentoTaxFallback;

    /**
     * Before/after gateway event dispatch.
     *
     * @var \Taxcloud\Magento2\Model\Event\GatewayEventDispatcher
     */
    private $eventDispatcher;

    /**
     * Retry discipline for SOAP calls.
     *
     * @var \Taxcloud\Magento2\Model\Gateway\RetryPolicy
     */
    private $retryPolicy;

    /**
     * @param \Taxcloud\Magento2\Model\Config\TaxcloudConfig $config
     * @param \Taxcloud\Magento2\Model\Gateway\Soap\SoapGateway $soapGateway
     * @param \Taxcloud\Magento2\Model\Gateway\RequestBuilder $requestBuilder
     * @param \Taxcloud\Magento2\Model\Gateway\ResponseMapper $responseMapper
     * @param \Taxcloud\Magento2\Model\Cache\ResultCache $resultCache
     * @param \Taxcloud\Magento2\Model\Fallback\MagentoTaxFallback $magentoTaxFallback
     * @param \Taxcloud\Magento2\Model\Event\GatewayEventDispatcher $eventDispatcher
     * @param \Taxcloud\Magento2\Model\Gateway\RetryPolicy $retryPolicy
     * @param \Taxcloud\Magento2\Model\Logging\GatewayLogger $logger
     */
    public function __construct(
        TaxcloudConfig $config,
        SoapGateway $soapGateway,
        RequestBuilder $requestBuilder,
        ResponseMapper $responseMapper,
        ResultCache $resultCache,
        \Taxcloud\Magento2\Model\Certificate\SoapCertificateGateway $certificateGateway,
        \Taxcloud\Magento2\Model\Certificate\CertificateResolver $certificateResolver,
        MagentoTaxFallback $magentoTaxFallback,
        GatewayEventDispatcher $eventDispatcher,
        RetryPolicy $retryPolicy,
        GatewayLogger $logger
    ) {
        $this->config = $config;
        $this->soapGateway = $soapGateway;
        $this->requestBuilder = $requestBuilder;
        $this->responseMapper = $responseMapper;
        $this->resultCache = $resultCache;
        $this->certificateGateway = $certificateGateway;
        $this->certificateResolver = $certificateResolver;
        $this->magentoTaxFallback = $magentoTaxFallback;
        $this->eventDispatcher = $eventDispatcher;
        $this->retryPolicy = $retryPolicy;
        $this->tclogger = $logger;
    }

    /**
     * @inheritDoc
     */
    public function listCertificates($customerIdentity, $store = null)
    {
        return $this->certificateGateway->listCertificates($customerIdentity, $store);
    }

    /**
     * @inheritDoc
     */
    public function createCertificate($customerIdentity, array $data, $store = null)
    {
        return $this->certificateGateway->createCertificate($customerIdentity, $data, $store);
    }

    /**
     * @inheritDoc
     */
    public function deleteCertificate($certificateId, $customerIdentity, $store = null)
    {
        $this->certificateGateway->deleteCertificate($certificateId, $customerIdentity, $store);
    }

    /**
     * Build the option array passed to the SoapClient constructor.
     *
     * - connection_timeout: caps how long we wait to establish the connection.
     * - stream_context http/ssl timeout: caps the read so a slow response
     *   doesn't hang the checkout thread for default_socket_timeout (~60s).
     * - cache_wsdl => WSDL_CACHE_BOTH: cache the WSDL in memory and on disk so
     *   we don't refetch api.taxcloud.net's WSDL on every client construction.
     *
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store
     * @return array
     */
    public function buildSoapOptions($store = null)
    {
        return $this->soapGateway->buildSoapOptions($store);
    }

    /**
     * Get SoapClient for a store's transport configuration
     *
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store
     * @return \SoapClient
     */
    public function getClient($store = null)
    {
        return $this->soapGateway->getClient($store);
    }

    /**
     * Return whether a SOAP failure represents a connection or read timeout,
     * based on its fault code and message.
     *
     * @param Throwable $e
     * @return bool
     */
    public function isTimeoutError(Throwable $e)
    {
        return $this->retryPolicy->isTimeoutError($e);
    }

    /**
     * Execute a SOAP call, retrying up to $maxRetries times on transient faults.
     *
     * Timeouts are rethrown immediately and never retried. Any other fault is
     * retried after a short backoff until $maxRetries is exhausted, then the
     * final exception is rethrown so each call site's existing error handling
     * (Magento fallback / return false) still applies.
     *
     * Non-idempotent operations pass
     * {@see \Taxcloud\Magento2\Model\Gateway\RetryPolicy::isRetryableForNonIdempotent()}
     * as $isRetryable to narrow that to failures that never reached TaxCloud.
     *
     * @param callable      $call
     * @param int           $maxRetries  Retries after the initial attempt (default 1)
     * @param string        $operation   Label for the Advanced-mode timing record
     * @param callable|null $isRetryable fn(Throwable): bool, overriding the default rule
     * @return mixed
     */
    public function callSoapWithRetry(
        callable $call,
        $maxRetries = 1,
        $operation = 'SOAP',
        ?callable $isRetryable = null
    ) {
        $start = microtime(true);
        try {
            return $this->retryPolicy->execute($call, $maxRetries, $isRetryable);
        } finally {
            $this->tclogger->debug(
                sprintf('%s round-trip took %.0f ms (including retries)', $operation, (microtime(true) - $start) * 1000)
            );
        }
    }

    /**
     * Look up tax using TaxCloud web services
     * @param $items
     * @param $shipping
     * @param $quote
     * @return array
     */
    public function lookupTaxes($itemsByType, $shippingAssignment, $quote)
    {
        // All config (credentials, TICs, cache, fallback, logging) resolves
        // against the quote's store, not the ambient request store.
        $storeId = $quote->getStoreId();
        $this->tclogger->setStore($storeId);
        $this->tclogger->beginOperation('lookup', $quote->getId(), $quote->getReservedOrderId());

        $this->tclogger->info('Calling lookupTaxes (v1 SOAP)');
        $this->tclogger->debug(
            'lookupTaxes context: store=' . $storeId . ', quote=' . ($quote->getId() ?: '(new)')
        );

        $result = [self::ITEM_TYPE_PRODUCT => [], self::ITEM_TYPE_SHIPPING => 0];

        // Quote::getCustomer() is declared as ExtensibleDataInterface but always
        // returns a customer here; narrowing it once keeps the certificate and
        // request-building calls below honestly typed.
        /** @var \Magento\Customer\Api\Data\CustomerInterface|null $customer */
        $customer = $quote->getCustomer();

        // Typed as core types it (CommonTaxCollector::mapAddress): a shipping
        // assignment's address is the concrete quote address, which is what
        // the request builder needs.
        /** @var \Magento\Quote\Model\Quote\Address $address */
        $address = $shippingAssignment->getShipping()->getAddress();
        if (!$address || !$address->getPostcode()) {
            $this->tclogger->info('No address, returning 0');
            return $result;
        }
        // Forget the previous pricing's destination until this one is known.
        TaxDestination::record($quote, null);
        $destinationPostcode = $address->getPostcode();
        $parsedZip = PostalCodeParser::parse($destinationPostcode);
        
        // Validate the parsed ZIP code
        if (!PostalCodeParser::isValid($parsedZip)) {
            $this->tclogger->warning('Invalid ZIP code format: ' . $destinationPostcode);
            return $result;
        }
        
        $destination = $this->requestBuilder->buildLookupDestination($address, $parsedZip);

        if ($address->getCountryId() !== 'US') {
            $this->tclogger->info('Not US, returning 0');
            return $result;
        }

        if ($address->getRegionId() == 0) {
            $this->tclogger->info('No region, returning 0');
            return $result;
        }

        // The cart-page estimator saves no street or city. TaxCloud prices by
        // state and ZIP, so a placeholder yields a ZIP-level estimate.
        if (EstimateAddress::isPartial($address)) {
            $this->tclogger->info(EstimateAddress::LOG_MESSAGE);
            $destination = EstimateAddress::fill($destination);
        }

        $keyedAddressItems = [];
        // Typed as core types them (CommonTaxCollector::processProductItems):
        // a shipping assignment's items are quote items, and the accessor
        // below lives on AbstractItem rather than CartItemInterface.
        /** @var \Magento\Quote\Model\Quote\Item\AbstractItem $item */
        foreach ($shippingAssignment->getItems() as $item) {
            // Skip composite child lines with no tax calculation id (null array
            // key is a PHP 8 deprecation, fatal in developer mode).
            $taxCalculationItemId = $item->getTaxCalculationItemId();
            if ($taxCalculationItemId === null) {
                continue;
            }
            $keyedAddressItems[$taxCalculationItemId] = $item;
        }

        $built = $this->requestBuilder->buildLookupCartItems($itemsByType, $keyedAddressItems, $address, $storeId);
        $cartItems = $built['cartItems'];
        $indexedItems = $built['indexedItems'];

        if (count($cartItems) === 0) {
            $this->tclogger->info('No cart items, returning 0');
            return $result;
        }

        // One resolver for both transports: eligibility, precedence and the
        // ownership check that TaxCloud does not perform live here, not twice
        // over in two lookup paths. `taxcloud_cert` is the explicitly attached
        // certificate — untrusted like any other inbound identifier, and
        // honoured only if it turns out to be this customer's.
        $resolvedCertificate = $this->certificateResolver->resolve(
            $customer,
            $destination['State'],
            $storeId
        );
        $certificateID = $resolvedCertificate ? $resolvedCertificate->getCertificateId() : null;

        $origin = $this->requestBuilder->buildOrigin($storeId);
        if ($origin === null) {
            $this->tclogger->error('Invalid origin address configuration - cannot proceed with tax calculation');
            return $result;
        }

        $params = $this->requestBuilder->buildLookupParams(
            $customer,
            $quote,
            $cartItems,
            $origin,
            $destination,
            $certificateID
        );

        // Call before event (observers may modify $params, e.g. address verification)
        $params = $this->eventDispatcher->dispatchBefore('taxcloud_lookup_before', $params, [
            'customer' => $customer,
            'address' => $address,
            'quote' => $quote,
            'itemsByType' => $itemsByType,
            'shippingAssignment' => $shippingAssignment,
        ]);

        // The order is filed against the destination this pricing used.
        TaxDestination::record($quote, $params['destination'] ?? null);

        // check cache (use post-observer params so cache key matches what we send to TaxCloud)
        $cacheResult = $this->resultCache->getLookup($params, $indexedItems, $storeId);
        $staleCacheResult = null;
        if ($cacheResult) {
            // Capture files the latest Lookup TaxCloud received for this cart,
            // so a cached answer is only applied while it is that Lookup.
            if ($this->resultCache->isLatestLookup($params, $storeId)) {
                $this->tclogger->info('Using Cache');
                $quote->setData(LookupSource::QUOTE_KEY, LookupSource::CACHE);
                return $cacheResult;
            }
            $this->tclogger->info(
                'Cached answer is not the latest lookup TaxCloud holds for this cart; '
                . 'looking up again so the order is filed with the tax it is charged'
            );
            $staleCacheResult = $cacheResult;
        }

        $client = $this->getClient($storeId);

        if (!$client) {
            $this->tclogger->error('Error encountered during lookupTaxes: Cannot get SoapClient');
            if ($staleCacheResult !== null) {
                return $this->useStaleCacheResult($staleCacheResult, $quote);
            }
            return $result;
        }

        // Call the TaxCloud web service

        $this->tclogger->info('Calling lookupTaxes LIVE API (v1 SOAP)');
        $this->tclogger->debug('lookupTaxes PARAMS: ' . $this->toLogJson($this->redactParamsForLog($params)));

        try {
            $lookupResponse = $this->callSoapWithRetry(function () use ($client, $params) {
                return $client->lookup($params);
            }, 1, 'lookupTaxes');
        } catch (Throwable $e) {
            $this->tclogger->error('Error encountered during lookupTaxes: ' . $e->getMessage());
            $this->logSoapTrace($client, 'lookupTaxes', $storeId);

            if ($staleCacheResult !== null) {
                return $this->useStaleCacheResult($staleCacheResult, $quote);
            }

            return $this->lookupFallback(
                $itemsByType,
                $shippingAssignment,
                $quote,
                $storeId,
                $result,
                $certificateID,
                'TaxCloud lookup failed, falling back to Magento tax rates'
            );
        }

        $this->logSoapTrace($client, 'lookupTaxes', $storeId);

        // Force into array
        $lookupResponse = $this->responseMapper->toArray($lookupResponse);

        $this->tclogger->debug('lookupTaxes RESPONSE: ' . $this->toLogJson($lookupResponse));

        $lookupResult = $lookupResponse['LookupResult'];

        // Call after event
        $lookupResult = $this->eventDispatcher->dispatchAfter('taxcloud_lookup_after', $lookupResult, [
            'customer' => $customer,
            'address' => $address,
            'quote' => $quote,
            'itemsByType' => $itemsByType,
            'shippingAssignment' => $shippingAssignment,
        ]);

        if ($lookupResult['ResponseType'] == 'OK' || $lookupResult['ResponseType'] == 'Informational') {
            $cartItemResponse = $lookupResult['CartItemsResponse']['CartItemResponse'];
            
            if (empty($cartItemResponse)) {
                $this->tclogger->warning('CartItemResponse is empty, skipping tax calculation');
                return $result;
            }
            $this->responseMapper->applyCartItemResponses(
                $cartItemResponse,
                $cartItems,
                $indexedItems,
                $result
            );

            $this->tclogger->info(
                'Caching lookupTaxes result for ' . $this->resultCache->getLookupLifetime($storeId)
                . 's (capped at the store\'s next local midnight)'
            );
            $this->resultCache->saveLookup($params, $result, $indexedItems, $storeId);
            $this->resultCache->markLatestLookup($params, $storeId);
            $quote->setData(LookupSource::QUOTE_KEY, LookupSource::LIVE);

            return $result;
        } else {
            $this->tclogger->error(
                'Error encountered during lookupTaxes: '
                . ($lookupResult['Messages']['ResponseMessage']['Message'] ?? 'non-OK response')
            );
            $this->tclogger->debug($this->toLogJson($lookupResult));

            if ($staleCacheResult !== null) {
                return $this->useStaleCacheResult($staleCacheResult, $quote);
            }

            return $this->lookupFallback(
                $itemsByType,
                $shippingAssignment,
                $quote,
                $storeId,
                $result,
                $certificateID,
                'TaxCloud lookup returned error response, falling back to Magento tax rates'
            );
        }
    }

    /**
     * A live Lookup sent because the cached answer was not the cart's latest
     * failed: keep charging the cached TaxCloud answer rather than falling
     * back to Magento's rates or no tax. TaxCloud may then file a different
     * Lookup for this cart, which the warning makes visible.
     *
     * @param array $cached
     * @param \Magento\Quote\Model\Quote $quote
     * @return array
     */
    private function useStaleCacheResult(array $cached, $quote)
    {
        $quote->setData(LookupSource::QUOTE_KEY, LookupSource::CACHE);
        $this->tclogger->warning(
            'TaxCloud lookup failed; using the cached answer for this cart, '
            . 'which may not be the lookup TaxCloud files at capture'
        );

        return $cached;
    }

    /**
     * Resolve a failed lookup: no tax when a certificate exempts the cart,
     * otherwise Magento's native tax rates when the store has fallback
     * enabled, the zero result otherwise (REST parity).
     *
     * The certificate check comes first because Magento's rates know nothing
     * of certificates — only the customer tax class — so falling back would
     * tax a customer TaxCloud was about to exempt, while the order still
     * recorded the certificate.
     *
     * @param array $itemsByType
     * @param \Magento\Quote\Api\Data\ShippingAssignmentInterface $shippingAssignment
     * @param \Magento\Quote\Model\Quote $quote
     * @param int|string|null $storeId
     * @param array $zeroResult
     * @param string|null $certificateID The certificate the failed request carried
     * @param string $fallbackMessage Logged when falling back to Magento rates
     * @return array
     */
    private function lookupFallback(
        $itemsByType,
        $shippingAssignment,
        $quote,
        $storeId,
        array $zeroResult,
        ?string $certificateID,
        string $fallbackMessage
    ) {
        if ($certificateID !== null) {
            $this->tclogger->warning(
                'TaxCloud lookup failed; certificate ' . $certificateID
                . ' is applied, so charging no tax instead of Magento tax rates'
            );
            return $zeroResult;
        }

        if ($this->config->isFallbackToMagentoEnabled($storeId)) {
            $this->tclogger->warning($fallbackMessage);
            return $this->magentoTaxFallback->calculate($itemsByType, $shippingAssignment, $quote);
        }

        return $zeroResult;
    }

    /**
     * Authorized with capture using TaxCloud web services
     * This represents the combination of the Authorized and Captured process in one step. You can
     * also make these calls separately if you use a two stepped commit.
     * @param $order
     * @return bool
     */
    public function authorizeCapture($order, $completedAt = null)
    {
        $storeId = $order->getStoreId();
        $this->tclogger->setStore($storeId);
        $this->tclogger->beginOperation('capture', $order->getQuoteId(), $order->getIncrementId());

        $this->tclogger->info('Calling authorizeCapture (v1 SOAP) for order ' . $order->getIncrementId());

        $client = $this->getClient($storeId);

        if (!$client) {
            $this->tclogger->error('Error encountered during authorizeCapture: Cannot get SoapClient');
            return false;
        }

        $params = $this->requestBuilder->buildAuthorizeCaptureParams($order, null, $completedAt);

        // Call before event
        $params = $this->eventDispatcher->dispatchBefore('taxcloud_authorized_with_capture_before', $params, [
            'order' => $order,
        ]);

        $this->tclogger->debug('authorizedWithCapture PARAMS: ' . $this->toLogJson($this->redactParamsForLog($params)));

        try {
            $authorizedResponse = $this->callSoapWithRetry(function () use ($client, $params) {
                return $client->authorizedWithCapture($params);
            }, 1, 'authorizedWithCapture');
        } catch (Throwable $e) {
            $this->tclogger->error('Error encountered during authorizeCapture: ' . $e->getMessage());
            $this->logSoapTrace($client, 'authorizedWithCapture', $storeId);
            return false;
        }

        $this->logSoapTrace($client, 'authorizedWithCapture', $storeId);

        // Force into array
        $authorizedResponse = $this->responseMapper->toArray($authorizedResponse);

        $this->tclogger->debug('authorizedWithCapture RESPONSE: ' . $this->toLogJson($authorizedResponse));

        $authorizedResult = $authorizedResponse['AuthorizedWithCaptureResult'];

        // Call after event
        $authorizedResult = $this->eventDispatcher->dispatchAfter(
            'taxcloud_authorized_with_capture_after',
            $authorizedResult,
            ['order' => $order]
        );

        if ($authorizedResult['ResponseType'] != 'OK') {
            $respMsg = $authorizedResult['Messages']['ResponseMessage']['Message'];
            if ($this->isDuplicateCaptureMessage($respMsg)) {
                // Duplicate means the the previous call was good. Therefore, consider this to be good
                $this->tclogger->warning('Warning encountered during authorizeCapture: Duplicate transaction');
                return true;
            } else {
                $this->tclogger->error('Error encountered during authorizeCapture: ' . $respMsg);
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a failed capture means TaxCloud already has this order.
     *
     * TaxCloud refuses a repeat capture with more than one wording — the sale
     * may already be "marked as authorized" or already "captured", and which
     * one comes back depends on how far the first attempt got. Both mean the
     * same thing: the order is filed, so the capture succeeded, and reporting
     * failure instead leaves `taxcloud_captured` unset — which later makes a
     * cancellation skip its reversal, because the order looks as if it was
     * never captured.
     *
     * Deliberately tolerant on wording and strict on meaning, matching the v3
     * gateway ({@see \Taxcloud\Magento2\Model\Gateway\Rest\RestGateway::isDuplicateOrder()}):
     * an unrecognized failure stays a failure, because a missed capture can be
     * retried while a double-filed order cannot be silently undone.
     *
     * @param string $message TaxCloud's response message
     * @return bool
     */
    private function isDuplicateCaptureMessage($message)
    {
        return (bool) preg_match(
            '/already been (marked as authorized|captured)|duplicate/i',
            (string) $message
        );
    }

    /**
     * Return order using TaxCloud web services
     * @param $creditmemo
     * @return bool
     */
    public function returnOrder($creditmemo)
    {
        $order = $creditmemo->getOrder();
        $storeId = $order->getStoreId();
        $this->tclogger->setStore($storeId);
        $this->tclogger->beginOperation('refund', $order->getQuoteId(), $order->getIncrementId());

        // The refund observer runs before the credit memo is saved, so it
        // usually has no number yet; the order number always identifies it.
        $this->tclogger->info(
            'Calling returnOrder (v1 SOAP) for order ' . $order->getIncrementId()
            . ($creditmemo->getIncrementId() ? ' (credit memo ' . $creditmemo->getIncrementId() . ')' : '')
        );

        $client = $this->getClient($storeId);

        if (!$client) {
            $this->tclogger->error('Error encountered during returnOrder: Cannot get SoapClient');
            return false;
        }

        $returnCart = $this->requestBuilder->buildReturnCartItems($creditmemo);
        if ($returnCart['skip']) {
            $creditmemo->setData(RequestBuilder::RETURN_SKIPPED_KEY, $returnCart['skipReason']);
            return true;
        }
        $cartItems = $returnCart['cartItems'];
        $wasTaxOnlyRefund = $returnCart['wasTaxOnlyRefund'];

        // A memo carrying the CO Retail Delivery Fee (full returns only, per
        // the creditmemo total collector) reverses it as a cart line when
        // lines are sent — including the fee-only trailing memo, where the
        // fee line is the whole return — or via the no-cart-items flag when
        // the empty "return the remainder" form is used.
        $returnsRdf = (float) $creditmemo->getBaseTaxcloudRdfAmount() > 0;
        $cartItems = $this->requestBuilder->appendReturnedRdfLine(
            $cartItems,
            $creditmemo,
            $returnCart['feeOnly']
        );

        $params = $this->requestBuilder->buildReturnParams($order, $cartItems);
        $params['returnCoDeliveryFeeWhenNoCartItems'] = $returnsRdf && $cartItems === [];

        // Call before event
        $params = $this->eventDispatcher->dispatchBefore('taxcloud_returned_before', $params, [
            'order' => $order,
            'items' => $creditmemo->getAllItems(),
            'creditmemo' => $creditmemo,
        ]);

        // Ensure returnCoDeliveryFeeWhenNoCartItems is always present
        if (!isset($params['returnCoDeliveryFeeWhenNoCartItems'])) {
            $params['returnCoDeliveryFeeWhenNoCartItems'] = false;
        }

        $this->tclogger->debug('returnOrder PARAMS: ' . $this->toLogJson($this->redactParamsForLog($params)));

        // Ensure all required parameters are properly set for SOAP call
        $soapParams = [
            'apiLoginID' => $params['apiLoginID'],
            'apiKey' => $params['apiKey'],
            'orderID' => $params['orderID'],
            'cartItems' => $params['cartItems'],
            'returnedDate' => $params['returnedDate'],
            'returnCoDeliveryFeeWhenNoCartItems' => $params['returnCoDeliveryFeeWhenNoCartItems']
        ];

        $this->tclogger->debug('returnOrder SOAP PARAMS: ' . $this->toLogJson($this->redactParamsForLog($soapParams)));

        try {
            // Returned is not idempotent in SOAP v1 — only retry a failure that
            // never reached TaxCloud, or the refund gets booked twice.
            $returnResponse = $this->callSoapWithRetry(function () use ($client, $soapParams) {
                return $client->Returned($soapParams);
            }, 1, 'Returned', [$this->retryPolicy, 'isRetryableForNonIdempotent']);
        } catch (Throwable $e) {
            $this->tclogger->error('Error encountered during returnOrder: ' . $e->getMessage());
            $this->tclogger->debug(
                'SOAP parameters that failed: ' . $this->toLogJson($this->redactParamsForLog($soapParams))
            );
            $this->logSoapTrace($client, 'Returned', $storeId);
            return false;
        }

        $this->logSoapTrace($client, 'Returned', $storeId);

        // Force into array
        $returnResponse = $this->responseMapper->toArray($returnResponse);

        $this->tclogger->debug('returnOrder RESPONSE: ' . $this->toLogJson($returnResponse));

        $returnResult = $returnResponse['ReturnedResult'];

        // Call after event
        $returnResult = $this->eventDispatcher->dispatchAfter('taxcloud_returned_after', $returnResult, [
            'order' => $order,
            'items' => $creditmemo->getAllItems(),
            'creditmemo' => $creditmemo,
        ]);

        if (!$returnResult || $returnResult['ResponseType'] != 'OK') {
            $errorMessage = 'Unknown error';
            if ($returnResult && isset($returnResult['Messages']['ResponseMessage']['Message'])) {
                $errorMessage = $returnResult['Messages']['ResponseMessage']['Message'];
            }
            $this->tclogger->error('Error encountered during returnOrder: ' . $errorMessage);
            return false;
        }

        // Re-create order as exempt in TaxCloud for nexus tracking (isExempt=true).
        if ($wasTaxOnlyRefund) {
            if ($this->lookupForOrderExempt($order, $client)) {
                $exemptCartId = $order->getIncrementId() . '-exempt';
                if (!$this->authorizeCaptureWithCartId($order, $exemptCartId, $client)) {
                    $this->tclogger->warning('returnOrder: re-create as exempt capture failed; return was successful');
                }
            } else {
                $this->tclogger->warning('returnOrder: re-create as exempt lookup failed; return was successful');
            }
        }

        return true;
    }

    /**
     * Get order details from TaxCloud (OrderDetails API).
     * Returns OrderDetailsResult with LookupDate, AuthorizedDate, CapturedDate, ReturnedDate, etc.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return array|null OrderDetailsResult as array, or null on failure / order not found
     */
    public function getOrderDetails($order)
    {
        $storeId = $order->getStoreId();
        $this->tclogger->setStore($storeId);
        $this->tclogger->beginOperation('order_details', $order->getQuoteId(), $order->getIncrementId());

        $this->tclogger->info('Calling getOrderDetails (v1 SOAP) for order ' . $order->getIncrementId());

        $client = $this->getClient($storeId);
        if (!$client) {
            $this->tclogger->error('Error in getOrderDetails: Cannot get SoapClient');
            return null;
        }

        $params = $this->requestBuilder->buildOrderDetailsParams($order);
        $this->tclogger->debug('getOrderDetails PARAMS: ' . $this->toLogJson($this->redactParamsForLog($params)));

        try {
            $response = $client->OrderDetails($params);
        } catch (Throwable $e) {
            $this->tclogger->error('getOrderDetails failed: ' . $e->getMessage());
            $this->logSoapTrace($client, 'OrderDetails', $storeId);
            return null;
        }

        $this->logSoapTrace($client, 'OrderDetails', $storeId);
        $this->tclogger->debug(
            'getOrderDetails RESPONSE: ' . $this->toLogJson($this->responseMapper->toArray($response))
        );

        $response = $this->responseMapper->toArray($response);
        if (empty($response['OrderDetailsResult'])) {
            return null;
        }

        $result = $response['OrderDetailsResult'];
        if (isset($result['ResponseType']) && $result['ResponseType'] !== 'OK') {
            // Report what TaxCloud actually said. A caller that cannot confirm the
            // capture skips the Returned call entirely, so without the message a
            // silently unreversed order looks identical to one that was never
            // captured in the first place.
            $errorMessage = 'Unknown error';
            if (isset($result['Messages']['ResponseMessage']['Message'])) {
                $errorMessage = $result['Messages']['ResponseMessage']['Message'];
            }
            $this->tclogger->error(
                'getOrderDetails returned non-OK for order ' . $order->getIncrementId() . ': '
                . ($result['ResponseType'] ?? 'unknown') . ' - ' . $errorMessage
            );
            return null;
        }

        return $result;
    }

    /**
     * Return canceled order using TaxCloud web services (no invoice; reverses capture)
     * @param $order
     * @return bool
     */
    public function returnOrderCancellation($order)
    {
        $storeId = $order->getStoreId();
        $this->tclogger->setStore($storeId);
        $this->tclogger->beginOperation('cancel', $order->getQuoteId(), $order->getIncrementId());

        $this->tclogger->info('Calling returnOrderCancellation (v1 SOAP) for order ' . $order->getIncrementId());

        $client = $this->getClient($storeId);

        if (!$client) {
            $this->tclogger->error('Error encountered during returnOrderCancellation: Cannot get SoapClient');
            return false;
        }

        $cartItems = $this->requestBuilder->buildCartItemsFromOrder($order);

        if (empty($cartItems)) {
            $this->tclogger->warning('returnOrderCancellation: no cart items for order ' . $order->getIncrementId());
            return false;
        }

        $params = $this->requestBuilder->buildReturnParams($order, $cartItems);

        // Call before event
        $params = $this->eventDispatcher->dispatchBefore('taxcloud_returned_before', $params, [
            'order' => $order,
            'items' => $order->getAllVisibleItems(),
            'creditmemo' => null,
        ]);

        // Ensure returnCoDeliveryFeeWhenNoCartItems is always present
        if (!isset($params['returnCoDeliveryFeeWhenNoCartItems'])) {
            $params['returnCoDeliveryFeeWhenNoCartItems'] = false;
        }

        $this->tclogger->debug(
            'returnOrderCancellation PARAMS: ' . $this->toLogJson($this->redactParamsForLog($params))
        );

        // Ensure all required parameters are properly set for SOAP call
        $soapParams = [
            'apiLoginID' => $params['apiLoginID'],
            'apiKey' => $params['apiKey'],
            'orderID' => $params['orderID'],
            'cartItems' => $params['cartItems'],
            'returnedDate' => $params['returnedDate'],
            'returnCoDeliveryFeeWhenNoCartItems' => $params['returnCoDeliveryFeeWhenNoCartItems']
        ];

        $this->tclogger->debug(
            'returnOrderCancellation SOAP PARAMS: ' . $this->toLogJson($this->redactParamsForLog($soapParams))
        );

        try {
            // Returned is not idempotent in SOAP v1 — see returnOrder().
            $returnResponse = $this->callSoapWithRetry(function () use ($client, $soapParams) {
                return $client->Returned($soapParams);
            }, 1, 'Returned', [$this->retryPolicy, 'isRetryableForNonIdempotent']);
        } catch (Throwable $e) {
            $this->tclogger->error('Error encountered during returnOrderCancellation: ' . $e->getMessage());
            $this->tclogger->debug(
                'SOAP parameters that failed: ' . $this->toLogJson($this->redactParamsForLog($soapParams))
            );
            $this->logSoapTrace($client, 'Returned', $storeId);
            return false;
        }

        $this->logSoapTrace($client, 'Returned', $storeId);

        // Force into array
        $returnResponse = $this->responseMapper->toArray($returnResponse);

        $this->tclogger->debug('returnOrderCancellation RESPONSE: ' . $this->toLogJson($returnResponse));

        $returnResult = $returnResponse['ReturnedResult'];

        // Call after event
        $returnResult = $this->eventDispatcher->dispatchAfter('taxcloud_returned_after', $returnResult, [
            'order' => $order,
            'items' => $order->getAllVisibleItems(),
            'creditmemo' => null,
        ]);

        if (!$returnResult || $returnResult['ResponseType'] != 'OK') {
            $errorMessage = 'Unknown error';
            if ($returnResult && isset($returnResult['Messages']['ResponseMessage']['Message'])) {
                $errorMessage = $returnResult['Messages']['ResponseMessage']['Message'];
            }
            $this->tclogger->error('Error encountered during returnOrderCancellation: ' . $errorMessage);
            return false;
        }

        return true;
    }

    /**
     * Look up order as exempt using a new cart ID in preparation for exempt re-create.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param \SoapClient $client
     * @return bool
     */
    private function lookupForOrderExempt($order, $client)
    {
        $storeId = $order->getStoreId();
        $cartItems = $this->requestBuilder->buildCartItemsFromOrder($order);
        if (empty($cartItems)) {
            return false;
        }
        $destination = $this->requestBuilder->buildDestinationFromOrder($order);
        if ($destination === null) {
            $this->tclogger->warning('returnOrder: no valid shipping address for exempt lookup');
            return false;
        }
        if (!$this->requestBuilder->hasTaxedDestination($order)) {
            $destination = $this->verifyOrderDestination($order, $destination);
        }
        $origin = $this->requestBuilder->buildOrigin($storeId);
        if ($origin === null) {
            return false;
        }
        $params = $this->requestBuilder->buildExemptLookupParams($order, $cartItems, $destination, $origin);
        $this->tclogger->debug('exempt lookup PARAMS: ' . $this->toLogJson($this->redactParamsForLog($params)));
        try {
            $lookupResponse = $client->lookup($params);
        } catch (Throwable $e) {
            $this->tclogger->error('returnOrder: exempt lookup failed: ' . $e->getMessage());
            $this->logSoapTrace($client, 'exempt lookup', $storeId);
            return false;
        }
        $this->logSoapTrace($client, 'exempt lookup', $storeId);
        $lookupResponse = $this->responseMapper->toArray($lookupResponse);
        $result = isset($lookupResponse['LookupResult']) ? $lookupResponse['LookupResult'] : [];
        $responseType = isset($result['ResponseType']) ? $result['ResponseType'] : '';
        return $responseType === 'OK' || $responseType === 'Informational';
    }

    /**
     * Verify an order's own address the way its checkout lookup was verified,
     * for an order that carries no record of the destination it was taxed at
     * (placed before that was recorded, or priced outside the request that
     * placed it). Verification answers are cached, so an address verified at
     * checkout is normally answered without a call. Any failure keeps the
     * address as entered.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param array $destination v1-shaped destination from the order's address
     * @return array
     */
    private function verifyOrderDestination($order, array $destination)
    {
        $storeId = $order->getStoreId();
        if (!$this->config->isVerifyAddressEnabled($storeId)
            || EstimateAddress::isEstimate($destination)
            || ($destination['Country'] ?? RequestBuilder::COUNTRY_US) !== RequestBuilder::COUNTRY_US
        ) {
            return $destination;
        }

        $this->tclogger->info(
            'Order ' . $order->getIncrementId() . ' has no recorded tax destination; verifying its address'
        );
        try {
            $verified = $this->verifyAddress($destination, $storeId);
        } catch (Throwable $e) {
            $this->tclogger->warning('verifyAddress threw exception, using the order address as entered');
            return $destination;
        }

        return is_array($verified) && $verified !== []
            ? TaxDestination::mergeVerified($destination, $verified)
            : $destination;
    }

    /**
     * Call AuthorizedWithCapture for the order using the given cart ID.
     *
     * @param \Magento\Sales\Model\Order $order
     * @param string $cartId
     * @param \SoapClient $client
     * @return bool
     */
    private function authorizeCaptureWithCartId($order, $cartId, $client)
    {
        $storeId = $order->getStoreId();
        $params = $this->requestBuilder->buildAuthorizeCaptureParams($order, $cartId);
        $this->tclogger->debug(
            'exempt authorizedWithCapture PARAMS: ' . $this->toLogJson($this->redactParamsForLog($params))
        );
        try {
            $response = $client->authorizedWithCapture($params);
        } catch (Throwable $e) {
            $this->tclogger->error('returnOrder: authorizeCapture failed: ' . $e->getMessage());
            $this->logSoapTrace($client, 'exempt authorizedWithCapture', $storeId);
            return false;
        }
        $this->logSoapTrace($client, 'exempt authorizedWithCapture', $storeId);
        $response = $this->responseMapper->toArray($response);
        $result = isset($response['AuthorizedWithCaptureResult']) ? $response['AuthorizedWithCaptureResult'] : [];
        return (isset($result['ResponseType']) ? $result['ResponseType'] : '') === 'OK';
    }

    /**
     * Verify address using TaxCloud web services.
     *
     * Verification is best-effort: on any failure the caller keeps the address
     * as entered. Every outcome is remembered (see
     * {@see ResultCache::getVerification()}), so an address TaxCloud cannot
     * verify is sent once, not on every totals pass, and a failed call is not
     * retried.
     *
     * @param array $address
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store Store whose TaxCloud config applies
     * @return bool|array
     */
    public function verifyAddress($address, $store = null)
    {
        $this->tclogger->setStore($store);
        // Runs nested inside a lookup (the address observer): keep its context.
        $this->tclogger->continueOperation('verify_address');

        $this->tclogger->info('Calling verifyAddress (v1 SOAP)');

        $address = (array) $address;
        $account = (string) $this->config->getApiId($store);

        // Keyed on the address as entered, before any observer edits the request.
        $cached = $this->resultCache->getVerification(ApiType::SOAP, $account, $address, $store);
        if ($cached === false) {
            $this->tclogger->info(
                'Using cached verifyAddress failure: this address could not be verified earlier, using it as entered'
            );
            return false;
        }
        if ($cached) {
            $this->tclogger->info('Using Cache');
            return $cached;
        }

        $params = $this->requestBuilder->buildVerifyAddressParams($address, $store);

        $client = $this->getClient($store);

        if (!$client) {
            $this->tclogger->error('Error encountered during verifyAddress: Cannot get SoapClient');
            $this->rememberVerifyFailure($account, $address, false, $store);
            return false;
        }

        // Call before event

        $params = $this->eventDispatcher->dispatchBefore('taxcloud_verify_address_before', $params);

        // Call the TaxCloud web service

        $this->tclogger->info('Calling verifyAddress LIVE API (v1 SOAP)');
        $this->tclogger->debug('verifyAddress PARAMS: ' . $this->toLogJson($this->redactParamsForLog($params)));

        try {
            // No retry: the lookup goes ahead with the address as entered anyway.
            $verifyResponse = $this->callSoapWithRetry(function () use ($client, $params) {
                return $client->verifyAddress($params);
            }, 0, 'verifyAddress');
        } catch (Throwable $e) {
            $this->tclogger->error('Error encountered during verifyAddress: ' . $e->getMessage());
            $this->logSoapTrace($client, 'verifyAddress', $store);
            $this->rememberVerifyFailure($account, $address, false, $store);
            return false;
        }

        $this->logSoapTrace($client, 'verifyAddress', $store);

        // Force into array
        $verifyResponse = $this->responseMapper->toArray($verifyResponse);

        $this->tclogger->debug('verifyAddress RESPONSE: ' . $this->toLogJson($verifyResponse));

        $verifyResult = $verifyResponse['VerifyAddressResult'] ?? null;

        // Call after event
        $verifyResult = $this->eventDispatcher->dispatchAfter('taxcloud_verify_address_after', $verifyResult);

        if (!is_array($verifyResult) || !isset($verifyResult['ErrNumber'])) {
            $this->tclogger->warning('Error encountered during verifyAddress: response carries no result');
            $this->rememberVerifyFailure($account, $address, false, $store);
            return false;
        }

        if ($verifyResult['ErrNumber'] == 0) {
            $result = [
                'Address1' => $verifyResult['Address1'] ?? '',
                'Address2' => $verifyResult['Address2'] ?? '',
                'City' => $verifyResult['City'] ?? '',
                'State' => $verifyResult['State'] ?? '',
                'Zip5' => $verifyResult['Zip5'] ?? '',
                'Zip4' => $verifyResult['Zip4'] ?? '',
            ];

            $this->tclogger->info('Caching verifyAddress result for ' . $this->config->getCacheLifetime($store));
            $this->resultCache->saveVerification(ApiType::SOAP, $account, $address, $result, $store);

            return $result;
        }

        $this->tclogger->warning(
            'Error encountered during verifyAddress: ' . ($verifyResult['ErrDescription'] ?? '')
        );
        $this->rememberVerifyFailure($account, $address, true, $store);
        return false;
    }

    /**
     * Remember a failed verification and log for how long.
     *
     * @param string $account
     * @param array  $address    Address as entered
     * @param bool   $definitive TaxCloud answered that the address cannot be verified
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store
     * @return void
     */
    private function rememberVerifyFailure(string $account, array $address, bool $definitive, $store)
    {
        $ttl = $this->resultCache->saveVerificationFailure(ApiType::SOAP, $account, $address, $definitive, $store);
        $this->tclogger->info(
            $ttl > 0
                ? 'Caching verifyAddress failure for ' . $ttl . ' s'
                : 'Remembering verifyAddress failure for the rest of this request'
        );
    }

    /**
     * Placeholder substituted for credential values in log output.
     */
    public const REDACTED_PLACEHOLDER = LogRedactor::PLACEHOLDER;

    /**
     * Return a copy of a SOAP params array with TaxCloud credentials masked
     * so they are not written to var/log/taxcloud.log.
     *
     * Keys (apiLoginID, apiKey) are preserved so operators can still confirm
     * the fields were sent; their values are replaced with REDACTED_PLACEHOLDER.
     *
     * @param array $params
     * @return array
     */
    public function redactParamsForLog(array $params)
    {
        return LogRedactor::redactArray($params);
    }

    /**
     * A SOAP params array or response object as one line of JSON.
     *
     * One record per line is what makes the log greppable: a multi-line
     * print_r dump carries the correlation context only on its last line, so a
     * search for the order number misses the dump itself. JSON is also what
     * the v3 REST transport logs, so both transports read and parse alike.
     *
     * @param mixed $value
     * @return string
     */
    private function toLogJson($value)
    {
        $json = json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR
                | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return $json === false ? '[unloggable value]' : $json;
    }

    /**
     * Collapse a multi-line wire trace (HTTP headers, XML) onto one line.
     *
     * @param string|null $text
     * @return string
     */
    private function oneLine($text)
    {
        return (string) preg_replace('/\s*\R\s*/', ' | ', trim((string) $text));
    }

    /**
     * Log the raw SOAP wire traffic of the client's most recent call at debug
     * level (Advanced mode only), credentials redacted.
     *
     * The client only buffers wire traffic when it was constructed with
     * trace=true (see SoapGateway::buildSoapOptions, also Advanced-gated);
     * otherwise the trace getters return null/empty and nothing is logged.
     * Safe to call in catch blocks — after a fault the buffers still hold
     * whatever was sent and received last.
     *
     * @param \SoapClient|object $client
     * @param string $operation
     * @param int|string|\Magento\Store\Api\Data\StoreInterface|null $store
     * @return void
     */
    private function logSoapTrace($client, $operation, $store = null)
    {
        if (!$this->config->isAdvancedLoggingEnabled($store)) {
            return;
        }
        if (!$client instanceof \SoapClient) {
            return;
        }

        $requestHeaders = $client->__getLastRequestHeaders();
        if ($requestHeaders) {
            $this->tclogger->debug($operation . ' HTTP request headers: ' . $this->oneLine($requestHeaders));
        }
        $request = $client->__getLastRequest();
        if ($request) {
            $this->tclogger->debug(
                $operation . ' SOAP request XML: ' . $this->oneLine(LogRedactor::redactXml($request))
            );
        }
        $responseHeaders = $client->__getLastResponseHeaders();
        if ($responseHeaders) {
            $this->tclogger->debug($operation . ' HTTP response headers: ' . $this->oneLine($responseHeaders));
        }
        $response = $client->__getLastResponse();
        if ($response) {
            $this->tclogger->debug(
                $operation . ' SOAP response XML: ' . $this->oneLine(LogRedactor::redactXml($response))
            );
        }
    }
}
