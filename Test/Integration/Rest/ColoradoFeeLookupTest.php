<?php
/**
 * Taxcloud_Magento2
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 */

namespace Taxcloud\Magento2\Test\Integration\Rest;

use Magento\Directory\Model\RegionFactory;
use Monolog\Handler\TestHandler;
use Taxcloud\Magento2\Logger\Logger;
use Taxcloud\Magento2\Model\RetailDeliveryFee\FeeService;
use Taxcloud\Magento2\Test\Integration\IntegrationTestCase;

/**
 * A V3 REST lookup for a Colorado cart that carries the Retail Delivery Fee.
 *
 * TaxCloud echoes the fee line back in its answer. It maps to no product and
 * its tax stays out of sales tax; it must be skipped quietly, not reported as
 * an unknown line on every Colorado checkout.
 *
 * Integration because the fee line's presence and position in the request are
 * facts about the real totals collectors and request builder; only the v3
 * transport is recorded. The recorded answer taxes every line, the fee
 * included, so a fee tax leaking into the cart's tax would show.
 */
class ColoradoFeeLookupTest extends IntegrationTestCase
{
    private const RATE = 0.10;
    private const FEE = '0.31';

    /**
     * @var TestHandler|null
     */
    private $logHandler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installRestMock($this->restRespondersWith([
            'POST /carts' => $this->flatRateCartResponder(self::RATE),
        ]));
        $this->setScopedConfig('tax/taxcloud_settings/api_type', 'rest');
        $this->setScopedConfig('tax/taxcloud_settings/logging', '1');
        $this->setScopedConfig('tax/taxcloud_settings/co_rdf_enabled', '1');
        $this->setScopedConfig('tax/taxcloud_settings/co_rdf_amount', self::FEE);
        $this->setScopedConfig('tax/taxcloud_settings/co_rdf_delivery_methods', 'flatrate_flatrate');

        // Push onto the shared logger everyone already holds.
        $this->logHandler = new TestHandler();
        $this->get(Logger::class)->pushHandler($this->logHandler);
    }

    protected function tearDown(): void
    {
        if ($this->logHandler !== null) {
            $this->get(Logger::class)->popHandler();
            $this->logHandler = null;
        }
        parent::tearDown();
    }

    public function testTheEchoedFeeLineIsSkippedQuietly(): void
    {
        $region = $this->get(RegionFactory::class)->create()->loadByCode('CO', 'US');
        $quote = $this->buildQuoteWithTestProduct(1, [
            'street' => '1600 Broadway',
            'city' => 'Denver',
            'region_id' => (int) $region->getId(),
            'region' => 'Colorado',
            'postcode' => '80202',
        ]);

        // The last lookup is the one that priced the cart with its shipping
        // method, which is what makes it eligible for the fee.
        $lookups = $this->restMock()->callsTo('POST', '/carts');
        $this->assertNotEmpty($lookups, 'Precondition: the cart must have been priced over REST.');
        $cart = end($lookups)['body']['items'][0] ?? null;
        $this->assertNotNull($cart, 'Precondition: the cart must have been priced over REST.');
        $feeLines = array_values(array_filter(
            (array) ($cart['lineItems'] ?? []),
            static function (array $line): bool {
                return ($line['itemId'] ?? '') === FeeService::ITEM_ID;
            }
        ));
        $this->assertCount(1, $feeLines, 'Precondition: the fee line must ride the REST lookup.');

        $this->assertFalse(
            $this->logHandler->hasWarningThatContains('unknown index'),
            'The echoed fee line must not be reported as an unknown line.'
        );

        // The answer taxed the fee line too; none of that reaches the cart's tax.
        $address = $quote->getShippingAddress();
        $item = array_values($quote->getAllVisibleItems())[0];
        $expected = round((float) $item->getRowTotal() * self::RATE, 2)
            + round((float) $address->getShippingAmount() * self::RATE, 2);
        $this->assertEqualsWithDelta($expected, (float) $address->getTaxAmount(), 0.001);
        $this->assertSame(0.31, round((float) $address->getTaxcloudRdfAmount(), 2));
    }
}
