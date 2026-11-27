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
 * @copyright  2025 The Federal Tax Authority, LLC d/b/a TaxCloud
 * @license    http://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 */

declare(strict_types=1);

namespace Taxcloud\Magento2\Test\Integration\Observer\Sales;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\CreditmemoFactory;
use Magento\Sales\Model\Service\CreditmemoService;
use Monolog\Handler\TestHandler;
use Taxcloud\Magento2\Logger\Logger;
use Taxcloud\Magento2\Model\Config\Source\CaptureTrigger;
use Taxcloud\Magento2\Test\Integration\IntegrationTestCase;

/**
 * Proves that creating a credit memo for an invoiced order fires
 * sales_order_creditmemo_refund, which Magento routes to
 * Observer\Sales\Refund, which calls Api::returnOrder() -> the Returned SOAP
 * operation — and that the cart items in the SOAP payload reflect the credit
 * memo's line items — and that an Adjustment Refund is never reported:
 * Magento refunds no tax on it, so TaxCloud must return none either.
 */
class RefundOnCreditmemoTest extends IntegrationTestCase
{
    /**
     * @var TestHandler|null
     */
    private $logHandler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installSoapMock();
        $this->setCaptureTrigger(CaptureTrigger::ORDER_CREATION);
        $this->setScopedConfig('tax/taxcloud_settings/logging', '1');

        // Observers cannot be substituted, so read what the refund observer
        // logged off the shared logger everyone already holds.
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

    public function testRefundObserverFiresOnCreditmemoCreation(): void
    {
        $soap = $this->soapClient();

        $order = $this->placeOrder();
        $this->payInvoice($order);

        // Capture + lookup/verify chatter is irrelevant to the refund assertion.
        $soap->resetCalls();

        $this->refundOrder($order);

        $this->assertSame(
            1,
            $soap->callCount('Returned'),
            'Creating a credit memo should call the Returned SOAP operation exactly once '
            . 'via Observer\\Sales\\Refund.'
        );

        $args = $soap->firstCallArgs('Returned');
        $this->assertSame(
            $order->getIncrementId(),
            $args['orderID'] ?? null,
            'The returned orderID should match the refunded order.'
        );

        $cartItems = $args['cartItems'] ?? [];
        $this->assertNotEmpty($cartItems, 'The Returned payload should carry the refunded line items.');

        $itemIds = array_column($cartItems, 'ItemID');
        $this->assertContains(
            self::TEST_PRODUCT_SKU,
            $itemIds,
            'The refunded product should appear in the Returned cart items.'
        );

        // Every line in the payload must correspond to a real order line
        // (the product) or the shipping pseudo-item — nothing spurious.
        foreach ($itemIds as $itemId) {
            $this->assertContains(
                $itemId,
                [self::TEST_PRODUCT_SKU, 'shipping'],
                "Unexpected ItemID '$itemId' in the Returned payload."
            );
        }

        $productLine = null;
        foreach ($cartItems as $item) {
            if (($item['ItemID'] ?? null) === self::TEST_PRODUCT_SKU) {
                $productLine = $item;
                break;
            }
        }
        $this->assertNotNull($productLine, 'Product line missing from Returned payload.');
        $this->assertEquals(
            1,
            $productLine['Qty'] ?? null,
            'The full credit memo refunds the single ordered unit.'
        );
    }

    /**
     * A credit memo with every quantity at 0, no shipping and only an
     * Adjustment Refund refunds no tax in Magento. Nothing is sent to
     * TaxCloud — in particular not the empty cart Returned reads as "return
     * the whole order" — and the outcome is logged as nothing to report.
     */
    public function testAdjustmentOnlyCreditmemoSendsNothing(): void
    {
        $order = $this->placeOrder('default', 2);
        $this->payInvoice($order);
        $this->soapClient()->resetCalls();

        $creditmemo = $this->refundWith($order, [
            'qtys' => $this->zeroQtys($order),
            'shipping_amount' => 0,
            'adjustment_positive' => 10,
        ]);

        $this->assertEqualsWithDelta(0.0, (float) $creditmemo->getTaxAmount(), 0.0001, 'Precondition: Magento refunds no tax.');
        $this->assertSame(
            0,
            $this->soapClient()->callCount('Returned'),
            'An adjustment-only credit memo must not reach TaxCloud.'
        );
        $this->assertTrue(
            $this->logHandler->hasInfoThatContains(
                'Refund for order ' . $order->getIncrementId() . ': nothing to report to TaxCloud'
            ),
            'The refund outcome must say nothing was reported, not that it was recorded.'
        );
        $this->assertFalse(
            $this->logHandler->hasInfoThatContains('Refund for order ' . $order->getIncrementId() . ' recorded in TaxCloud')
        );
    }

    /**
     * One unit refunded next to an Adjustment Refund: Returned carries that
     * unit at quantity 1 and nothing else — no fractional line from the
     * adjustment, no shipping that was not refunded.
     */
    public function testItemNextToAnAdjustmentReturnsOnlyTheItem(): void
    {
        $order = $this->placeOrder('default', 2);
        $this->payInvoice($order);
        $this->soapClient()->resetCalls();

        $orderItem = current($order->getAllVisibleItems());
        $this->refundWith($order, [
            'qtys' => [$orderItem->getId() => 1],
            'shipping_amount' => 0,
            'adjustment_positive' => 10,
        ]);

        $this->assertSame(1, $this->soapClient()->callCount('Returned'));
        $cartItems = (array) ($this->soapClient()->firstCallArgs('Returned')['cartItems'] ?? []);
        $this->assertCount(1, $cartItems, 'Only the refunded item may be returned.');
        $line = $cartItems[0];
        $this->assertSame(self::TEST_PRODUCT_SKU, $line['ItemID'] ?? null);
        $this->assertEquals(1, $line['Qty'] ?? null, 'The item comes back at its refunded quantity, not a fraction.');
    }

    /**
     * Every order item's quantity at 0, as the admin form submits it.
     *
     * @return array<int, int>
     */
    private function zeroQtys(Order $order): array
    {
        return array_fill_keys(
            array_map(static fn ($item) => (int) $item->getId(), $order->getAllItems()),
            0
        );
    }

    /**
     * Create and process (offline) a credit memo from admin-form data.
     *
     * @param array<string, mixed> $data
     */
    private function refundWith(Order $order, array $data): Creditmemo
    {
        $creditmemo = $this->get(CreditmemoFactory::class)->createByOrder($order, $data);
        $this->get(CreditmemoService::class)->refund($creditmemo, true);

        return $creditmemo;
    }
}
