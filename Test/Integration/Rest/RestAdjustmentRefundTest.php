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

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo;
use Magento\Sales\Model\Order\CreditmemoFactory;
use Magento\Sales\Model\Service\CreditmemoService;
use Taxcloud\Magento2\Model\Config\Source\CaptureTrigger;
use Taxcloud\Magento2\Test\Integration\IntegrationTestCase;

/**
 * Credit memos carrying an Adjustment Refund on a V3 REST store, through the
 * real refund observer and the recorded v3 transport.
 *
 * Magento refunds no tax on an adjustment, so the v3 refund must never be
 * built from one: an adjustment-only memo sends no refund at all — above all
 * not the empty item list v3 reads as "refund the whole order" — and a memo
 * refunding an item next to an adjustment references that item alone.
 */
class RestAdjustmentRefundTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->installRestMock();
        $this->setScopedConfig('tax/taxcloud_settings/api_type', 'rest');
        $this->setCaptureTrigger(CaptureTrigger::ORDER_CREATION);
    }

    public function testAdjustmentOnlyCreditmemoSendsNoRefund(): void
    {
        $order = $this->placeOrder('default', 2);
        $this->assertNotNull(
            $this->restMock()->firstBody('POST', '/orders'),
            'Precondition: the order must have been filed over v3.'
        );
        $this->payInvoice($order);
        $this->restMock()->resetCalls();

        $this->refundWith($order, [
            'qtys' => array_fill_keys(
                array_map(static fn ($item) => (int) $item->getId(), $order->getAllItems()),
                0
            ),
            'shipping_amount' => 0,
            'adjustment_positive' => 10,
        ]);

        $this->assertSame(
            0,
            $this->restMock()->callCount('POST', '/orders/refunds'),
            'An adjustment-only credit memo must not reach the v3 refunds endpoint.'
        );
    }

    public function testItemNextToAnAdjustmentRefundsOnlyTheItem(): void
    {
        $order = $this->placeOrder('default', 2);
        $this->payInvoice($order);
        $this->restMock()->resetCalls();

        $orderItem = current($order->getAllVisibleItems());
        $this->refundWith($order, [
            'qtys' => [$orderItem->getId() => 1],
            'shipping_amount' => 0,
            'adjustment_positive' => 10,
        ]);

        $refunds = $this->restMock()->callsTo('POST', '/orders/refunds');
        $this->assertCount(1, $refunds, 'The item refund must reach TaxCloud once.');
        $this->assertSame(
            [['itemId' => self::TEST_PRODUCT_SKU, 'quantity' => 1.0]],
            $refunds[0]['body']['items'] ?? null,
            'Only the refunded item, at its refunded quantity — nothing fractional from the adjustment.'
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
