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

namespace Taxcloud\Magento2\Setup\Patch\Data;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Taxcloud\Magento2\Model\Config\TaxcloudConfig;

/**
 * Record when this installation began storing an outcome on every order.
 *
 * Every order placed while TaxCloud is on for its store view carries a stored
 * processing outcome. One without it was placed either while TaxCloud was off
 * — before it went live for that store, so TaxCloud priced nothing and holds
 * nothing — or before the installation recorded outcomes at all, in which case
 * its store's "Report orders to TaxCloud" still decides. The order alone
 * cannot tell the two apart; this cut-off can (see ReportingPolicy).
 *
 * - An installation that has reported orders before (any order captured in
 *   TaxCloud, or carrying an outcome) gets the moment this patch runs: orders
 *   placed before it may be legacy orders placed with TaxCloud on.
 * - One that never reported anything (a fresh install, or one never switched
 *   on) gets the epoch: every existing order predates go-live.
 *
 * Install-wide on purpose: a store view live for a few days on capture "On
 * shipment" has no captured order yet, and a per-store test would strand its
 * in-flight orders. An existing value is left alone.
 */
class RecordOutcomeRecordingCutoff implements DataPatchInterface
{
    /**
     * The cut-off for an installation that never reported an order: no order
     * is placed before it.
     */
    public const NO_LEGACY_ORDERS = '1970-01-01 00:00:00';

    /**
     * @var ModuleDataSetupInterface
     */
    private $moduleDataSetup;

    /**
     * @param ModuleDataSetupInterface $moduleDataSetup
     */
    public function __construct(ModuleDataSetupInterface $moduleDataSetup)
    {
        $this->moduleDataSetup = $moduleDataSetup;
    }

    /**
     * @return array
     */
    public static function getDependencies()
    {
        return [];
    }

    /**
     * @return array
     */
    public function getAliases()
    {
        return [];
    }

    /**
     * Apply patch
     *
     * @return $this
     */
    public function apply()
    {
        $connection = $this->moduleDataSetup->getConnection();
        $configTable = $this->moduleDataSetup->getTable('core_config_data');

        $hasCutoff = (bool) $connection->fetchOne(
            $connection->select()
                ->from($configTable, ['config_id'])
                ->where('path = ?', TaxcloudConfig::XML_PATH_OUTCOMES_RECORDED_SINCE)
                ->limit(1)
        );
        if ($hasCutoff) {
            return $this;
        }

        $hasReported = (bool) $connection->fetchOne(
            $connection->select()
                ->from($this->moduleDataSetup->getTable('sales_order'), ['entity_id'])
                ->where('taxcloud_captured = 1 OR taxcloud_outcome IS NOT NULL')
                ->limit(1)
        );

        $connection->insert($configTable, [
            'scope' => ScopeConfigInterface::SCOPE_TYPE_DEFAULT,
            'scope_id' => 0,
            'path' => TaxcloudConfig::XML_PATH_OUTCOMES_RECORDED_SINCE,
            'value' => $hasReported ? gmdate('Y-m-d H:i:s') : self::NO_LEGACY_ORDERS,
        ]);

        return $this;
    }
}
