<?php
/**
 * Taxcloud_Magento2
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 */

namespace Taxcloud\Magento2\Test\Unit\Model\OrderRule;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Taxcloud\Magento2\Model\Config\TaxcloudConfig;
use Taxcloud\Magento2\Model\OrderRule\ReportingPolicy;
use Taxcloud\Magento2\Setup\Patch\Data\RecordOutcomeRecordingCutoff;
use Taxcloud\Magento2\Test\Unit\Double\OrderDouble;

#[AllowMockObjectsWithoutExpectations]
class ReportingPolicyTest extends TestCase
{
    private function order(array $data): OrderDouble
    {
        $order = $this->getMockBuilder(OrderDouble::class)->onlyMethods(['getStoreId'])->getMock();
        $order->method('getStoreId')->willReturn(5);
        $order->setData($data);
        return $order;
    }

    /**
     * @dataProvider outcomeProvider
     */
    #[DataProvider('outcomeProvider')]
    public function testAStoredOutcomeDecidesRegardlessOfTheStore(string $outcome, bool $reported)
    {
        $config = $this->createMock(TaxcloudConfig::class);
        $config->expects($this->never())->method('isReportingByDefault');

        $this->assertSame($reported, (new ReportingPolicy($config))->isReported($this->order(['taxcloud_outcome' => $outcome])));
    }

    public static function outcomeProvider(): array
    {
        return [
            'report' => ['report', true],
            'calculate only' => ['calculate_only', false],
            'skip' => ['skip', false],
        ];
    }

    /**
     * Orders placed before rules existed keep their old behaviour: the order's
     * store setting decides.
     *
     * @dataProvider legacyProvider
     */
    #[DataProvider('legacyProvider')]
    public function testALegacyOrderFollowsItsStoreSetting(bool $storeReports)
    {
        $config = $this->createMock(TaxcloudConfig::class);
        $config->expects($this->once())->method('isReportingByDefault')->with(5)->willReturn($storeReports);

        $this->assertSame($storeReports, (new ReportingPolicy($config))->isReported($this->order([])));
    }

    public static function legacyProvider(): array
    {
        return ['store reports' => [true], 'store does not report' => [false]];
    }

    public function testDescribeNamesTheOutcomeAndRule()
    {
        $policy = new ReportingPolicy($this->createMock(TaxcloudConfig::class));

        $this->assertSame(
            'outcome: skip, rule "Amazon"',
            $policy->describe($this->order(['taxcloud_outcome' => 'skip', 'taxcloud_outcome_rule_name' => 'Amazon']))
        );
        $this->assertSame(
            'outcome: calculate_only, store default',
            $policy->describe($this->order(['taxcloud_outcome' => 'calculate_only']))
        );
        $this->assertSame('store does not report orders', $policy->describe($this->order([])));
    }

    private function configWithCutoff(?string $cutoff, bool $storeReports = true): TaxcloudConfig
    {
        $config = $this->createMock(TaxcloudConfig::class);
        $config->method('getOutcomesRecordedSince')->willReturn($cutoff);
        $config->method('isReportingByDefault')->with(5)->willReturn($storeReports);
        return $config;
    }

    /**
     * An order without an outcome placed at or after the cut-off was placed
     * while TaxCloud was off for its store view: TaxCloud priced nothing, so
     * it is never reported, even on a store that reports by default.
     *
     * @dataProvider placedWhileOffProvider
     */
    #[DataProvider('placedWhileOffProvider')]
    public function testAnOrderPlacedWhileTaxcloudWasOffIsNeverReported(?string $createdAt)
    {
        $policy = new ReportingPolicy($this->configWithCutoff('2026-12-11 10:00:00', true));
        $order = $this->order($createdAt === null ? [] : ['created_at' => $createdAt]);

        $this->assertFalse($policy->isReported($order));
        $this->assertSame('placed before TaxCloud was turned on for its store view', $policy->describe($order));
    }

    public static function placedWhileOffProvider(): array
    {
        return [
            'placed after the cut-off' => ['2026-12-12 08:30:00'],
            'placed at the cut-off' => ['2026-12-11 10:00:00'],
            'not saved yet' => [null],
        ];
    }

    /**
     * Placed before the cut-off: possibly placed with TaxCloud on before
     * outcomes were recorded, so the store setting still decides.
     *
     * @dataProvider legacyProvider
     */
    #[DataProvider('legacyProvider')]
    public function testAnOrderPlacedBeforeTheCutoffFollowsItsStoreSetting(bool $storeReports)
    {
        $policy = new ReportingPolicy($this->configWithCutoff('2026-12-11 10:00:00', $storeReports));

        $this->assertSame($storeReports, $policy->isReported($this->order(['created_at' => '2026-12-11 09:59:59'])));
    }

    /**
     * An installation that never reported an order gets the epoch: every
     * order without an outcome predates go-live, however old.
     */
    public function testWithTheNoLegacyCutoffNoOrderWithoutAnOutcomeIsReported()
    {
        $policy = new ReportingPolicy($this->configWithCutoff(RecordOutcomeRecordingCutoff::NO_LEGACY_ORDERS, true));

        $this->assertFalse($policy->isReported($this->order(['created_at' => '2019-03-01 00:00:00'])));
    }

    /**
     * With no cut-off recorded nothing is assumed: the legacy fallback holds
     * for every order without an outcome, as before.
     */
    public function testWithoutACutoffEveryOrderWithoutAnOutcomeFollowsItsStoreSetting()
    {
        $policy = new ReportingPolicy($this->configWithCutoff(null, true));

        $this->assertTrue($policy->isReported($this->order(['created_at' => '2026-12-12 08:30:00'])));
        $this->assertSame('store does not report orders', $policy->describe($this->order([])));
    }

    /**
     * A stored outcome always decides; the cut-off only concerns orders
     * without one.
     */
    public function testAStoredOutcomeWinsOverTheCutoff()
    {
        $policy = new ReportingPolicy($this->configWithCutoff('2026-12-11 10:00:00', false));

        $this->assertTrue($policy->isReported(
            $this->order(['taxcloud_outcome' => 'report', 'created_at' => '2026-12-12 08:30:00'])
        ));
    }
}
