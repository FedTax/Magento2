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
use Taxcloud\Magento2\Model\Config\TaxcloudConfig;
use Taxcloud\Magento2\Observer\Sales\Refund;

/**
 * Coverage for the Refund observer — fires on sales_order_creditmemo_refund and
 * forwards the credit memo to Api::returnOrder.
 */
#[AllowMockObjectsWithoutExpectations]
class RefundTest extends TestCase
{
    /**
     * Store id carried by the credit memo's order. The config map is keyed on
     * it, so a regression back to ambient-store (null-scope) config reads
     * resolves enabled to null and the tests fail.
     */
    private const ORDER_STORE_ID = 2;

    private function buildObserver($creditmemo): \Magento\Framework\Event\Observer
    {
        $event = new \Magento\Framework\Event(['creditmemo' => $creditmemo]);

        $observer = $this->createMock(\Magento\Framework\Event\Observer::class);
        $observer->method('getEvent')->willReturn($event);
        return $observer;
    }

    /**
     * A credit memo whose order lives on store ORDER_STORE_ID.
     */
    private function buildCreditmemo(array $orderData = []): \Magento\Sales\Model\Order\Creditmemo
    {
        $order = $this->createMock(\Magento\Sales\Model\Order::class);
        $order->method('getStoreId')->willReturn(self::ORDER_STORE_ID);
        $order->method('getIncrementId')->willReturn('100000077');
        $order->method('getData')->willReturnCallback(static function ($key) use ($orderData) {
            return $orderData[$key] ?? null;
        });
        $order->method('getCreatedAt')->willReturn($orderData['created_at'] ?? null);

        $creditmemo = $this->createMock(\Magento\Sales\Model\Order\Creditmemo::class);
        $creditmemo->method('getOrder')->willReturn($order);
        return $creditmemo;
    }

    /**
     * A TaxcloudConfig whose store-2-scoped enabled and calculations_only
     * ("do not report") flags are $enabled / $calculationsOnly.
     */
    private function buildConfig(
        string $enabled,
        string $calculationsOnly = '0',
        ?string $outcomesRecordedSince = null
    ): TaxcloudConfig {
        $scopeConfig = $this->createMock(\Magento\Framework\App\Config\ScopeConfigInterface::class);
        $scopeConfig->method('getValue')
            ->willReturnMap([
                ['tax/taxcloud_internal/outcomes_recorded_since', 'default', null, $outcomesRecordedSince],
                ['tax/taxcloud_settings/enabled', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, $enabled],
                ['tax/taxcloud_settings/logging', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, '0'],
                ['tax/taxcloud_settings/calculations_only', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, $calculationsOnly],
            ]);
        return new TaxcloudConfig($scopeConfig);
    }

    /**
     * A1.1: when the module is disabled on the order's store, the credit memo
     * must not be forwarded.
     */
    public function testExecuteDoesNothingWhenModuleDisabled()
    {
        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->never())->method('returnOrder');

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $observer = $this->buildObserver($this->buildCreditmemo());

        $refund = new Refund($this->buildConfig('0'), $tcapi, $logger);
        $refund->execute($observer);
    }

    /**
     * A1.2: enabled — Api::returnOrder is called exactly once with the credit memo
     * from the event.
     */
    public function testExecuteCallsReturnOrderWithCreditmemo()
    {
        $creditmemo = $this->buildCreditmemo();

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->once())
            ->method('returnOrder')
            ->with($creditmemo);

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $observer = $this->buildObserver($creditmemo);

        $refund = new Refund($this->buildConfig('1'), $tcapi, $logger);
        $refund->execute($observer);
    }

    /**
     * A1.3: enabled — even when Api::returnOrder throws, the observer must not
     * propagate the exception (the refund flow has already committed in Magento;
     * a TaxCloud SOAP failure should not block the refund UX).
     */
    public function testExecuteSwallowsThrownExceptions()
    {
        $creditmemo = $this->buildCreditmemo();

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->method('returnOrder')->willThrowException(new \RuntimeException('TaxCloud unavailable'));

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $observer = $this->buildObserver($creditmemo);

        $refund = new Refund($this->buildConfig('1'), $tcapi, $logger);
        $refund->execute($observer);
        $this->assertTrue(true, 'Refund observer must not propagate Api::returnOrder exceptions');
    }

    /**
     * An order placed before rules existed, on a store that does not report:
     * the sale was never sent to TaxCloud, so there is nothing to reverse.
     */
    public function testLegacyOrderOnANonReportingStoreIsNotReturned()
    {
        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->never())->method('returnOrder');

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $observer = $this->buildObserver($this->buildCreditmemo());

        $refund = new Refund($this->buildConfig('1', '1'), $tcapi, $logger);
        $refund->execute($observer);
    }

    /**
     * An order whose stored outcome keeps it from TaxCloud is never returned,
     * even on a store that reports by default.
     *
     * @dataProvider notReportedOutcomeProvider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('notReportedOutcomeProvider')]
    public function testStoredNonReportOutcomeIsNotReturned(string $outcome)
    {
        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->never())->method('returnOrder');

        $messages = [];
        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);
        $logger->method('info')->willReturnCallback(static function ($message) use (&$messages) {
            $messages[] = $message;
        });

        $observer = $this->buildObserver($this->buildCreditmemo([
            'taxcloud_outcome' => $outcome,
            'taxcloud_outcome_rule_name' => 'Wholesale',
        ]));

        (new Refund($this->buildConfig('1', '0'), $tcapi, $logger))->execute($observer);

        // Named by the order: the credit memo has no number yet at this point.
        $this->assertStringContainsString(
            'Skipping returnOrder for order 100000077 (outcome: ' . $outcome . ', rule "Wholesale")',
            implode("\n", $messages)
        );
    }

    /**
     * An order placed while TaxCloud was off for its store view was never
     * filed, so its refund sends no return either — even on a reporting store.
     */
    public function testAnOrderPlacedBeforeGoLiveIsNotReturned()
    {
        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->never())->method('returnOrder');

        $messages = [];
        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);
        $logger->method('info')->willReturnCallback(static function ($message) use (&$messages) {
            $messages[] = $message;
        });

        $observer = $this->buildObserver($this->buildCreditmemo(['created_at' => '2026-12-12 08:30:00']));

        (new Refund($this->buildConfig('1', '0', '2026-12-11 10:00:00'), $tcapi, $logger))->execute($observer);

        $this->assertStringContainsString(
            'Skipping returnOrder for order 100000077 (placed before TaxCloud was turned on for its store view)',
            implode("\n", $messages)
        );
    }

    /**
     * @return array
     */
    public static function notReportedOutcomeProvider(): array
    {
        return [
            'calculate only' => ['calculate_only'],
            'skip' => ['skip'],
        ];
    }

    /**
     * A stored Report outcome is returned even on a store that no longer
     * reports by default.
     */
    public function testStoredReportOutcomeIsReturnedOnANonReportingStore()
    {
        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->once())->method('returnOrder')->willReturn(true);

        $observer = $this->buildObserver($this->buildCreditmemo(['taxcloud_outcome' => 'report']));

        (new Refund($this->buildConfig('1', '1'), $tcapi, $this->createMock(\Taxcloud\Magento2\Logger\Logger::class)))
            ->execute($observer);
    }

    /**
     * The store setting is read against the ORDER's store, not the ambient one.
     *
     * Credit memos are issued from the admin, where the ambient store is the
     * default view — only store 2 is mapped to not reporting here, so an
     * implementation that dropped the $store argument would call Returned.
     */
    public function testStoreSettingIsReadAgainstTheOrderStore()
    {
        $scopeConfig = $this->createMock(\Magento\Framework\App\Config\ScopeConfigInterface::class);
        $scopeConfig->method('getValue')
            ->willReturnMap([
                ['tax/taxcloud_settings/enabled', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, '1'],
                ['tax/taxcloud_settings/logging', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, '0'],
                ['tax/taxcloud_settings/calculations_only', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, self::ORDER_STORE_ID, '1'],
                ['tax/taxcloud_settings/calculations_only', \Magento\Store\Model\ScopeInterface::SCOPE_STORE, null, '0'],
            ]);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->expects($this->never())->method('returnOrder');

        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);

        $observer = $this->buildObserver($this->buildCreditmemo());

        $refund = new Refund(new TaxcloudConfig($scopeConfig), $tcapi, $logger);
        $refund->execute($observer);
    }

    /**
     * The refund outcome is logged, naming the order: the credit memo has no
     * number yet when this observer runs.
     *
     * @dataProvider refundOutcomes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refundOutcomes')]
    public function testExecuteLogsTheRefundOutcome(bool $recorded, string $level, string $message)
    {
        $order = $this->createMock(\Magento\Sales\Model\Order::class);
        $order->method('getStoreId')->willReturn(self::ORDER_STORE_ID);
        $order->method('getIncrementId')->willReturn('100000077');
        $creditmemo = $this->createMock(\Magento\Sales\Model\Order\Creditmemo::class);
        $creditmemo->method('getOrder')->willReturn($order);

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->method('returnOrder')->willReturn($recorded);

        $logged = [];
        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);
        foreach (['info', 'warning'] as $method) {
            $logger->method($method)->willReturnCallback(function ($text) use (&$logged, $method) {
                $logged[] = [$method, $text];
            });
        }

        (new Refund($this->buildConfig('1'), $tcapi, $logger))->execute($this->buildObserver($creditmemo));

        $this->assertContains([$level, $message], $logged);
    }

    /**
     * A return the gateway skipped (an adjustment-only credit memo) succeeds
     * without reaching TaxCloud: the outcome line says nothing was reported,
     * and why, rather than claiming the refund was recorded.
     */
    public function testExecuteLogsThatASkippedRefundReportedNothing()
    {
        $order = $this->createMock(\Magento\Sales\Model\Order::class);
        $order->method('getStoreId')->willReturn(self::ORDER_STORE_ID);
        $order->method('getIncrementId')->willReturn('100000078');
        $creditmemo = $this->createMock(\Magento\Sales\Model\Order\Creditmemo::class);
        $creditmemo->method('getOrder')->willReturn($order);
        $creditmemo->method('getData')->willReturnCallback(static function ($key = '') {
            return $key === \Taxcloud\Magento2\Model\Gateway\RequestBuilder::RETURN_SKIPPED_KEY
                ? 'credit memo refunds no items or shipping'
                : null;
        });

        $tcapi = $this->createMock(\Taxcloud\Magento2\Model\Api::class);
        $tcapi->method('returnOrder')->willReturn(true);

        $logged = [];
        $logger = $this->createMock(\Taxcloud\Magento2\Logger\Logger::class);
        foreach (['info', 'warning'] as $method) {
            $logger->method($method)->willReturnCallback(function ($text) use (&$logged, $method) {
                $logged[] = [$method, $text];
            });
        }

        (new Refund($this->buildConfig('1'), $tcapi, $logger))->execute($this->buildObserver($creditmemo));

        $this->assertContains(
            ['info', 'Refund for order 100000078: nothing to report to TaxCloud (credit memo refunds no items or shipping)'],
            $logged
        );
        $this->assertNotContains(['info', 'Refund for order 100000078 recorded in TaxCloud'], $logged);
    }

    public static function refundOutcomes(): array
    {
        return [
            'recorded' => [true, 'info', 'Refund for order 100000077 recorded in TaxCloud'],
            'not recorded' => [false, 'warning', 'Refund for order 100000077 was NOT recorded in TaxCloud'],
        ];
    }
}
