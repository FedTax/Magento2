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

namespace Taxcloud\Magento2\Test\Unit\Model\LineTax;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Taxcloud\Magento2\Model\LineTax\LineTaxInspector;
use Taxcloud\Magento2\Test\Unit\Double as Dbl;

/**
 * The arithmetic every line-tax check shares: the collector, the order
 * placement check and the diagnostics bundle must agree on what is implausible
 * and on how an order's tax adds up.
 */
#[AllowMockObjectsWithoutExpectations]
class LineTaxInspectorTest extends TestCase
{
    private function item(array $data, $parent = null): Dbl\OrderItemDouble
    {
        $item = new Dbl\OrderItemDouble();
        $item->setData($data);
        if ($parent !== null) {
            $item->setData('parent_item', $parent);
        }

        return $item;
    }

    private function order(array $items, float $orderTax, float $shippingTax = 0.0)
    {
        $order = $this->getMockBuilder(Dbl\OrderDouble::class)->onlyMethods(['getAllItems'])->getMock();
        $order->method('getAllItems')->willReturn($items);
        $order->setData('tax_amount', $orderTax);
        $order->setData('shipping_tax_amount', $shippingTax);

        return $order;
    }

    /**
     * @dataProvider implausibleProvider
     */
    #[DataProvider('implausibleProvider')]
    public function testImplausibleLineTax(float $tax, float $basis, bool $expected)
    {
        $this->assertSame($expected, (new LineTaxInspector())->isImplausible($tax, $basis));
    }

    public static function implausibleProvider(): array
    {
        return [
            'WA rate' => [2.68, 27.30, false],
            'three times WA' => [8.03, 27.30, true],
            'two times WA' => [5.36, 27.30, true],
            'exactly the ceiling' => [16.00, 100.00, false],
            'ceiling plus two cents' => [16.02, 100.00, false],
            'ceiling plus three cents' => [16.03, 100.00, true],
            'one cent on a nickel' => [0.01, 0.05, false],
            'tax on a free line' => [0.98, 0.00, true],
            'two cents on a free line' => [0.02, 0.00, false],
            'negative basis' => [0.50, -1.00, true],
            'no tax' => [0.00, 0.00, false],
        ];
    }

    public function testEffectiveRate()
    {
        $inspector = new LineTaxInspector();

        $this->assertSame(29.41, $inspector->effectiveRatePercent(8.03, 27.30));
        $this->assertSame(9.82, $inspector->effectiveRatePercent(2.68, 27.30));
        $this->assertNull($inspector->effectiveRatePercent(1.00, 0.0));
    }

    public function testOrderTotalsMatchWhenLinesAndShippingAddUp()
    {
        $order = $this->order([
            $this->item(['tax_amount' => 2.68]),
            $this->item(['tax_amount' => 2.68]),
        ], 5.86, 0.50);

        $totals = (new LineTaxInspector())->orderTotals($order);

        $this->assertSame(5.36, $totals['lines_tax']);
        $this->assertSame(0.5, $totals['shipping_tax']);
        $this->assertSame(5.86, $totals['order_tax']);
        $this->assertTrue($totals['matches']);
    }

    public function testOrderTotalsReportTheDifference()
    {
        $order = $this->order([$this->item(['tax_amount' => 2.68]), $this->item(['tax_amount' => 2.68])], 16.06);

        $totals = (new LineTaxInspector())->orderTotals($order);

        $this->assertFalse($totals['matches']);
        $this->assertSame(10.7, $totals['difference']);
    }

    public function testOneCentOfRoundingStillMatches()
    {
        $order = $this->order([$this->item(['tax_amount' => 1.00])], 1.01);

        $this->assertTrue((new LineTaxInspector())->orderTotals($order)['matches']);
    }

    /**
     * A dynamic bundle's parent echoes its children's tax: only the children
     * count. A configurable's child carries none: only the parent counts.
     */
    public function testCompositeLinesAreCountedOnce()
    {
        $bundle = $this->item(['tax_amount' => 3.00, 'product_options' => ['product_calculations' => 0]]);
        $bundleChildA = $this->item(['tax_amount' => 1.00], $bundle);
        $bundleChildB = $this->item(['tax_amount' => 2.00], $bundle);
        $configurable = $this->item(['tax_amount' => 0.80, 'product_options' => ['product_calculations' => 1]]);
        $configurableChild = $this->item(['tax_amount' => 0.80], $configurable);

        $order = $this->order([$bundle, $bundleChildA, $bundleChildB, $configurable, $configurableChild], 3.80);
        $inspector = new LineTaxInspector();

        $this->assertFalse($inspector->countsTowardOrderTax($bundle));
        $this->assertTrue($inspector->countsTowardOrderTax($bundleChildA));
        $this->assertTrue($inspector->countsTowardOrderTax($configurable));
        $this->assertFalse($inspector->countsTowardOrderTax($configurableChild));
        $this->assertSame(3.8, $inspector->orderTotals($order)['lines_tax']);
        $this->assertTrue($inspector->orderTotals($order)['matches']);
    }

    public function testRateOutliersNameTheLine()
    {
        $order = $this->order([
            $this->item(['item_id' => 7, 'sku' => 'olg001-frntot', 'tax_amount' => 8.03, 'row_total' => 27.30]),
            $this->item(['item_id' => 8, 'sku' => 'olg001-blkft', 'tax_amount' => 2.68, 'row_total' => 27.30]),
            $this->item([
                'item_id' => 9, 'sku' => 'disc', 'tax_amount' => 2.00, 'row_total' => 20.00, 'discount_amount' => 10.00,
            ]),
        ], 12.71);

        $outliers = (new LineTaxInspector())->orderRateOutliers($order);

        $this->assertSame([
            ['item_id' => 7, 'sku' => 'olg001-frntot', 'tax' => 8.03, 'basis' => 27.3, 'effective_rate_percent' => 29.41],
            ['item_id' => 9, 'sku' => 'disc', 'tax' => 2.0, 'basis' => 10.0, 'effective_rate_percent' => 20.0],
        ], $outliers);
    }

    public function testFixedProductTaxIsDetected()
    {
        $inspector = new LineTaxInspector();

        $this->assertFalse($inspector->hasFixedProductTax($this->order([$this->item(['tax_amount' => 1])], 1)));
        $this->assertTrue($inspector->hasFixedProductTax($this->order([
            $this->item(['tax_amount' => 1]),
            $this->item(['tax_amount' => 0, 'weee_tax_applied_row_amount' => 0.25]),
        ], 1)));
    }
}
