<?php
/**
 * Taxcloud_Magento2
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 */

namespace Taxcloud\Magento2\Test\Unit\Observer\Sales;

use Magento\Framework\DataObject;
use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use PHPUnit\Framework\TestCase;
use Taxcloud\Magento2\Model\Address\TaxDestination;
use Taxcloud\Magento2\Observer\Sales\PersistTaxDestination;

/**
 * The destination the quote was taxed at reaches the order, so capture files
 * the order there.
 */
class PersistTaxDestinationTest extends TestCase
{
    private const TAXED = [
        'Address1' => '1 MAIN ST',
        'Address2' => '',
        'City' => 'OLYMPIA',
        'State' => 'WA',
        'Zip5' => '98501',
        'Zip4' => '1234',
    ];

    private function placeOrder(DataObject $quote): DataObject
    {
        $order = new DataObject();
        $event = new Event(['order' => $order, 'quote' => $quote]);

        (new PersistTaxDestination())->execute(new Observer(['event' => $event]));

        return $order;
    }

    public function testTheTaxedDestinationIsWrittenOnTheOrder()
    {
        $quote = new DataObject();
        TaxDestination::record($quote, self::TAXED);

        $order = $this->placeOrder($quote);

        $this->assertSame(self::TAXED, TaxDestination::decode($order->getData(TaxDestination::FIELD)));
    }

    public function testNothingIsWrittenWhenTheLastPricingRecordedNoDestination()
    {
        $quote = new DataObject();
        TaxDestination::record($quote, self::TAXED);
        TaxDestination::record($quote, null);

        $order = $this->placeOrder($quote);

        $this->assertNull($order->getData(TaxDestination::FIELD));
    }

    public function testMissingOrderOrQuoteIsIgnored()
    {
        $event = new Event(['order' => null, 'quote' => new DataObject()]);

        (new PersistTaxDestination())->execute(new Observer(['event' => $event]));

        $this->addToAssertionCount(1);
    }

    public function testItRunsAtQuoteSubmission()
    {
        $events = simplexml_load_file(__DIR__ . '/../../../../etc/events.xml');
        $nodes = $events->xpath(
            '//event[@name="sales_model_service_quote_submit_before"]'
            . '/observer[@instance="Taxcloud\\Magento2\\Observer\\Sales\\PersistTaxDestination"]'
        );

        $this->assertCount(1, $nodes);
    }

    public function testTheOrderHasAColumnForIt()
    {
        $schema = simplexml_load_file(__DIR__ . '/../../../../etc/db_schema.xml');
        $columns = $schema->xpath('//table[@name="sales_order"]/column[@name="' . TaxDestination::FIELD . '"]');
        $whitelist = json_decode((string) file_get_contents(__DIR__ . '/../../../../etc/db_schema_whitelist.json'), true);

        $this->assertCount(1, $columns);
        $this->assertSame('true', (string) $columns[0]['nullable']);
        $this->assertTrue($whitelist['sales_order']['column'][TaxDestination::FIELD] ?? false);
    }
}
