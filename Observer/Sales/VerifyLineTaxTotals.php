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

namespace Taxcloud\Magento2\Observer\Sales;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LogLevel;
use Taxcloud\Magento2\Model\Config\TaxcloudConfig;
use Taxcloud\Magento2\Model\LineTax\LineTaxInspector;
use Taxcloud\Magento2\Model\Logging\GatewayLogger;
use Taxcloud\Magento2\Model\Tax;

/**
 * Checks, as an order is placed, that its tax is the sum of its lines' tax
 * plus shipping tax.
 *
 * The TaxCloud collector writes each line's tax and Magento adds them up, so a
 * difference means a line lost or kept tax the collector did not give it, or
 * another module added tax not attached to any line. Either way the order is
 * worth a look, and nothing else would say so. Log-only: the order is placed
 * unchanged.
 *
 * Fires on sales_model_service_quote_submit_before, next to
 * VerifyTaxCollector, when the converted order and its items are in hand.
 */
class VerifyLineTaxTotals implements ObserverInterface
{
    /**
     * @var TaxcloudConfig
     */
    private $config;

    /**
     * @var GatewayLogger
     */
    private $logger;

    /**
     * @var LineTaxInspector
     */
    private $inspector;

    /**
     * @param TaxcloudConfig   $config
     * @param GatewayLogger    $logger
     * @param LineTaxInspector $inspector
     */
    public function __construct(
        TaxcloudConfig $config,
        GatewayLogger $logger,
        LineTaxInspector $inspector
    ) {
        $this->config = $config;
        $this->logger = $logger;
        $this->inspector = $inspector;
    }

    /**
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        $event = $observer->getEvent();
        $order = $event->getData('order');
        $quote = $event->getData('quote');
        if (!$order instanceof \Magento\Sales\Model\Order || !$quote instanceof \Magento\Quote\Model\Quote) {
            return;
        }

        // The order's own store, not the ambient one: admin order creation and
        // API checkouts run with the default store view in scope.
        $storeId = $order->getStoreId();
        if (!$this->config->isEnabled($storeId)) {
            return;
        }

        // Only orders the TaxCloud collector priced in this request: a missing
        // mark is VerifyTaxCollector's concern, not a totals question.
        if (!$quote->getData(Tax::COLLECTED_FLAG)) {
            return;
        }

        if ($this->inspector->hasFixedProductTax($order)) {
            return;
        }

        $totals = $this->inspector->orderTotals($order);
        if ($totals['matches']) {
            return;
        }

        $this->logger->setStore($storeId);
        $this->logger->log(
            LogLevel::CRITICAL,
            sprintf(
                'Order %s (quote %s): order tax %.2f does not equal its lines\' tax %.2f plus shipping tax %.2f'
                . ' (difference %.2f). A line lost or kept tax TaxCloud did not give it, or another module added'
                . ' tax that is not on any line. Check the order\'s line tax against TaxCloud\'s record of the cart.',
                (string) $order->getIncrementId(),
                (string) $quote->getId(),
                $totals['order_tax'],
                $totals['lines_tax'],
                $totals['shipping_tax'],
                $totals['difference']
            ),
            ['store_id' => $storeId, 'quote_id' => $quote->getId(), 'order' => $order->getIncrementId()]
        );
    }
}
