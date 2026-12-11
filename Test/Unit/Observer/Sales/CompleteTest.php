<?php
/**
 * Taxcloud_Magento2
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 */

namespace Taxcloud\Magento2\Test\Unit\Observer\Sales;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Taxcloud\Magento2\Observer\Sales\Complete;
use Taxcloud\Magento2\Model\Config\Source\CaptureTrigger;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Invoice;
use Magento\Sales\Model\Order\Shipment;
use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * Section 4: capture-trigger routing in Complete observer.
 *
 * Complete.php maps the configured capture_trigger to exactly one Magento event
 * and runs the TaxCloud authorizeCapture call only when that event fires. The
 * tests here pin the routing — wrong-event must be a no-op, repeat invoices /
 * shipments must dedupe, and the disabled/empty-config corners must behave.
 */
#[AllowMockObjectsWithoutExpectations]
class CompleteTest extends TestCase
{
    /**
     * Store id carried by every order built in this test. The config map is
     * keyed on it, so a regression back to ambient-store (null-scope) config
     * reads resolves enabled to null and the tests fail.
     */
    private const ORDER_STORE_ID = 2;

    /**
     * Every event Complete is registered on in etc/events.xml. The routing
     * contract tests sweep all three per trigger, so a trigger that captures on
     * none of them (or on more than one) is caught.
     */
    private const ALL_LIFECYCLE_EVENTS = [
        'sales_order_place_after',
        'sales_order_invoice_pay',
        'sales_order_shipment_save_after',
    ];

    /**
     * Build a TaxcloudConfig whose store-2-scoped values honor the given
     * enabled flag, capture_trigger and calculations_only (\"do not report\") flag.
     */
    private function buildScopeConfig(
        $enabled,
        $captureTrigger,
        $calculationsOnly = '0',
        ?string $outcomesRecordedSince = null
    ): \Taxcloud\Magento2\Model\Config\TaxcloudConfig {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnMap([
            ['tax/taxcloud_internal/outcomes_recorded_since', ScopeConfigInterface::SCOPE_TYPE_DEFAULT, null, $outcomesRecordedSince],
            ['tax/taxcloud_settings/enabled', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, $enabled],
            ['tax/taxcloud_settings/logging', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, '0'],
            ['tax/taxcloud_settings/capture_trigger', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, $captureTrigger],
            ['tax/taxcloud_settings/calculations_only', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, $calculationsOnly],
        ]);
        return new \Taxcloud\Magento2\Model\Config\TaxcloudConfig($scopeConfig);
    }

    /**
     * Build an Observer wrapping an event of $eventName, with optional callbacks.
     * $eventConfig may contain: 'order', 'invoice', 'shipment'.
     */
    private function buildObserver(string $eventName, array $eventConfig): \Magento\Framework\Event\Observer
    {
        // Real Event: getName() reads _data['name'] and getOrder/getInvoice/
        // getShipment are magic DataObject accessors over the same data array.
        $data = ['name' => $eventName];
        foreach (['order', 'invoice', 'shipment'] as $key) {
            if (isset($eventConfig[$key])) {
                $data[$key] = $eventConfig[$key];
            }
        }
        $event = new \Magento\Framework\Event($data);

        $observer = $this->createMock(\Magento\Framework\Event\Observer::class);
        $observer->method('getEvent')->willReturn($event);
        return $observer;
    }

    /**
     * Build a sales order resource mock. Tests that do not stub authorizeCapture()
     * to return true never reach saveAttribute, so no expectations are needed here.
     */
    private function makeOrderResource(): \Magento\Sales\Model\ResourceModel\Order
    {
        return $this->createMock(\Magento\Sales\Model\ResourceModel\Order::class);
    }

    /**
     * Build an Order mock with the given invoice / shipment collection sizes.
     */
    /**
     * An order carrying a live taxcloud_captured flag: reads see whatever the
     * observer last wrote, so a sequence of events behaves as it would against
     * a persisted order. $captured is bound by reference for assertions.
     *
     * @param mixed $captured Receives the flag's current value
     */
    private function buildOrderWithCaptureFlag(
        &$captured,
        int $invoiceCollectionSize = 0,
        int $shipmentCollectionSize = 0
    ): Order {
        $order = $this->buildOrder($invoiceCollectionSize, $shipmentCollectionSize);
        $captured = null;

        $order->method('getData')->willReturnCallback(
            static function ($key) use (&$captured) {
                return $key === 'taxcloud_captured' ? $captured : null;
            }
        );
        $order->method('setData')->willReturnCallback(
            static function ($key, $value = null) use (&$captured) {
                if ($key === 'taxcloud_captured') {
                    $captured = $value;
                }
            }
        );

        return $order;
    }

    /**
     * An order already recorded in TaxCloud.
     */
    private function buildCapturedOrder(
        int $invoiceCollectionSize = 0,
        int $shipmentCollectionSize = 0
    ): Order {
        $order = $this->buildOrder($invoiceCollectionSize, $shipmentCollectionSize);
        $order->method('getData')->willReturnCallback(
            static function ($key) {
                return $key === 'taxcloud_captured' ? 1 : null;
            }
        );

        return $order;
    }

    private function buildOrder(
        int $invoiceCollectionSize = 0,
        int $shipmentCollectionSize = 0,
        array $data = []
    ): Order {
        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn(self::ORDER_STORE_ID);
        if ($data) {
            $order->method('getData')->willReturnCallback(static function ($key) use ($data) {
                return $data[$key] ?? null;
            });
        }
        $invoiceCollection = $this->createMock(\Magento\Sales\Model\ResourceModel\Order\Invoice\Collection::class);
        $invoiceCollection->method('getSize')->willReturn($invoiceCollectionSize);
        $order->method('getInvoiceCollection')->willReturn($invoiceCollection);

        $shipmentCollection = $this->createMock(\Magento\Sales\Model\ResourceModel\Order\Shipment\Collection::class);
        $shipmentCollection->method('getSize')->willReturn($shipmentCollectionSize);
        $order->method('getShipmentsCollection')->willReturn($shipmentCollection);

        return $order;
    }

    /**
     * Section 4.1: trigger=order_creation + sales_order_place_after => authorizeCapture
     */
    public function testExecuteCapturesOnOrderPlaceAfterWhenTriggerIsOrderCreation()
    {
        $order = $this->buildOrder();
        $observer = $this->buildObserver('sales_order_place_after', ['order' => $order]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->once())->method('authorizeCapture')->with($order);

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete($this->buildScopeConfig('1', CaptureTrigger::ORDER_CREATION), $tcapi, $logger, $this->makeOrderResource());
        $complete->execute($observer);
    }

    /**
     * On a successful capture, the taxcloud_captured flag is set on the order and
     * persisted via saveAttribute so the cancel flow can read it without OrderDetails.
     */
    public function testExecutePersistsCapturedFlagWhenCaptureSucceeds()
    {
        $order = $this->buildOrder();
        $order->expects($this->once())->method('setData')->with('taxcloud_captured', 1);
        $observer = $this->buildObserver('sales_order_place_after', ['order' => $order]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->method('authorizeCapture')->with($order)->willReturn(true);

        $orderResource = $this->createMock(\Magento\Sales\Model\ResourceModel\Order::class);
        $orderResource->expects($this->once())
            ->method('saveAttribute')
            ->with($order, 'taxcloud_captured');

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete(
            $this->buildScopeConfig('1', CaptureTrigger::ORDER_CREATION),
            $tcapi,
            $logger,
            $orderResource
        );
        $complete->execute($observer);
    }

    /**
     * When the capture call fails (returns false), the flag must not be persisted.
     */
    public function testExecuteDoesNotPersistFlagWhenCaptureFails()
    {
        $order = $this->buildOrder();
        $observer = $this->buildObserver('sales_order_place_after', ['order' => $order]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->method('authorizeCapture')->with($order)->willReturn(false);

        $orderResource = $this->createMock(\Magento\Sales\Model\ResourceModel\Order::class);
        $orderResource->expects($this->never())->method('saveAttribute');

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete(
            $this->buildScopeConfig('1', CaptureTrigger::ORDER_CREATION),
            $tcapi,
            $logger,
            $orderResource
        );
        $complete->execute($observer);
    }

    /**
     * Section 4.2: trigger=payment + sales_order_invoice_pay (first invoice) => authorizeCapture
     */
    public function testExecuteCapturesOnInvoicePayWhenTriggerIsPayment()
    {
        $order = $this->buildOrder(invoiceCollectionSize: 1);
        $invoice = $this->createMock(Invoice::class);
        $invoice->method('getOrder')->willReturn($order);

        $observer = $this->buildObserver('sales_order_invoice_pay', ['invoice' => $invoice]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->once())->method('authorizeCapture')->with($order);

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete($this->buildScopeConfig('1', CaptureTrigger::PAYMENT), $tcapi, $logger, $this->makeOrderResource());
        $complete->execute($observer);
    }

    /**
     * Section 4.3: trigger=payment + sales_order_place_after => no-op.
     * The "not before" assertion: with payment trigger configured, order-creation events
     * must never fire authorizeCapture.
     */
    public function testExecuteDoesNotCaptureOnOrderPlaceAfterWhenTriggerIsPayment()
    {
        $order = $this->buildOrder();
        $observer = $this->buildObserver('sales_order_place_after', ['order' => $order]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->never())->method('authorizeCapture');

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete($this->buildScopeConfig('1', CaptureTrigger::PAYMENT), $tcapi, $logger, $this->makeOrderResource());
        $complete->execute($observer);
    }

    /**
     * Section 4.4: trigger=shipment + sales_order_shipment_save_after (first shipment) => authorizeCapture
     */
    public function testExecuteCapturesOnShipmentSaveAfterWhenTriggerIsShipment()
    {
        $order = $this->buildOrder(shipmentCollectionSize: 1);
        $shipment = $this->createMock(Shipment::class);
        $shipment->method('getOrder')->willReturn($order);

        $observer = $this->buildObserver('sales_order_shipment_save_after', ['shipment' => $shipment]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->once())->method('authorizeCapture')->with($order);

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete($this->buildScopeConfig('1', CaptureTrigger::SHIPMENT), $tcapi, $logger, $this->makeOrderResource());
        $complete->execute($observer);
    }

    /**
     * A partially fulfilled order files once: the second invoice of an order
     * already recorded in TaxCloud must not capture again.
     *
     * The suppressing signal is the taxcloud_captured flag, NOT a count of the
     * order's invoices. Counting could never work here — sales_order_invoice_pay
     * is dispatched from Invoice::register() before the invoice row is written,
     * so the collection the old guard counted was always one short and only
     * engaged from the third invoice on.
     */
    public function testExecuteSkipsSubsequentInvoicePayEventsOnACapturedOrder()
    {
        $order = $this->buildCapturedOrder(invoiceCollectionSize: 1);
        $invoice = $this->createMock(Invoice::class);
        $invoice->method('getOrder')->willReturn($order);

        $observer = $this->buildObserver('sales_order_invoice_pay', ['invoice' => $invoice]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->never())->method('authorizeCapture');

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete($this->buildScopeConfig('1', CaptureTrigger::PAYMENT), $tcapi, $logger, $this->makeOrderResource());
        $complete->execute($observer);
    }

    /**
     * Same rule on the shipment path: a second shipment of an order already
     * recorded in TaxCloud does not re-file the sale.
     */
    public function testExecuteSkipsSubsequentShipmentEventsOnACapturedOrder()
    {
        $order = $this->buildCapturedOrder(shipmentCollectionSize: 2);
        $shipment = $this->createMock(Shipment::class);
        $shipment->method('getOrder')->willReturn($order);

        $observer = $this->buildObserver('sales_order_shipment_save_after', ['shipment' => $shipment]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->never())->method('authorizeCapture');

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete($this->buildScopeConfig('1', CaptureTrigger::SHIPMENT), $tcapi, $logger, $this->makeOrderResource());
        $complete->execute($observer);
    }

    /**
     * A capture that FAILED is retried at the order's next shipment.
     *
     * This is the case the removed shipment count guard swallowed: it skipped
     * every shipment after the first, so an order whose first capture failed
     * was never filed at all — and there is no cron or CLI that would have
     * picked it up later.
     */
    public function testExecuteRetriesCaptureOnTheNextShipmentAfterAFailure()
    {
        $order = $this->buildOrderWithCaptureFlag($captured, shipmentCollectionSize: 2);

        $shipment = $this->createMock(Shipment::class);
        $shipment->method('getOrder')->willReturn($order);
        $observer = $this->buildObserver('sales_order_shipment_save_after', ['shipment' => $shipment]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->exactly(2))
            ->method('authorizeCapture')
            ->willReturnOnConsecutiveCalls(false, true);

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete(
            $this->buildScopeConfig('1', CaptureTrigger::SHIPMENT),
            $tcapi,
            $logger,
            $this->makeOrderResource()
        );

        $complete->execute($observer);
        $this->assertEmpty($captured, 'A failed capture must not flag the order as captured');

        $complete->execute($observer);
        $this->assertSame(1, $captured, 'The retry succeeded, so the order is now flagged');
    }

    /**
     * The invoice path retries identically. Before this change the two paths
     * diverged: the invoice count lagged by one, so a failure got exactly one
     * accidental retry, while the shipment path got none. Neither was designed.
     */
    public function testExecuteRetriesCaptureOnTheNextInvoiceAfterAFailure()
    {
        $order = $this->buildOrderWithCaptureFlag($captured, invoiceCollectionSize: 1);

        $invoice = $this->createMock(Invoice::class);
        $invoice->method('getOrder')->willReturn($order);
        $observer = $this->buildObserver('sales_order_invoice_pay', ['invoice' => $invoice]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->exactly(2))
            ->method('authorizeCapture')
            ->willReturnOnConsecutiveCalls(false, true);

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete(
            $this->buildScopeConfig('1', CaptureTrigger::PAYMENT),
            $tcapi,
            $logger,
            $this->makeOrderResource()
        );

        $complete->execute($observer);
        $this->assertEmpty($captured, 'A failed capture must not flag the order as captured');

        $complete->execute($observer);
        $this->assertSame(1, $captured, 'The retry succeeded, so the order is now flagged');
    }

    /**
     * Capture files under the SHIPMENT's creation time, not the clock at which
     * the observer happened to run. This is what keeps a capture retried in a
     * later month out of that month's filing.
     */
    public function testCaptureOnShipmentFilesUnderTheShipmentsCreatedAt()
    {
        $order = $this->buildOrder(shipmentCollectionSize: 1);
        $shipment = $this->createMock(Shipment::class);
        $shipment->method('getOrder')->willReturn($order);
        $shipment->method('getCreatedAt')->willReturn('2026-03-14 09:15:00');

        $observer = $this->buildObserver('sales_order_shipment_save_after', ['shipment' => $shipment]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->once())
            ->method('authorizeCapture')
            ->with($order, '2026-03-14 09:15:00')
            ->willReturn(true);

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete($this->buildScopeConfig('1', CaptureTrigger::SHIPMENT), $tcapi, $logger, $this->makeOrderResource());
        $complete->execute($observer);
    }

    /**
     * The invoice trigger files under the INVOICE's creation time.
     */
    public function testCaptureOnInvoiceFilesUnderTheInvoicesCreatedAt()
    {
        $order = $this->buildOrder(invoiceCollectionSize: 0);
        $invoice = $this->createMock(Invoice::class);
        $invoice->method('getOrder')->willReturn($order);
        $invoice->method('getCreatedAt')->willReturn('2026-01-31 23:59:00');

        $observer = $this->buildObserver('sales_order_invoice_pay', ['invoice' => $invoice]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->once())
            ->method('authorizeCapture')
            ->with($order, '2026-01-31 23:59:00')
            ->willReturn(true);

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete($this->buildScopeConfig('1', CaptureTrigger::PAYMENT), $tcapi, $logger, $this->makeOrderResource());
        $complete->execute($observer);
    }

    /**
     * The order-creation trigger files under the order's own creation time —
     * and passes null when it has none, which is the normal case here:
     * sales_order_place_after is dispatched before the order is persisted, so
     * created_at is not yet set. The gateways fall back to now.
     */
    public function testCaptureAtOrderPlacementPassesNullWhenTheOrderHasNoCreatedAtYet()
    {
        $order = $this->buildOrder();
        $order->method('getCreatedAt')->willReturn(null);

        $observer = $this->buildObserver('sales_order_place_after', ['order' => $order]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->once())
            ->method('authorizeCapture')
            ->with($order, null)
            ->willReturn(true);

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete($this->buildScopeConfig('1', CaptureTrigger::ORDER_CREATION), $tcapi, $logger, $this->makeOrderResource());
        $complete->execute($observer);
    }

    /**
     * A persisted order at the placement trigger files under its created_at.
     */
    public function testCaptureAtOrderPlacementFilesUnderTheOrdersCreatedAt()
    {
        $order = $this->buildOrder();
        $order->method('getCreatedAt')->willReturn('2026-02-02 08:00:00');

        $observer = $this->buildObserver('sales_order_place_after', ['order' => $order]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->once())
            ->method('authorizeCapture')
            ->with($order, '2026-02-02 08:00:00')
            ->willReturn(true);

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete($this->buildScopeConfig('1', CaptureTrigger::ORDER_CREATION), $tcapi, $logger, $this->makeOrderResource());
        $complete->execute($observer);
    }

    /**
     * A second qualifying event on an already-captured order must not capture
     * the sale again.
     *
     * The observer's only dedupe is a count of invoices / shipments on the
     * order, and there are real journeys where that count does not distinguish
     * the second visit from the first. Two are proven at the integration level
     * (see CaptureOnInvoiceShapesTest and CaptureTriggerChangedMidLifecycleTest):
     *
     *   - a second invoice, because sales_order_invoice_pay is dispatched from
     *     Invoice::register() BEFORE the invoice is persisted, so the collection
     *     the guard counts is always one short;
     *   - an order captured at placement whose store then switches to capturing
     *     on shipment, which makes the shipment event newly eligible.
     *
     * The signal that survives all of them is the taxcloud_captured flag the
     * observer itself writes. Capturing twice files the same sale twice on the
     * merchant's TaxCloud account.
     */
    public function testExecuteDoesNotCaptureAgainWhenTheSameEventArrivesTwice()
    {
        $order = $this->buildOrder(shipmentCollectionSize: 1);
        $captured = 0;
        $order->method('getData')->willReturnCallback(
            static function ($key) use (&$captured) {
                return $key === 'taxcloud_captured' ? $captured : null;
            }
        );
        $order->method('setData')->willReturnCallback(
            static function ($key, $value = null) use (&$captured) {
                if ($key === 'taxcloud_captured') {
                    $captured = $value;
                }
            }
        );

        $shipment = $this->createMock(Shipment::class);
        $shipment->method('getOrder')->willReturn($order);
        $observer = $this->buildObserver('sales_order_shipment_save_after', ['shipment' => $shipment]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->once())
            ->method('authorizeCapture')
            ->with($order)
            ->willReturn(true);

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete(
            $this->buildScopeConfig('1', CaptureTrigger::SHIPMENT),
            $tcapi,
            $logger,
            $this->makeOrderResource()
        );

        $complete->execute($observer);
        $complete->execute($observer);
    }

    /**
     * The same guard from the other side: an order already flagged as captured
     * must not be captured again on a later lifecycle event, whatever put the
     * flag there.
     */
    public function testExecuteSkipsCaptureWhenTheOrderIsAlreadyFlaggedAsCaptured()
    {
        $order = $this->buildOrder(shipmentCollectionSize: 1);
        $order->method('getData')->willReturnCallback(
            static fn ($key) => $key === 'taxcloud_captured' ? 1 : null
        );

        $shipment = $this->createMock(Shipment::class);
        $shipment->method('getOrder')->willReturn($order);
        $observer = $this->buildObserver('sales_order_shipment_save_after', ['shipment' => $shipment]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->never())->method('authorizeCapture');

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete(
            $this->buildScopeConfig('1', CaptureTrigger::SHIPMENT),
            $tcapi,
            $logger,
            $this->makeOrderResource()
        );
        $complete->execute($observer);
    }

    /**
     * Section 4.7: enabled=0 — all three events must skip.
     */
    public function testExecuteDoesNothingWhenModuleDisabled()
    {
        $eventNames = [
            'sales_order_place_after',
            'sales_order_invoice_pay',
            'sales_order_shipment_save_after',
        ];
        foreach ($eventNames as $eventName) {
            $order = $this->buildOrder(invoiceCollectionSize: 1, shipmentCollectionSize: 1);
            $invoice = $this->createMock(Invoice::class);
            $invoice->method('getOrder')->willReturn($order);
            $shipment = $this->createMock(Shipment::class);
            $shipment->method('getOrder')->willReturn($order);
            $observer = $this->buildObserver($eventName, [
                'order' => $order,
                'invoice' => $invoice,
                'shipment' => $shipment,
            ]);

            $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
            $tcapi->expects($this->never())->method('authorizeCapture');

            $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

            $complete = new Complete(
                $this->buildScopeConfig('0', CaptureTrigger::ORDER_CREATION),
                $tcapi,
                $logger,
                $this->makeOrderResource()
            );
            $complete->execute($observer);
        }
    }

    /**
     * Section 11.3: with logging=0, nothing the observer emits reaches the
     * TaxCloud channel. The observer logs unconditionally and the injected
     * GatewayLogger is what suppresses it, so this drives the observer through
     * the real proxy rather than a bare Logger.
     */
    public function testNothingReachesTheTaxcloudChannelWhenLoggingDisabled()
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnMap([
            ['tax/taxcloud_settings/enabled', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, '1'],
            ['tax/taxcloud_settings/logging', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, '0'],
            ['tax/taxcloud_settings/capture_trigger', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, CaptureTrigger::ORDER_CREATION],
        ]);
        $config = new \Taxcloud\Magento2\Model\Config\TaxcloudConfig($scopeConfig);

        $order = $this->buildOrder();
        $observer = $this->buildObserver('sales_order_place_after', ['order' => $order]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);

        // The channel behind the proxy — must never receive anything.
        $channel = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);
        $channel->expects($this->never())->method('log');
        $channel->expects($this->never())->method('info');

        $gatedLogger = new \Taxcloud\Magento2\Model\Logging\GatewayLogger($channel, $config);

        (new Complete($config, $tcapi, $gatedLogger, $this->makeOrderResource()))->execute($observer);
    }

    /**
     * Section 4.8: empty/null capture_trigger falls back to ORDER_CREATION.
     * Covers Complete.php:109-111.
     */
    public function testExecuteFallsBackToOrderCreationTriggerWhenConfigEmpty()
    {
        $order = $this->buildOrder();
        $observer = $this->buildObserver('sales_order_place_after', ['order' => $order]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->once())->method('authorizeCapture')->with($order);

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        // capture_trigger is null — must default to order_creation
        $complete = new Complete($this->buildScopeConfig('1', null), $tcapi, $logger, $this->makeOrderResource());
        $complete->execute($observer);
    }

    /**
     * A stored value that is not one of the three declared options must land on
     * the order-creation default rather than disabling capture outright.
     *
     * Two different fallbacks are in play and both have to hold: TaxcloudConfig
     * substitutes the default for null/'', and the observer's isset() on the
     * trigger-to-event map catches anything else — a hand-edited core_config_data
     * row, or a value left behind by an older release. Losing capture entirely
     * means the sale is never reported, which is the expensive direction to fail
     * in.
     *
     * @dataProvider unrecognizedTriggerProvider
     */
    #[DataProvider('unrecognizedTriggerProvider')]
    public function testExecuteFallsBackToOrderCreationForUnrecognizedTriggerValues($stored)
    {
        $order = $this->buildOrder();
        $observer = $this->buildObserver('sales_order_place_after', ['order' => $order]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->once())->method('authorizeCapture')->with($order);

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete(
            $this->buildScopeConfig('1', $stored),
            $tcapi,
            $logger,
            $this->makeOrderResource()
        );
        $complete->execute($observer);
    }

    /**
     * @return array
     */
    public static function unrecognizedTriggerProvider(): array
    {
        return [
            'empty string' => [''],
            'unknown keyword' => ['bogus'],
            // The field was a select before it grew a third option; a boolean-ish
            // leftover must not silently stop capture.
            'legacy boolean' => ['1'],
            'wrong case' => ['ORDER_CREATION'],
        ];
    }

    /**
     * Every option the admin dropdown offers must actually be routable.
     *
     * The source model and the observer's trigger-to-event map are two separate
     * lists that have to agree. Adding a fourth option to the dropdown without
     * teaching the observer about it would not fail any existing test — the
     * unknown value would quietly fall back to capturing on order creation,
     * which is precisely the behavior the merchant chose against.
     *
     * @dataProvider declaredTriggerProvider
     */
    #[DataProvider('declaredTriggerProvider')]
    public function testEveryDeclaredTriggerCapturesOnAnEventOfItsOwn(string $trigger)
    {
        $eventsForTrigger = [];

        foreach (self::ALL_LIFECYCLE_EVENTS as $eventName) {
            if ($this->capturesOn($trigger, $eventName)) {
                $eventsForTrigger[] = $eventName;
            }
        }

        $this->assertNotEmpty(
            $eventsForTrigger,
            sprintf(
                'The "%s" option is offered in the admin dropdown but no lifecycle event captures for it — '
                . 'Complete::$triggerToEvent is missing an entry, so the setting silently degrades to '
                . 'capturing on order creation.',
                $trigger
            )
        );
        $this->assertCount(
            1,
            $eventsForTrigger,
            sprintf('The "%s" option must capture on exactly one event, got: %s', $trigger, implode(', ', $eventsForTrigger))
        );
    }

    /**
     * Distinct options must not collide on the same event, or one of them is
     * unreachable in practice.
     */
    public function testTheThreeTriggersCaptureOnThreeDifferentEvents()
    {
        $captureEvents = [];

        foreach (self::declaredTriggerProvider() as [$trigger]) {
            foreach (self::ALL_LIFECYCLE_EVENTS as $eventName) {
                if ($this->capturesOn($trigger, $eventName)) {
                    $captureEvents[$trigger] = $eventName;
                }
            }
        }

        $this->assertCount(
            3,
            array_unique($captureEvents),
            'Each capture trigger must own a distinct lifecycle event; got ' . json_encode($captureEvents)
        );
    }

    /**
     * @return array
     */
    public static function declaredTriggerProvider(): array
    {
        $cases = [];
        foreach ((new CaptureTrigger())->toOptionArray() as $option) {
            $cases[(string) $option['value']] = [(string) $option['value']];
        }

        return $cases;
    }

    /**
     * capture_trigger itself is read against the ORDER's store.
     *
     * Same hazard as enabled and calculations_only: the invoice and shipment
     * events run in admin, where the ambient store is the default view. Here the
     * default scope says order_creation and the order's store says shipment — an
     * implementation that dropped the $store argument would read order_creation,
     * decide sales_order_shipment_save_after is the wrong event, and never
     * capture the sale at all.
     */
    public function testCaptureTriggerIsReadAgainstTheOrderStore()
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnMap([
            ['tax/taxcloud_settings/enabled', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, '1'],
            ['tax/taxcloud_settings/logging', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, '0'],
            ['tax/taxcloud_settings/calculations_only', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, '0'],
            ['tax/taxcloud_settings/capture_trigger', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, CaptureTrigger::SHIPMENT],
            ['tax/taxcloud_settings/capture_trigger', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, null, CaptureTrigger::ORDER_CREATION],
        ]);

        $order = $this->buildOrder(shipmentCollectionSize: 1);
        $shipment = $this->createMock(Shipment::class);
        $shipment->method('getOrder')->willReturn($order);
        $observer = $this->buildObserver('sales_order_shipment_save_after', ['shipment' => $shipment]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->once())->method('authorizeCapture')->with($order);

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete(
            new \Taxcloud\Magento2\Model\Config\TaxcloudConfig($scopeConfig),
            $tcapi,
            $logger,
            $this->makeOrderResource()
        );
        $complete->execute($observer);
    }

    /**
     * A failure to persist taxcloud_captured must not escape the observer.
     *
     * The capture already succeeded in TaxCloud by this point; letting the
     * exception out would abort the order placement (or the invoice/shipment
     * save) over a bookkeeping column, turning a reported sale into a failed
     * checkout. The cancel flow degrades to the OrderDetails fallback instead.
     */
    public function testExecuteSwallowsAndLogsAFailureToPersistTheCapturedFlag()
    {
        $order = $this->buildOrder();
        $order->method('getIncrementId')->willReturn('100000042');
        $observer = $this->buildObserver('sales_order_place_after', ['order' => $order]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->method('authorizeCapture')->with($order)->willReturn(true);

        $orderResource = $this->createMock(\Magento\Sales\Model\ResourceModel\Order::class);
        $orderResource->method('saveAttribute')
            ->willThrowException(new \RuntimeException('deadlock on sales_order'));

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->stringContains('100000042'));

        $complete = new Complete(
            $this->buildScopeConfig('1', CaptureTrigger::ORDER_CREATION),
            $tcapi,
            $logger,
            $orderResource
        );

        $complete->execute($observer);
    }

    /**
     * An order placed before rules existed (no stored outcome) on a store that
     * does not report orders is never captured, on any trigger.
     *
     * The gate is checked after the trigger routing, so this has to hold for
     * whichever event the store is configured to capture on — a gate that only
     * covered order_creation would still push the sale for a store configured
     * to capture on payment or shipment.
     *
     * @dataProvider triggerProvider
     */
    #[DataProvider('triggerProvider')]
    public function testLegacyOrderOnANonReportingStoreIsNotCaptured(string $trigger, string $eventName)
    {
        $observer = $this->buildObserverForTrigger($eventName);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->never())->method('authorizeCapture');

        // No capture means no capture flag: the cancel flow reads taxcloud_captured
        // to decide whether to reverse, so writing it here would arm a Returned
        // call for a sale TaxCloud never received.
        $orderResource = $this->createMock(\Magento\Sales\Model\ResourceModel\Order::class);
        $orderResource->expects($this->never())->method('saveAttribute');

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete(
            $this->buildScopeConfig('1', $trigger, '1'),
            $tcapi,
            $logger,
            $orderResource
        );
        $complete->execute($observer);
    }

    /**
     * An order placed while TaxCloud was off for its store view (no stored
     * outcome, placed after the installation began recording outcomes) is
     * never captured when it is invoiced or shipped after TaxCloud is turned
     * on — even on a store that reports by default. TaxCloud priced nothing
     * for it; on v3 REST the capture would file Magento's tax as a live sale.
     *
     * @dataProvider fulfillmentTriggerProvider
     */
    #[DataProvider('fulfillmentTriggerProvider')]
    public function testAnOrderPlacedBeforeGoLiveIsNotCapturedWhenFulfilled(string $trigger, string $eventName)
    {
        $order = $this->buildOrder(0, 0, ['created_at' => '2026-12-12 08:30:00']);
        $order->method('getCreatedAt')->willReturn('2026-12-12 08:30:00');
        $document = $this->createMock($eventName === 'sales_order_invoice_pay' ? Invoice::class : Shipment::class);
        $document->method('getOrder')->willReturn($order);
        $observer = $this->buildObserver(
            $eventName,
            [$eventName === 'sales_order_invoice_pay' ? 'invoice' : 'shipment' => $document]
        );

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->never())->method('authorizeCapture');

        $orderResource = $this->createMock(\Magento\Sales\Model\ResourceModel\Order::class);
        $orderResource->expects($this->never())->method('saveAttribute');

        $messages = [];
        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);
        $logger->method('info')->willReturnCallback(static function ($message) use (&$messages) {
            $messages[] = $message;
        });

        $complete = new Complete(
            $this->buildScopeConfig('1', $trigger, '0', '2026-12-11 10:00:00'),
            $tcapi,
            $logger,
            $orderResource
        );
        $complete->execute($observer);

        $this->assertStringContainsString(
            'placed before TaxCloud was turned on for its store view',
            implode("\n", $messages)
        );
    }

    /**
     * The same order placed before the cut-off is a legacy one, possibly
     * placed with TaxCloud on before outcomes were recorded: it still
     * captures on a reporting store. Pins the skip to the cut-off rather than
     * to the missing outcome alone.
     *
     * @dataProvider fulfillmentTriggerProvider
     */
    #[DataProvider('fulfillmentTriggerProvider')]
    public function testALegacyOrderPlacedBeforeTheCutoffIsStillCapturedWhenFulfilled(string $trigger, string $eventName)
    {
        $order = $this->buildOrder(0, 0, ['created_at' => '2026-12-10 08:30:00']);
        $order->method('getCreatedAt')->willReturn('2026-12-10 08:30:00');
        $document = $this->createMock($eventName === 'sales_order_invoice_pay' ? Invoice::class : Shipment::class);
        $document->method('getOrder')->willReturn($order);
        $observer = $this->buildObserver(
            $eventName,
            [$eventName === 'sales_order_invoice_pay' ? 'invoice' : 'shipment' => $document]
        );

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->once())->method('authorizeCapture')->with($order);

        $complete = new Complete(
            $this->buildScopeConfig('1', $trigger, '0', '2026-12-11 10:00:00'),
            $tcapi,
            $this->createMock(\Taxcloud\Magento2\Logger\Logger::class),
            $this->makeOrderResource()
        );
        $complete->execute($observer);
    }

    /**
     * @return array
     */
    public static function fulfillmentTriggerProvider(): array
    {
        return [
            'payment' => [CaptureTrigger::PAYMENT, 'sales_order_invoice_pay'],
            'shipment' => [CaptureTrigger::SHIPMENT, 'sales_order_shipment_save_after'],
        ];
    }

    /**
     * An order whose stored outcome keeps it from TaxCloud is never captured,
     * on any trigger, even on a store that reports by default.
     *
     * @dataProvider notReportedOutcomeTriggerProvider
     */
    #[DataProvider('notReportedOutcomeTriggerProvider')]
    public function testStoredNonReportOutcomeIsNotCaptured(string $outcome, string $trigger, string $eventName)
    {
        $observer = $this->buildObserverForTrigger($eventName, [
            'taxcloud_outcome' => $outcome,
            'taxcloud_outcome_rule_name' => 'Amazon',
        ]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->never())->method('authorizeCapture');

        $orderResource = $this->createMock(\Magento\Sales\Model\ResourceModel\Order::class);
        $orderResource->expects($this->never())->method('saveAttribute');

        $messages = [];
        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);
        $logger->method('info')->willReturnCallback(static function ($message) use (&$messages) {
            $messages[] = $message;
        });

        $complete = new Complete(
            $this->buildScopeConfig('1', $trigger, '0'),
            $tcapi,
            $logger,
            $orderResource
        );
        $complete->execute($observer);

        // The log names the outcome and the rule, so "why was this not
        // captured?" is answered by the log alone.
        $this->assertStringContainsString(
            'outcome: ' . $outcome . ', rule "Amazon"',
            implode("\n", $messages)
        );
    }

    /**
     * @return array
     */
    public static function triggerProvider(): array
    {
        return [
            'order creation' => [CaptureTrigger::ORDER_CREATION, 'sales_order_place_after'],
            'payment' => [CaptureTrigger::PAYMENT, 'sales_order_invoice_pay'],
            'shipment' => [CaptureTrigger::SHIPMENT, 'sales_order_shipment_save_after'],
        ];
    }

    /**
     * @return array
     */
    public static function notReportedOutcomeTriggerProvider(): array
    {
        $cases = [];
        foreach (['calculate_only', 'skip'] as $outcome) {
            foreach (self::triggerProvider() as $name => [$trigger, $event]) {
                $cases[$outcome . ' / ' . $name] = [$outcome, $trigger, $event];
            }
        }
        return $cases;
    }

    /**
     * A stored Report outcome is captured even when the store no longer
     * reports by default: a Report rule decided it at placement.
     */
    public function testStoredReportOutcomeIsCapturedOnANonReportingStore()
    {
        $order = $this->buildOrder(0, 0, ['taxcloud_outcome' => 'report']);
        $observer = $this->buildObserver('sales_order_place_after', ['order' => $order]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->once())->method('authorizeCapture')->with($order);

        $complete = new Complete(
            $this->buildScopeConfig('1', CaptureTrigger::ORDER_CREATION, '1'),
            $tcapi,
            $this->createMock(\Taxcloud\Magento2\Logger\Logger::class),
            $this->makeOrderResource()
        );
        $complete->execute($observer);
    }

    /**
     * With the store reporting, a legacy order still captures — this is what
     * pins the gate to the setting rather than to some unrelated early return.
     */
    public function testLegacyOrderOnAReportingStoreIsCaptured()
    {
        $order = $this->buildOrder();
        $observer = $this->buildObserver('sales_order_place_after', ['order' => $order]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->once())->method('authorizeCapture')->with($order);

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete(
            $this->buildScopeConfig('1', CaptureTrigger::ORDER_CREATION, '0'),
            $tcapi,
            $logger,
            $this->makeOrderResource()
        );
        $complete->execute($observer);
    }

    /**
     * The store setting is read against the ORDER's store, not the ambient one.
     *
     * Only store 2 (the order's) is mapped to not reporting; the default scope
     * says otherwise. An implementation that dropped the $store argument would
     * read the unmapped default and go on to capture.
     */
    public function testStoreSettingIsReadAgainstTheOrderStore()
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnMap([
            ['tax/taxcloud_settings/enabled', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, '1'],
            ['tax/taxcloud_settings/logging', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, '0'],
            ['tax/taxcloud_settings/capture_trigger', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, CaptureTrigger::ORDER_CREATION],
            ['tax/taxcloud_settings/calculations_only', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, '1'],
            ['tax/taxcloud_settings/calculations_only', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, null, '0'],
        ]);

        $order = $this->buildOrder();
        $observer = $this->buildObserver('sales_order_place_after', ['order' => $order]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->never())->method('authorizeCapture');

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $complete = new Complete(
            new \Taxcloud\Magento2\Model\Config\TaxcloudConfig($scopeConfig),
            $tcapi,
            $logger,
            $this->makeOrderResource()
        );
        $complete->execute($observer);
    }

    /**
     * Orders placed without quote submission get their outcome at
     * sales_order_place_after, before the capture gate reads it; other
     * lifecycle events never record one.
     *
     * @dataProvider triggerProvider
     */
    #[DataProvider('triggerProvider')]
    public function testOutcomeIsRecordedOnlyAtPlacement(string $trigger, string $eventName)
    {
        $observer = $this->buildObserverForTrigger($eventName);

        $recorder = $this->createMock(\Taxcloud\Magento2\Model\OrderRule\OutcomeRecorder::class);
        $recorder->expects($eventName === 'sales_order_place_after' ? $this->once() : $this->never())
            ->method('record');

        $complete = new Complete(
            $this->buildScopeConfig('1', $trigger, '0'),
            $this->createMock(\Taxcloud\Magento2\Model\Api::class),
            $this->createMock(\Taxcloud\Magento2\Logger\Logger::class),
            $this->makeOrderResource(),
            null,
            $recorder
        );
        $complete->execute($observer);
    }

    /**
     * A failure recording the outcome never stops the capture flow.
     */
    public function testRecorderFailureDoesNotBlockCapture()
    {
        $order = $this->buildOrder();
        $observer = $this->buildObserver('sales_order_place_after', ['order' => $order]);

        $recorder = $this->createMock(\Taxcloud\Magento2\Model\OrderRule\OutcomeRecorder::class);
        $recorder->method('record')->willThrowException(new \RuntimeException('db down'));

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->once())->method('authorizeCapture');

        $complete = new Complete(
            $this->buildScopeConfig('1', CaptureTrigger::ORDER_CREATION, '0'),
            $tcapi,
            $this->createMock(\Taxcloud\Magento2\Logger\Logger::class),
            $this->makeOrderResource(),
            null,
            $recorder
        );
        $complete->execute($observer);
    }

    /**
     * Run the observer once for the given trigger/event pair and report whether
     * it reached authorizeCapture. Used by the routing-contract tests to probe
     * the whole trigger x event matrix without asserting inside the loop.
     */
    private function capturesOn(string $trigger, string $eventName): bool
    {
        $captured = false;

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->method('authorizeCapture')->willReturnCallback(
            static function () use (&$captured) {
                $captured = true;
                return true;
            }
        );

        $complete = new Complete(
            $this->buildScopeConfig('1', $trigger),
            $tcapi,
            $this->createMock(\Taxcloud\Magento2\Logger\Logger::class),
            $this->makeOrderResource()
        );
        $complete->execute($this->buildObserverForTrigger($eventName));

        return $captured;
    }

    /**
     * Build the observer each capture trigger listens on, with the order shaped
     * so the observer's first-invoice / first-shipment dedupe lets it through.
     */
    private function buildObserverForTrigger(string $eventName, array $orderData = []): \Magento\Framework\Event\Observer
    {
        if ($eventName === 'sales_order_invoice_pay') {
            $order = $this->buildOrder(1, 0, $orderData);
            $invoice = $this->createMock(Invoice::class);
            $invoice->method('getOrder')->willReturn($order);
            return $this->buildObserver($eventName, ['invoice' => $invoice]);
        }

        if ($eventName === 'sales_order_shipment_save_after') {
            $order = $this->buildOrder(0, 1, $orderData);
            $shipment = $this->createMock(Shipment::class);
            $shipment->method('getOrder')->willReturn($order);
            return $this->buildObserver($eventName, ['shipment' => $shipment]);
        }

        return $this->buildObserver($eventName, ['order' => $this->buildOrder(0, 0, $orderData)]);
    }

    /**
     * The capture outcome is logged at info/warning, so Basic logging shows
     * whether the order reached TaxCloud without Advanced response bodies.
     *
     * @dataProvider captureOutcomes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('captureOutcomes')]
    public function testExecuteLogsTheCaptureOutcome(bool $captured, string $level, string $message)
    {
        $order = $this->buildOrder();
        $order->method('getIncrementId')->willReturn('100000077');
        $observer = $this->buildObserver('sales_order_place_after', ['order' => $order]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->method('authorizeCapture')->willReturn($captured);

        $logged = [];
        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);
        foreach (['info', 'warning'] as $method) {
            $logger->method($method)->willReturnCallback(function ($text) use (&$logged, $method) {
                $logged[] = [$method, $text];
            });
        }

        (new Complete(
            $this->buildScopeConfig('1', CaptureTrigger::ORDER_CREATION),
            $tcapi,
            $logger,
            $this->makeOrderResource()
        ))->execute($observer);

        $this->assertContains([$level, $message], $logged);
    }

    public static function captureOutcomes(): array
    {
        return [
            'captured' => [true, 'info', 'Order 100000077 captured in TaxCloud'],
            'not captured' => [false, 'warning', 'Order 100000077 was NOT captured in TaxCloud (see the error above)'],
        ];
    }
}
