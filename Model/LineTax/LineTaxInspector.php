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

namespace Taxcloud\Magento2\Model\LineTax;

/**
 * The arithmetic behind the line-tax integrity checks, in one place so the
 * tax collector, the order placement check and the diagnostics bundle agree.
 *
 * Pure: no configuration, no I/O. Nothing here ever changes an amount.
 */
class LineTaxInspector
{
    /**
     * Highest plausible tax rate on a line, as a fraction.
     *
     * The highest combined US sales tax rates are around 13.5% (a few Alabama
     * and Louisiana localities); Canadian GST + QST is 14.975% and HST at most
     * 15%. 16% clears every legitimate rate while a doubled or tripled
     * ordinary rate is caught.
     */
    public const RATE_CEILING = 0.16;

    /**
     * Amount a line's tax may exceed the ceiling by before it is reported, so
     * one-cent rounding on very cheap lines ($0.05 taxed $0.01) is not.
     */
    public const TOLERANCE = 0.02;

    /**
     * Largest difference between an order's tax and its lines plus shipping
     * that still counts as matching (rounding).
     */
    public const TOTAL_TOLERANCE = 0.01;

    /**
     * Below this a row total is treated as zero for rate purposes.
     */
    private const ZERO = 0.005;

    /**
     * Tax as a fraction of the line's row total after discount, or null when
     * that total is zero or less.
     *
     * @param float $tax
     * @param float $basis Row total minus discount
     * @return float|null
     */
    public function effectiveRate(float $tax, float $basis): ?float
    {
        if ($basis <= self::ZERO) {
            return null;
        }

        return $tax / $basis;
    }

    /**
     * Effective rate as a percentage rounded to two decimals, or null.
     *
     * @param float $tax
     * @param float $basis
     * @return float|null
     */
    public function effectiveRatePercent(float $tax, float $basis): ?float
    {
        $rate = $this->effectiveRate($tax, $basis);

        return $rate === null ? null : round($rate * 100, 2);
    }

    /**
     * Whether a line's tax is beyond any legitimate rate: more than the
     * tolerance above the ceiling, which on a zero total means more than the
     * tolerance of tax at all.
     *
     * @param float $tax
     * @param float $basis Row total minus discount
     * @return bool
     */
    public function isImplausible(float $tax, float $basis): bool
    {
        return $tax - self::RATE_CEILING * max($basis, 0.0) > self::TOLERANCE + 1e-9;
    }

    /**
     * Whether an order item's tax is part of the order's tax total.
     *
     * A dynamic-price bundle parent shows the sum of its children's tax, so
     * only the children count; a configurable child carries no tax of its
     * own, so only its parent counts.
     *
     * @param \Magento\Sales\Model\Order\Item $item
     * @return bool
     */
    public function countsTowardOrderTax($item): bool
    {
        $parent = $item->getParentItem();
        if ($parent instanceof \Magento\Sales\Model\Order\Item) {
            return $parent->isChildrenCalculated();
        }

        return !$item->isChildrenCalculated();
    }

    /**
     * Whether any line of the order carries Fixed Product Tax, which Magento
     * taxes outside the line tax the TaxCloud collector writes.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return bool
     */
    public function hasFixedProductTax($order): bool
    {
        foreach ($order->getAllItems() as $item) {
            if ((float) $item->getData('weee_tax_applied_row_amount') > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compare an order's tax with the tax on its lines plus shipping.
     *
     * The Colorado Retail Delivery Fee is its own total, never an item or part
     * of the order's tax, so it needs no exclusion.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return array{lines_tax: float, shipping_tax: float, order_tax: float, difference: float, matches: bool}
     */
    public function orderTotals($order): array
    {
        $lines = 0.0;
        foreach ($order->getAllItems() as $item) {
            if ($this->countsTowardOrderTax($item)) {
                $lines += (float) $item->getTaxAmount();
            }
        }
        $shipping = (float) $order->getShippingTaxAmount();
        $orderTax = (float) $order->getTaxAmount();
        $difference = round($orderTax - $lines - $shipping, 4);

        return [
            'lines_tax' => round($lines, 4),
            'shipping_tax' => round($shipping, 4),
            'order_tax' => round($orderTax, 4),
            'difference' => $difference,
            'matches' => abs($difference) <= self::TOTAL_TOLERANCE + 1e-9,
        ];
    }

    /**
     * The order's lines whose tax is implausible, with their effective rate.
     *
     * @param \Magento\Sales\Model\Order $order
     * @return array<int, array{item_id: int, sku: string, tax: float, basis: float,
     *     effective_rate_percent: float|null}>
     */
    public function orderRateOutliers($order): array
    {
        $outliers = [];
        foreach ($order->getAllItems() as $item) {
            if (!$this->countsTowardOrderTax($item)) {
                continue;
            }
            $tax = (float) $item->getTaxAmount();
            $basis = (float) $item->getRowTotal() - (float) $item->getDiscountAmount();
            if (!$this->isImplausible($tax, $basis)) {
                continue;
            }
            $outliers[] = [
                'item_id' => (int) $item->getItemId(),
                'sku' => (string) $item->getSku(),
                'tax' => $tax,
                'basis' => round($basis, 4),
                'effective_rate_percent' => $this->effectiveRatePercent($tax, $basis),
            ];
        }

        return $outliers;
    }
}
