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

namespace Taxcloud\Magento2\Test\Unit\Observer\Sales;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Taxcloud\Magento2\Logger\Logger;
use Taxcloud\Magento2\Model\Config\TaxcloudConfig;
use Taxcloud\Magento2\Model\LineTax\LineTaxInspector;
use Taxcloud\Magento2\Model\Logging\GatewayLogger;
use Taxcloud\Magento2\Model\Tax;
use Taxcloud\Magento2\Observer\Sales\VerifyLineTaxTotals;
use Taxcloud\Magento2\Test\Unit\Double as Dbl;

/**
 * At order placement, an order whose tax is not its lines' tax plus shipping
 * tax is logged as critical, for orders the TaxCloud collector priced in a
 * store with TaxCloud enabled. Log-only.
 */
#[AllowMockObjectsWithoutExpectations]
class VerifyLineTaxTotalsTest extends TestCase
{
    private const ORDER_STORE_ID = 3;

    private function config(bool $enabled): TaxcloudConfig
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnMap([
            ['tax/taxcloud_settings/enabled', ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, $enabled ? '1' : '0'],
            // The ambient store has TaxCloud on: a read that forgets the
            // order's store would wrongly run the check.
            ['tax/taxcloud_settings/enabled', ScopeInterface::SCOPE_STORE, null, '1'],
            ['tax/taxcloud_settings/logging', ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, '1'],
            ['tax/taxcloud_settings/logging', ScopeInterface::SCOPE_STORE, null, '1'],
        ]);

        return new TaxcloudConfig($scopeConfig);
    }

    /**
     * @return array{0: VerifyLineTaxTotals, 1: Logger}
     */
    private function build(bool $enabled = true): array
    {
        $inner = $this->createMock(Logger::class);
        $observer = new VerifyLineTaxTotals(
            $this->config($enabled),
            new GatewayLogger($inner, $this->config($enabled)),
            new LineTaxInspector()
        );

        return [$observer, $inner];
    }

    private function item(array $data, $parent = null): Dbl\OrderItemDouble
    {
        $item = new Dbl\OrderItemDouble();
        $item->setData($data);
        if ($parent !== null) {
            $item->setData('parent_item', $parent);
        }

        return $item;
    }

    private function event(array $items, float $orderTax, float $shippingTax = 0.0, bool $collected = true): Observer
    {
        $order = $this->getMockBuilder(Dbl\OrderDouble::class)->onlyMethods(['getAllItems'])->getMock();
        $order->method('getAllItems')->willReturn($items);
        $order->setData([
            'tax_amount' => $orderTax,
            'shipping_tax_amount' => $shippingTax,
            'store_id' => self::ORDER_STORE_ID,
            'increment_id' => '2000543282',
        ]);

        $quote = $this->getMockBuilder(Dbl\QuoteDouble::class)->onlyMethods(['getData', 'getId'])->getMock();
        $quote->method('getId')->willReturn(77);
        $quote->method('getData')->willReturnCallback(
            static fn ($key = '') => $key === Tax::COLLECTED_FLAG ? $collected : null
        );

        return new Observer(['event' => new Event(['order' => $order, 'quote' => $quote])]);
    }

    public function testSilentWhenLinesAndShippingAddUp()
    {
        [$observer, $inner] = $this->build();
        $inner->expects($this->never())->method('log');

        $observer->execute($this->event(
            [$this->item(['tax_amount' => 2.68]), $this->item(['tax_amount' => 2.68])],
            5.86,
            0.50
        ));
    }

    public function testCriticalWhenOrderTaxExceedsItsLines()
    {
        [$observer, $inner] = $this->build();
        $inner->expects($this->once())->method('log')->with(
            LogLevel::CRITICAL,
            $this->logicalAnd(
                $this->stringContains('Order 2000543282 (quote 77)'),
                $this->stringContains('order tax 16.06 does not equal its lines\' tax 5.36 plus shipping tax 0.00'),
                $this->stringContains('difference 10.70')
            ),
            $this->arrayHasKey('order')
        );

        $observer->execute($this->event(
            [$this->item(['tax_amount' => 2.68]), $this->item(['tax_amount' => 2.68])],
            16.06
        ));
    }

    public function testSilentWhenTaxcloudIsDisabledForTheOrdersStore()
    {
        [$observer, $inner] = $this->build(false);
        $inner->expects($this->never())->method('log');

        $observer->execute($this->event([$this->item(['tax_amount' => 1])], 9.99));
    }

    public function testSilentWhenTheTaxcloudCollectorDidNotPriceTheCart()
    {
        [$observer, $inner] = $this->build();
        $inner->expects($this->never())->method('log');

        $observer->execute($this->event([$this->item(['tax_amount' => 1])], 9.99, 0.0, false));
    }

    public function testSkipsOrdersWithFixedProductTax()
    {
        [$observer, $inner] = $this->build();
        $inner->expects($this->never())->method('log');

        $observer->execute($this->event(
            [$this->item(['tax_amount' => 1, 'weee_tax_applied_row_amount' => 0.5])],
            1.10
        ));
    }

    /**
     * A dynamic bundle's parent shows its children's tax; counting it too
     * would report every bundle order.
     */
    public function testBundleParentIsNotCountedTwice()
    {
        [$observer, $inner] = $this->build();
        $inner->expects($this->never())->method('log');

        $bundle = $this->item(['tax_amount' => 3.00, 'product_options' => ['product_calculations' => 0]]);
        $observer->execute($this->event([
            $bundle,
            $this->item(['tax_amount' => 1.00], $bundle),
            $this->item(['tax_amount' => 2.00], $bundle),
        ], 3.00));
    }

    public function testIgnoresAnEventWithoutAnOrder()
    {
        [$observer, $inner] = $this->build();
        $inner->expects($this->never())->method('log');

        $observer->execute(new Observer(['event' => new Event(['quote' => new Dbl\QuoteDouble()])]));
    }
}
