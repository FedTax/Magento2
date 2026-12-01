<?php
/**
 * Taxcloud_Magento2
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 */

namespace Taxcloud\Magento2\Test\Unit\Model\Diagnostics\Bundle\Section;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Item;
use Magento\Store\Model\Store;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Taxcloud\Magento2\Model\Config\TaxcloudConfig;
use Taxcloud\Magento2\Model\Diagnostics\Bundle\AppliedTaxReader;
use Taxcloud\Magento2\Model\Diagnostics\Bundle\BundleArchive;
use Taxcloud\Magento2\Model\Diagnostics\Bundle\BundleContext;
use Taxcloud\Magento2\Model\Diagnostics\Bundle\BundleRequest;
use Taxcloud\Magento2\Model\Diagnostics\Bundle\BundleScope;
use Taxcloud\Magento2\Model\Diagnostics\Bundle\Redaction\PiiRedactor;
use Taxcloud\Magento2\Model\Diagnostics\Bundle\Section\OrderSection;
use Taxcloud\Magento2\Model\LineTax\LineTaxInspector;
use Taxcloud\Magento2\Model\ProductTicService;
use Taxcloud\Magento2\Test\Unit\Model\Diagnostics\Bundle\DiagnosticsFixture;

/**
 * order.json answers "why was the tax on this order what it was": per-line TIC
 * with its source, RDF state, and the order's own store configuration.
 */
#[AllowMockObjectsWithoutExpectations]
class OrderSectionTest extends TestCase
{
    use DiagnosticsFixture;

    private function order(array $data = []): Order
    {
        $item = $this->createMock(Item::class);
        $item->method('getSku')->willReturn('SVC-1');
        $item->method('getProductType')->willReturn('virtual');
        $item->method('getQtyOrdered')->willReturn(2);
        $item->method('getTaxAmount')->willReturn(1.5);

        $address = $this->createMock(Address::class);
        $address->method('getFirstname')->willReturn('Jane');
        $address->method('getStreet')->willReturn(['1 Main St']);
        $address->method('getCity')->willReturn('Denver');
        $address->method('getRegionCode')->willReturn('CO');
        $address->method('getPostcode')->willReturn('80202');
        $address->method('getTelephone')->willReturn('555-0100');

        $store = $this->createMock(Store::class);
        $store->method('getCode')->willReturn('us_es');

        $order = $this->createMock(Order::class);
        $order->method('getIncrementId')->willReturn('100000123');
        $order->method('getStoreId')->willReturn(2);
        $order->method('getStore')->willReturn($store);
        $order->method('getAllItems')->willReturn([$item]);
        $order->method('getShippingAddress')->willReturn($address);
        $order->method('getShippingMethod')->willReturn('flatrate_flatrate');
        $order->method('getCustomerEmail')->willReturn('jane@example.com');
        $order->method('getInvoiceCollection')->willReturn([]);
        $order->method('getCreditmemosCollection')->willReturn([]);
        $order->method('getShipmentsCollection')->willReturn([]);
        $data += ['taxcloud_rdf_amount' => '0.2800', 'taxcloud_captured' => '1'];
        $order->method('getData')->willReturnCallback(function ($key = '') use ($data) {
            return $data[$key] ?? null;
        });

        return $order;
    }

    private function collect(
        bool $redact,
        ?array $logs = null,
        array $orderData = [],
        ?Order $order = null,
        ?array $appliedTaxes = null
    ): array {
        $this->setConfig(
            ['tax/taxcloud_settings/co_rdf_enabled' => '0'],
            [],
            ['us_es' => ['tax/taxcloud_settings/co_rdf_enabled' => '1',
                'tax/taxcloud_settings/co_rdf_delivery_methods' => 'flatrate_flatrate,tablerate_bestway']]
        );
        $tics = $this->createMock(ProductTicService::class);
        $resolve = $order === null
            ? $tics->expects($this->once())->method('resolveTic')
            : $tics->method('resolveTic');
        $resolve
            ->with($this->anything(), 'diagnostics', 2)
            ->willReturn(['tic' => '91000', 'source' => ProductTicService::SOURCE_CATEGORY]);

        $reader = $this->createMock(AppliedTaxReader::class);
        $reader->method('read')->willReturn($appliedTaxes ?? ['rates' => [], 'items' => []]);

        $section = new OrderSection($tics, new TaxcloudConfig($this->scopeConfig()), new LineTaxInspector(), $reader);
        $context = new BundleContext(
            new BundleRequest(),
            new BundleScope(BundleRequest::SCOPE_STORE, 2, 'us_es', [], []),
            $order ?? $this->order($orderData),
            sys_get_temp_dir(),
            [],
            $redact ? new PiiRedactor() : null
        );
        if ($logs !== null) {
            $context->setSectionData('logs', $logs);
        }

        return $section->collect($context, $this->createMock(BundleArchive::class));
    }

    public function testResolvesAgainstTheOrdersStore()
    {
        $data = $this->collect(false, ['order_correlation' => [
            'correlated_records' => 4,
            'tax_source_evidence' => ['taxcloud_lookup_records' => 1, 'magento_fallback_records' => 0],
        ]]);

        $this->assertSame('91000', $data['items']['lines'][0]['tic']);
        $this->assertSame('category', $data['items']['lines'][0]['tic_source']);
        $rdf = $data['taxcloud']['colorado_rdf'];
        $this->assertTrue($rdf['applied']);
        $this->assertTrue($rdf['collection_enabled_for_store'], 'the store override, not the default');
        $this->assertTrue($rdf['shipping_method_in_motor_vehicle_list']);
        $this->assertSame('taxcloud', $data['taxcloud']['tax_source']['determination']);
        $this->assertSame('Jane', $data['shipping_address']['firstname']);
    }

    /**
     * The stored outcome is exported, and a skipped order's tax source is
     * explained by the rule rather than guessed from the log.
     */
    public function testExportsTheProcessingOutcome()
    {
        $data = $this->collect(false, ['order_correlation' => [
            'correlated_records' => 4,
            'tax_source_evidence' => ['taxcloud_lookup_records' => 0, 'magento_fallback_records' => 0],
        ]], [
            'taxcloud_outcome' => 'skip',
            'taxcloud_outcome_rule_id' => '3',
            'taxcloud_outcome_rule_name' => 'Amazon',
        ]);

        $this->assertSame('skip', $data['taxcloud']['taxcloud_outcome']);
        $this->assertSame('Amazon', $data['taxcloud']['taxcloud_outcome_rule_name']);
        $this->assertSame('order_rule_skip', $data['taxcloud']['tax_source']['determination']);
    }

    public function testMasksCustomerDetailsButKeepsTaxInputs()
    {
        $data = $this->collect(true);

        $this->assertSame(PiiRedactor::MARKER, $data['shipping_address']['firstname']);
        $this->assertSame(PiiRedactor::MARKER, $data['shipping_address']['street']);
        $this->assertSame(PiiRedactor::MARKER, $data['shipping_address']['telephone']);
        $this->assertSame(PiiRedactor::MARKER, $data['customer']['email']);
        $this->assertSame('Denver', $data['shipping_address']['city']);
        $this->assertSame('CO', $data['shipping_address']['region_code']);
        $this->assertSame('80202', $data['shipping_address']['postcode']);
        $this->assertSame('91000', $data['items']['lines'][0]['tic']);
        $this->assertSame('unknown', $data['taxcloud']['tax_source']['determination']);
    }

    /**
     * Order #2000543282's shape: the export shows each line's effective rate,
     * names the tripled lines, and compares the lines with the order's tax.
     */
    public function testShowsHowTheOrdersTaxAddsUp()
    {
        $lines = [];
        foreach ([[1, 'olg001-frntot', 8.03], [2, 'olg001-butsco', 8.03], [3, 'olg001-blkft', 2.68]] as [$id, $sku, $tax]) {
            $line = new \Taxcloud\Magento2\Test\Unit\Double\OrderItemDouble();
            $line->setData(['item_id' => $id, 'sku' => $sku, 'row_total' => 27.30, 'tax_amount' => $tax]);
            $lines[] = $line;
        }
        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn(2);
        $order->method('getAllItems')->willReturn($lines);
        $order->method('getTaxAmount')->willReturn(18.74);
        $order->method('getShippingTaxAmount')->willReturn(0.0);
        $order->method('getInvoiceCollection')->willReturn([]);
        $order->method('getCreditmemosCollection')->willReturn([]);
        $order->method('getShipmentsCollection')->willReturn([]);

        $data = $this->collect(false, null, [], $order);

        $this->assertSame(29.41, $data['items']['lines'][0]['effective_rate_percent']);
        $this->assertSame(9.82, $data['items']['lines'][2]['effective_rate_percent']);
        $checks = $data['line_tax_checks'];
        $this->assertSame(16.0, $checks['rate_ceiling_percent']);
        $this->assertSame(['olg001-frntot', 'olg001-butsco'], array_column($checks['rate_outliers'], 'sku'));
        $this->assertTrue($checks['totals']['matches']);
        $this->assertSame(18.74, $checks['totals']['lines_tax']);
        $this->assertFalse($checks['has_fixed_product_tax']);
    }

    public function testExportsMagentoAppliedTaxRecords()
    {
        $rates = [['tax_id' => 4, 'code' => 'US-WA-*-Rate 1', 'title' => 'US-WA-*-Rate 1', 'percent' => 6.5,
            'amount' => 1.77, 'base_amount' => 1.77, 'priority' => 0, 'process' => 0]];

        $data = $this->collect(false, null, [], null, ['rates' => $rates, 'items' => []]);

        $this->assertSame($rates, $data['magento_applied_taxes']['rates']);
        $this->assertArrayHasKey('note', $data['magento_applied_taxes']);
    }
}
