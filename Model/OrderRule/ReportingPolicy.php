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

namespace Taxcloud\Magento2\Model\OrderRule;

use Magento\Sales\Model\Order;
use Taxcloud\Magento2\Api\Data\OrderRuleInterface;
use Taxcloud\Magento2\Model\Config\TaxcloudConfig;

/**
 * Whether an order's sale is recorded in, and reversed from, TaxCloud.
 *
 * The single gate for capture, refund and cancellation. An order carrying a
 * stored outcome is reported only when that outcome is Report.
 *
 * Every order placed while TaxCloud is on for its store view gets an outcome,
 * so one without it was placed either while TaxCloud was off — before it went
 * live for that store, so TaxCloud priced nothing and holds nothing, and the
 * order is never reported — or before the installation recorded outcomes at
 * all. Such a legacy order keeps the behaviour it had: its store view's
 * "Report orders to TaxCloud" decides, read against the order's store when the
 * operation runs. Which of the two it is depends on when it was placed,
 * against the installation's outcome-recording cut-off
 * ({@see TaxcloudConfig::getOutcomesRecordedSince()}).
 */
class ReportingPolicy
{
    /**
     * @var TaxcloudConfig
     */
    private $config;

    /**
     * @param TaxcloudConfig $config
     */
    public function __construct(TaxcloudConfig $config)
    {
        $this->config = $config;
    }

    /**
     * @param Order $order
     * @return bool
     */
    public function isReported(Order $order): bool
    {
        $outcome = (string) $order->getData(OutcomeRecorder::FIELD_OUTCOME);
        if ($outcome !== '') {
            return $outcome === OrderRuleInterface::ACTION_REPORT;
        }
        if ($this->isPlacedWhileTaxcloudOff($order)) {
            return false;
        }
        return $this->config->isReportingByDefault($order->getStoreId());
    }

    /**
     * Why an order is not reported, for log lines.
     *
     * @param Order $order
     * @return string
     */
    public function describe(Order $order): string
    {
        $outcome = (string) $order->getData(OutcomeRecorder::FIELD_OUTCOME);
        if ($outcome === '') {
            return $this->isPlacedWhileTaxcloudOff($order)
                ? 'placed before TaxCloud was turned on for its store view'
                : 'store does not report orders';
        }
        $rule = (string) $order->getData(OutcomeRecorder::FIELD_RULE_NAME);
        return 'outcome: ' . $outcome . ($rule !== '' ? ', rule "' . $rule . '"' : ', store default');
    }

    /**
     * Whether an order without an outcome was placed while TaxCloud was off
     * for its store view: placed at or after the cut-off, from which every
     * order placed with TaxCloud on carries an outcome. An order with no
     * created_at has not been saved yet, so it is being placed now.
     *
     * With no cut-off recorded (the data patch has not run), nothing is
     * assumed and the order is treated as a legacy one, as before.
     *
     * @param Order $order Carrying no stored outcome
     * @return bool
     */
    private function isPlacedWhileTaxcloudOff(Order $order): bool
    {
        $cutoff = $this->config->getOutcomesRecordedSince();
        if ($cutoff === null) {
            return false;
        }
        $cutoffTime = strtotime($cutoff . ' UTC');
        if ($cutoffTime === false) {
            return false;
        }

        $createdAt = (string) $order->getCreatedAt();
        $placedTime = $createdAt !== '' ? strtotime($createdAt . ' UTC') : false;

        return $placedTime === false || $placedTime >= $cutoffTime;
    }
}
