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
 * @copyright  2026 The Federal Tax Authority, LLC d/b/a TaxCloud
 * @license    http://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Taxcloud\Magento2\Test\Integration\Rest;

use Magento\Framework\DataObject;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Taxcloud\Magento2\Model\Config\Source\CaptureTrigger;
use Taxcloud\Magento2\Test\Integration\CanadianQuoteTrait;
use Taxcloud\Magento2\Test\Integration\IntegrationTestCase;
use Taxcloud\Magento2\Test\Integration\SeededCatalogTrait;

/**
 * DEV-7579: an order line records TaxCloud's rate as its tax percent.
 *
 * The collector sets the percent on the tax details, and Magento itself copies
 * it to the quote item and from there to the order item. The unit tests stub
 * that core step, so this places a real order and reads the saved order item:
 * that column is what an ERP connector syncs.
 *
 * The $10 seeded product at 8.25% is taxed $0.83 after rounding, which divides
 * back to 8.3%. Only TaxCloud's rate gives 8.25.
 */
class LineTaxPercentTest extends IntegrationTestCase
{
    use SeededCatalogTrait;
    use CanadianQuoteTrait;

    private const RATE = 0.0825;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installRestMock($this->restRespondersWith([
            'POST /carts' => $this->flatRateCartResponder(self::RATE),
        ]));
        $this->useRestTransport();
        $this->setCaptureTrigger(CaptureTrigger::ORDER_CREATION);
    }

    public function testThePlacedOrderItemRecordsTaxCloudsRate(): void
    {
        $order = $this->placeOrderAt($this->pricedQuote());

        $item = $this->productItem($this->reloadOrder($order));
        $this->assertEqualsWithDelta(
            0.83,
            (float) $item->getTaxAmount(),
            0.0001,
            'Precondition: the rounded tax must not divide back to the rate.'
        );
        $this->assertSame(
            8.25,
            (float) $item->getTaxPercent(),
            'The saved order item must carry TaxCloud\'s 8.25%, not the 8.3% the amount divides back to.'
        );

        $filed = $this->restMock()->firstBody('POST', '/orders');
        $this->assertNotNull($filed, 'The order must be filed with TaxCloud at placement.');
        $this->assertSame(
            self::RATE,
            $filed['lineItems'][0]['tax']['rate'],
            'The filed item line must carry TaxCloud\'s rate.'
        );
    }

    /**
     * A cart priced again from the cached answer records the same percent as
     * the live pricing did.
     */
    public function testACachedAnswerRecordsTheSameRate(): void
    {
        // The first pricing ran before the quote had an id, and the cart id is
        // part of the cache key, so price the saved cart once live first.
        $quote = $this->pricedQuote();
        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();
        $liveLookups = $this->restMock()->callCount('POST', '/carts');

        $quoteItem = $this->productQuoteItem($quote);
        $quoteItem->setTaxPercent(null);
        $quote->setTotalsCollectedFlag(false);
        $quote->collectTotals();

        $this->assertSame(
            $liveLookups,
            $this->restMock()->callCount('POST', '/carts'),
            'Precondition: the repricing must be served from the cache.'
        );
        $this->assertSame(8.25, (float) $quoteItem->getTaxPercent());

        $item = $this->productItem($this->reloadOrder($this->placeOrderAt($quote)));
        $this->assertSame(8.25, (float) $item->getTaxPercent());
    }

    private function pricedQuote(): Quote
    {
        $quote = $this->newGuestQuote();
        $product = $this->seededProduct(self::TEST_PRODUCT_SKU);
        $quote->addProduct($product, new DataObject($this->buyRequestFor($product, 1)));

        return $this->collectAndSaveQuote($quote);
    }

    private function placeOrderAt(Quote $quote): Order
    {
        $orderId = $this->get(CartManagementInterface::class)->placeOrder((int) $quote->getId());

        return $this->get(OrderRepositoryInterface::class)->get($orderId);
    }

    private function productQuoteItem(Quote $quote): Quote\Item
    {
        foreach ($quote->getAllVisibleItems() as $item) {
            if ($item->getSku() === self::TEST_PRODUCT_SKU) {
                return $item;
            }
        }
        $this->fail('The quote has no test product line.');
    }

    private function productItem(Order $order): Order\Item
    {
        foreach ($order->getAllVisibleItems() as $item) {
            if ($item->getSku() === self::TEST_PRODUCT_SKU) {
                return $item;
            }
        }
        $this->fail('The order has no test product line.');
    }
}
