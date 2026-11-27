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

namespace Taxcloud\Magento2\Model\Diagnostics\Bundle;

use Magento\Sales\Model\ResourceModel\Order\Tax\Item as OrderTaxItemResource;
use Magento\Tax\Model\ResourceModel\Sales\Order\Tax\CollectionFactory as OrderTaxCollectionFactory;

/**
 * Magento's applied-tax records for an order: `sales_order_tax` (the rates
 * Magento's own tax rules applied) and `sales_order_tax_item` (per line).
 *
 * Lines the TaxCloud collector prices, including the Magento fallback, carry
 * no applied taxes, so rows here mean part of the order's tax came from
 * Magento's own tax rules. A read failure is reported in the result rather
 * than thrown, so it never fails the order section.
 */
class AppliedTaxReader
{
    /**
     * @var OrderTaxCollectionFactory
     */
    private $taxCollectionFactory;

    /**
     * @var OrderTaxItemResource
     */
    private $taxItemResource;

    /**
     * @param OrderTaxCollectionFactory $taxCollectionFactory
     * @param OrderTaxItemResource      $taxItemResource
     */
    public function __construct(
        OrderTaxCollectionFactory $taxCollectionFactory,
        OrderTaxItemResource $taxItemResource
    ) {
        $this->taxCollectionFactory = $taxCollectionFactory;
        $this->taxItemResource = $taxItemResource;
    }

    /**
     * @param \Magento\Sales\Model\Order $order
     * @return array{rates: array<int, array>, items: array<int, array>, error?: string}
     */
    public function read($order): array
    {
        $result = ['rates' => [], 'items' => []];

        try {
            foreach ($this->taxCollectionFactory->create()->loadByOrder($order) as $rate) {
                $result['rates'][] = [
                    'tax_id' => (int) $rate->getData('tax_id'),
                    'code' => (string) $rate->getData('code'),
                    'title' => (string) $rate->getData('title'),
                    'percent' => (float) $rate->getData('percent'),
                    'amount' => (float) $rate->getData('amount'),
                    'base_amount' => (float) $rate->getData('base_amount'),
                    'priority' => (int) $rate->getData('priority'),
                    'process' => (int) $rate->getData('process'),
                ];
            }

            foreach ($this->taxItemResource->getTaxItemsByOrderId((int) $order->getEntityId()) as $row) {
                $result['items'][] = [
                    'tax_id' => (int) ($row['tax_id'] ?? 0),
                    'code' => (string) ($row['code'] ?? ''),
                    'item_id' => isset($row['item_id']) ? (int) $row['item_id'] : null,
                    'taxable_item_type' => (string) ($row['taxable_item_type'] ?? ''),
                    'associated_item_id' => isset($row['associated_item_id'])
                        ? (int) $row['associated_item_id']
                        : null,
                    'tax_percent' => (float) ($row['tax_percent'] ?? 0),
                    'real_amount' => (float) ($row['real_amount'] ?? 0),
                    'real_base_amount' => (float) ($row['real_base_amount'] ?? 0),
                ];
            }
        } catch (\Throwable $e) {
            $result['error'] = $e->getMessage();
        }

        return $result;
    }
}
