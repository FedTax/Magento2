<?php
/**
 * Taxcloud_Magento2
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 */

namespace Taxcloud\Magento2\Test\Unit\Setup\Patch\Data;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Taxcloud\Magento2\Model\Config\TaxcloudConfig;
use Taxcloud\Magento2\Setup\Patch\Data\RecordOutcomeRecordingCutoff;

/**
 * The outcome-recording cut-off: an installation that reported orders before
 * gets the moment of the upgrade, so its legacy orders keep their store
 * setting; one that never reported gets the epoch, so every existing order
 * counts as placed before TaxCloud went live. An existing value is kept.
 */
#[AllowMockObjectsWithoutExpectations]
class RecordOutcomeRecordingCutoffTest extends TestCase
{
    public function testHasNoDependenciesOrAliases()
    {
        $this->assertSame([], RecordOutcomeRecordingCutoff::getDependencies());

        [$patch] = $this->buildPatch([false, false]);
        $this->assertSame([], $patch->getAliases());
    }

    public function testAnInstallationThatReportedBeforeGetsTheUpgradeTime()
    {
        [$patch, $connection] = $this->buildPatch([false, '17']);

        $inserted = null;
        $connection->expects($this->once())->method('insert')
            ->willReturnCallback(static function ($table, $row) use (&$inserted) {
                $inserted = [$table, $row];
                return 1;
            });

        $before = gmdate('Y-m-d H:i:s');
        $this->assertSame($patch, $patch->apply());
        $after = gmdate('Y-m-d H:i:s');

        $this->assertSame('prefixed_core_config_data', $inserted[0]);
        $this->assertSame(ScopeConfigInterface::SCOPE_TYPE_DEFAULT, $inserted[1]['scope']);
        $this->assertSame(0, $inserted[1]['scope_id']);
        $this->assertSame(TaxcloudConfig::XML_PATH_OUTCOMES_RECORDED_SINCE, $inserted[1]['path']);
        $this->assertGreaterThanOrEqual($before, $inserted[1]['value']);
        $this->assertLessThanOrEqual($after, $inserted[1]['value']);
    }

    public function testAnInstallationThatNeverReportedGetsTheEpoch()
    {
        [$patch, $connection] = $this->buildPatch([false, false]);

        $connection->expects($this->once())->method('insert')->with('prefixed_core_config_data', [
            'scope' => ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            'scope_id' => 0,
            'path' => TaxcloudConfig::XML_PATH_OUTCOMES_RECORDED_SINCE,
            'value' => RecordOutcomeRecordingCutoff::NO_LEGACY_ORDERS,
        ]);

        $patch->apply();
    }

    public function testAnExistingCutoffIsKept()
    {
        [$patch, $connection] = $this->buildPatch(['5']);

        $connection->expects($this->never())->method('insert');

        $patch->apply();
    }

    /**
     * "Reported before" means an order captured in TaxCloud or carrying an
     * outcome; the probe is a SQL predicate, so pin it.
     */
    public function testTheReportedProbeLooksForCapturedOrOutcomeOrders()
    {
        $wheres = [];
        $tables = [];
        [$patch] = $this->buildPatch([false, false], $wheres, $tables);

        $patch->apply();

        $this->assertContains('taxcloud_captured = 1 OR taxcloud_outcome IS NOT NULL', $wheres);
        $this->assertContains('prefixed_sales_order', $tables);
    }

    /**
     * @param array $fetchOneResults consecutive fetchOne() returns
     * @param array $wheres collects where() predicates
     * @param array $tables collects from() tables
     * @return array{0: RecordOutcomeRecordingCutoff, 1: AdapterInterface&\PHPUnit\Framework\MockObject\MockObject}
     */
    private function buildPatch(array $fetchOneResults, array &$wheres = [], array &$tables = []): array
    {
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnCallback(function ($table) use (&$tables, $select) {
            $tables[] = $table;
            return $select;
        });
        $select->method('where')->willReturnCallback(function ($cond) use (&$wheres, $select) {
            $wheres[] = $cond;
            return $select;
        });
        $select->method('limit')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchOne')->willReturnOnConsecutiveCalls(...$fetchOneResults);

        $moduleDataSetup = $this->createMock(ModuleDataSetupInterface::class);
        $moduleDataSetup->method('getConnection')->willReturn($connection);
        $moduleDataSetup->method('getTable')->willReturnCallback(static function ($name) {
            return 'prefixed_' . $name;
        });

        return [new RecordOutcomeRecordingCutoff($moduleDataSetup), $connection];
    }
}
