<?php
/**
 * Taxcloud_Magento2
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 */

namespace Taxcloud\Magento2\Test\Integration\Model\Tax;

use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Api\OrderRepositoryInterface;
use Monolog\Handler\TestHandler;
use Taxcloud\Magento2\Logger\Logger;
use Taxcloud\Magento2\Test\Integration\IntegrationTestCase;

/**
 * Two cart items holding one tax-calculation label.
 *
 * Magento keys every step of tax calculation by an item's label, assigns one
 * only to an item that has none, and Quote\Item::__clone() keeps it — so a
 * cloned item (Quote::merge() at login, extensions duplicating lines) arrives
 * labelled like its original. Core then prices the two as one: one tax detail,
 * one TaxCloud line, and the other item keeps whatever tax it had.
 *
 * Integration because that collapse is a fact about real Magento (its label
 * assignment, its TaxCalculation, its collectors); only SOAP is recorded.
 */
class SharedTaxLabelTest extends IntegrationTestCase
{
    private const RATE = 0.10;

    /**
     * @var TestHandler|null
     */
    private $logHandler;

    protected function setUp(): void
    {
        parent::setUp();

        $this->installSoapMock($this->soapResponsesWith([
            // Each line, shipping included, taxed at a flat rate on what was sent.
            'lookup' => static function (array $args): array {
                $responses = [];
                foreach ($args['cartItems'] ?? [] as $line) {
                    $responses[] = [
                        'CartItemIndex' => $line['Index'],
                        'TaxAmount' => round($line['Price'] * $line['Qty'] * self::RATE, 2),
                    ];
                }

                return [
                    'LookupResult' => [
                        'ResponseType' => 'OK',
                        'Messages' => '',
                        'CartItemsResponse' => ['CartItemResponse' => $responses],
                    ],
                ];
            },
        ]));
        // Basic logging, so warnings and the line-tax summary are written.
        $this->setScopedConfig('tax/taxcloud_settings/logging', '1');

        // Push onto the shared logger everyone already holds: substituting the
        // logger would be ignored once anything in the run has resolved it.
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

    public function testAClonedItemIsPricedAsItsOwnLine(): void
    {
        $quote = $this->buildQuoteWithTestProduct();
        $original = $this->visibleItems($quote)[0];
        $this->assertNotEmpty(
            $original->getTaxCalculationItemId(),
            'Precondition: pricing the cart must have labelled the item.'
        );

        // A clone keeps the label, as Quote::merge() and line-duplicating
        // extensions produce. A different quantity tells the lines apart.
        $clone = clone $original;
        $clone->setQty(2);
        $quote->addItem($clone);
        $this->assertSame(
            $original->getTaxCalculationItemId(),
            $clone->getTaxCalculationItemId(),
            'Precondition: the clone must carry its original\'s label.'
        );

        // Core caches an address's item list on first use and never clears
        // it, so a clone added to an already-priced quote object would never
        // reach a collector. In a real merge the list is built after the items
        // are merged; drop the cached list to get the same order here.
        $quote->getShippingAddress()->unsetData('cached_items_all');

        $this->soapClient()->resetCalls();
        $quote->setTotalsCollectedFlag(false);
        $quote->getShippingAddress()->setCollectShippingRates(true);
        $quote->collectTotals();
        $this->get(CartRepositoryInterface::class)->save($quote);

        $this->assertNotSame(
            $original->getTaxCalculationItemId(),
            $clone->getTaxCalculationItemId(),
            'Each line must be priced under a label of its own.'
        );
        $this->assertTrue(
            $this->logHandler->hasWarningThatContains('shared a tax calculation label'),
            'The shared label must be reported.'
        );

        // TaxCloud was asked about both lines, not one.
        $lookups = $this->soapClient()->callsTo('lookup');
        $this->assertNotEmpty($lookups, 'Precondition: the second pricing must reach TaxCloud.');
        $lastLookup = end($lookups);
        $this->assertCount(3, $lastLookup['cartItems'], 'Two product lines and shipping must be sent.');

        $expectedOriginal = round((float) $original->getRowTotal() * self::RATE, 2);
        $expectedClone = round((float) $clone->getRowTotal() * self::RATE, 2);
        $this->assertGreaterThan(0, $expectedOriginal, 'Precondition: the line must be taxable.');
        $this->assertEqualsWithDelta(2 * $expectedOriginal, $expectedClone, 0.011, 'Precondition: qty 2 vs 1.');
        $this->assertEqualsWithDelta($expectedOriginal, (float) $original->getTaxAmount(), 0.001);
        $this->assertEqualsWithDelta($expectedClone, (float) $clone->getTaxAmount(), 0.001);

        $address = $quote->getShippingAddress();
        $expectedShipping = round((float) $address->getShippingAmount() * self::RATE, 2);
        $this->assertEqualsWithDelta(
            $expectedOriginal + $expectedClone + $expectedShipping,
            (float) $address->getTaxAmount(),
            0.001,
            'The cart\'s tax must be its lines\' tax plus shipping tax.'
        );

        // What the cart carries is what the order is charged, and the
        // placement check finds nothing to report.
        $orderId = $this->get(CartManagementInterface::class)->placeOrder((int) $quote->getId());
        $order = $this->get(OrderRepositoryInterface::class)->get($orderId);

        $lineTax = 0.0;
        $lines = 0;
        foreach ($order->getItems() as $item) {
            if ($item->getParentItemId()) {
                continue;
            }
            $lineTax += (float) $item->getTaxAmount();
            $lines++;
        }
        $this->assertSame(2, $lines, 'The order must keep both lines.');
        $this->assertEqualsWithDelta($expectedOriginal + $expectedClone, $lineTax, 0.001);
        $this->assertEqualsWithDelta(
            $lineTax + (float) $order->getShippingTaxAmount(),
            (float) $order->getTaxAmount(),
            0.001,
            'The order\'s tax must be its lines\' tax plus shipping tax.'
        );
        $this->assertFalse(
            $this->logHandler->hasCriticalThatContains('does not equal its lines'),
            'The placement check must not report an order that adds up.'
        );
    }

    /**
     * @return \Magento\Quote\Model\Quote\Item[]
     */
    private function visibleItems(Quote $quote): array
    {
        $items = array_values($quote->getAllVisibleItems());
        $this->assertCount(1, $items, 'Precondition: the cart must hold exactly one line.');

        return $items;
    }
}
