<?php
/**
 * Taxcloud_Magento2
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 */

namespace Taxcloud\Magento2\Test\Unit\Model\Gateway\Rest;

use Magento\Directory\Model\RegionFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Creditmemo\Item as CreditmemoItem;
use Magento\Sales\Model\Order\Item as OrderItem;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Taxcloud\Magento2\Model\Address\TaxAddressResolver;
use Taxcloud\Magento2\Model\Config\TaxcloudConfig;
use Taxcloud\Magento2\Model\Gateway\RequestBuilder;
use Taxcloud\Magento2\Model\Gateway\Rest\RestRequestBuilder;
use Taxcloud\Magento2\Model\ProductTicService;
use Taxcloud\Magento2\Model\RetailDeliveryFee\FeeService;
use Taxcloud\Magento2\Test\Unit\Double\CreditmemoDouble;

/**
 * The v3 refund items for credit memos carrying an adjustment.
 *
 * RestRequestBuilderTest mocks RequestBuilder, so it can only show how the
 * REST side converts rows it is handed. Whether an adjustment ever turns into
 * rows — or into the empty list v3 reads as "refund the whole order" — is
 * decided by the real v1 helper, so this file wires the real one behind the
 * REST builder.
 */
#[AllowMockObjectsWithoutExpectations]
class AdjustmentRefundItemsTest extends TestCase
{
    private function restBuilder(): RestRequestBuilder
    {
        $config = $this->createMock(TaxcloudConfig::class);
        $ticService = $this->createMock(ProductTicService::class);
        $ticService->method('getProductTic')->willReturn('20010');
        $ticService->method('getShippingTic')->willReturn('11010');

        $requestBuilder = new RequestBuilder(
            $config,
            $this->createMock(ScopeConfigInterface::class),
            $this->createMock(RegionFactory::class),
            $ticService,
            $this->createMock(FeeService::class),
            new NullLogger(),
            new TaxAddressResolver()
        );

        return new RestRequestBuilder($config, $requestBuilder, $ticService);
    }

    private function row(string $sku, float $qty, float $price)
    {
        $orderItem = $this->createMock(OrderItem::class);
        $orderItem->method('getSku')->willReturn($sku);

        $row = $this->createMock(CreditmemoItem::class);
        $row->method('getQty')->willReturn($qty);
        $row->method('getOrderItem')->willReturn($orderItem);
        $row->method('getPrice')->willReturn($price);
        $row->method('getDiscountAmount')->willReturn(0.0);

        return $row;
    }

    /**
     * @param array $rows credit memo item rows (every order item, qty 0 when kept)
     * @param float $shipping refunded shipping
     * @param float $adjustment Adjustment Refund
     */
    private function memo(array $rows, float $shipping, float $adjustment)
    {
        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn(3);
        $order->method('getBaseTaxAmount')->willReturn(7.40);
        $order->method('getShippingAmount')->willReturn(10.0);

        $memo = $this->getMockBuilder(CreditmemoDouble::class)
            ->onlyMethods([
                'getOrder', 'getAllItems', 'getShippingAmount', 'getBaseGrandTotal',
                'getBaseAdjustmentPositive', 'getBaseTaxcloudRdfAmount',
            ])
            ->getMock();
        $memo->method('getOrder')->willReturn($order);
        $memo->method('getAllItems')->willReturn($rows);
        $memo->method('getShippingAmount')->willReturn($shipping);
        $memo->method('getBaseGrandTotal')->willReturn($shipping + $adjustment);
        $memo->method('getBaseAdjustmentPositive')->willReturn($adjustment);
        $memo->method('getBaseTaxcloudRdfAmount')->willReturn(0.0);

        return $memo;
    }

    public function testAnAdjustmentOnlyMemoSendsNothing()
    {
        $result = $this->restBuilder()->buildRefundItems(
            $this->memo([$this->row('sku-1', 0.0, 45.0)], 0.0, 10.0)
        );

        $this->assertTrue($result['skip']);
        $this->assertFalse($result['fullRefund'], 'an adjustment must never become a whole-order refund');
        $this->assertSame([], $result['items']);
        $this->assertStringContainsString('adjustment refund 10.00', (string) $result['skipReason']);
    }

    public function testItemsNextToAnAdjustmentAreReferencedAtTheirRefundedQuantity()
    {
        $result = $this->restBuilder()->buildRefundItems(
            $this->memo([$this->row('sku-1', 1.0, 45.0), $this->row('sku-2', 0.0, 20.0)], 0.0, 10.0)
        );

        $this->assertFalse($result['skip']);
        $this->assertFalse($result['fullRefund']);
        $this->assertSame([['itemId' => 'sku-1', 'quantity' => 1.0]], $result['items']);
    }

    public function testShippingNextToAnAdjustmentIsTheOnlyReference()
    {
        $result = $this->restBuilder()->buildRefundItems(
            $this->memo([$this->row('sku-1', 0.0, 45.0)], 4.0, 10.0)
        );

        $this->assertFalse($result['skip']);
        $this->assertSame([['itemId' => 'shipping', 'quantity' => 0.4]], $result['items']);
    }
}
