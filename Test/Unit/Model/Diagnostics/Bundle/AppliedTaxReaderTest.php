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

namespace Taxcloud\Magento2\Test\Unit\Model\Diagnostics\Bundle;

use Magento\Framework\DataObject;
use Magento\Sales\Model\ResourceModel\Order\Tax\Item as OrderTaxItemResource;
use Magento\Tax\Model\ResourceModel\Sales\Order\Tax\Collection as OrderTaxCollection;
use Magento\Tax\Model\ResourceModel\Sales\Order\Tax\CollectionFactory as OrderTaxCollectionFactory;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Taxcloud\Magento2\Model\Diagnostics\Bundle\AppliedTaxReader;
use Taxcloud\Magento2\Test\Unit\Double as Dbl;

#[AllowMockObjectsWithoutExpectations]
class AppliedTaxReaderTest extends TestCase
{
    private function order(): Dbl\OrderDouble
    {
        $order = new Dbl\OrderDouble();
        $order->setData('entity_id', 42);

        return $order;
    }

    public function testReadsRatesAndItemRows()
    {
        $collection = $this->createMock(OrderTaxCollection::class);
        $collection->method('loadByOrder')->willReturn([new DataObject([
            'tax_id' => '4', 'code' => 'US-WA', 'title' => 'WA', 'percent' => '6.5000',
            'amount' => '1.7700', 'base_amount' => '1.7700', 'priority' => '0', 'process' => '0',
        ])]);
        $factory = $this->createMock(OrderTaxCollectionFactory::class);
        $factory->method('create')->willReturn($collection);

        $items = $this->createMock(OrderTaxItemResource::class);
        $items->expects($this->once())->method('getTaxItemsByOrderId')->with(42)->willReturn([[
            'tax_id' => '4', 'code' => 'US-WA', 'item_id' => '7', 'taxable_item_type' => 'product',
            'associated_item_id' => null, 'tax_percent' => '6.5000', 'real_amount' => '1.7700',
            'real_base_amount' => '1.7700', 'title' => 'WA', 'order_id' => '42',
        ]]);

        $result = (new AppliedTaxReader($factory, $items))->read($this->order());

        $this->assertSame([[
            'tax_id' => 4, 'code' => 'US-WA', 'title' => 'WA', 'percent' => 6.5, 'amount' => 1.77,
            'base_amount' => 1.77, 'priority' => 0, 'process' => 0,
        ]], $result['rates']);
        $this->assertSame([[
            'tax_id' => 4, 'code' => 'US-WA', 'item_id' => 7, 'taxable_item_type' => 'product',
            'associated_item_id' => null, 'tax_percent' => 6.5, 'real_amount' => 1.77, 'real_base_amount' => 1.77,
        ]], $result['items']);
        $this->assertArrayNotHasKey('error', $result);
    }

    public function testAFailedReadIsReportedNotThrown()
    {
        $factory = $this->createMock(OrderTaxCollectionFactory::class);
        $factory->method('create')->willThrowException(new \RuntimeException('table missing'));

        $result = (new AppliedTaxReader($factory, $this->createMock(OrderTaxItemResource::class)))
            ->read($this->order());

        $this->assertSame([], $result['rates']);
        $this->assertSame('table missing', $result['error']);
    }
}
