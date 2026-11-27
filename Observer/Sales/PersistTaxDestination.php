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


declare(strict_types=1);

namespace Taxcloud\Magento2\Observer\Sales;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Taxcloud\Magento2\Model\Address\TaxDestination;

/**
 * Copies the destination the quote was taxed at onto the order as it is
 * placed, so capture and every later order-side request file the order where
 * TaxCloud priced it (see {@see TaxDestination}).
 *
 * The destination is recorded by the lookup on the quote it priced, in memory
 * only: every way of placing an order prices the cart in the request that
 * places it, so the value is in hand here. Written directly on the order for the same reason as the Colorado
 * Retail Delivery Fee: the quote-to-order fieldset drops custom columns.
 *
 * Nothing is written when the last pricing recorded no destination (an
 * estimate, a skipped or failed lookup, TaxCloud off): order-side requests then
 * build the destination from the order's own address.
 */
class PersistTaxDestination implements ObserverInterface
{
    /**
     * @param Observer $observer
     * @return void
     */
    public function execute(Observer $observer)
    {
        $order = $observer->getEvent()->getData('order');
        $quote = $observer->getEvent()->getData('quote');
        if (!$order || !$quote) {
            return;
        }

        $destination = TaxDestination::recorded($quote);
        $encoded = $destination === null ? null : TaxDestination::encode($destination);
        if ($encoded === null) {
            return;
        }

        $order->setData(TaxDestination::FIELD, $encoded);
    }
}
