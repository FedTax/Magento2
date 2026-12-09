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
 * @copyright  2021 The Federal Tax Authority, LLC d/b/a TaxCloud
 * @license    http://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 */

namespace Taxcloud\Magento2\Model\LineTax;

/**
 * The tax percent a line records, from TaxCloud's rate when there is one.
 *
 * V3 REST answers each line with its combined rate (`tax.rate`, a fraction:
 * 0.0725 for 7.25%). Magento stores a line's percent in quote_item and
 * sales_order_item tax_percent, decimal(12,4), so TaxCloud's rate is recorded
 * to four decimals of a percent. Without a rate (V1 SOAP, Magento's fallback
 * rates, a cache entry written without rates, a bundle whose selections are
 * taxed at different rates) the percent is worked out from the amount, as tax
 * over the row total to three decimals.
 *
 * Pure: no configuration, no I/O. Amounts are never changed here.
 */
class LineRate
{
    /**
     * Two rates closer than this are the same rate.
     */
    private const SAME_RATE = 0.0000001;

    /**
     * The percent to record for a line.
     *
     * TaxCloud's rate is used only when the line was actually taxed and the
     * rate is a plausible fraction: an untaxed line records 0 whatever rate
     * came back, and anything that does not read as a fraction between 0 and 1
     * is ignored in favour of the amount.
     *
     * @param float $taxAmount Tax on the line
     * @param float $rowTotal Row total the fallback divides by
     * @param float|null $rate TaxCloud's rate as a fraction, or null for none
     * @return float
     */
    public static function percent(float $taxAmount, float $rowTotal, ?float $rate): float
    {
        if ($rate !== null && $taxAmount > 0 && $rate > 0 && $rate < 1) {
            return round($rate * 100, 4);
        }

        return $rowTotal > 0 ? round(100 * $taxAmount / $rowTotal, 3) : 0.0;
    }

    /**
     * The one rate every entry shares, or null when they differ, any entry
     * has no rate, or there are none.
     *
     * @param array<int|string, float|null> $rates
     * @return float|null
     */
    public static function common(array $rates): ?float
    {
        $common = null;
        foreach ($rates as $rate) {
            if ($rate === null) {
                return null;
            }
            if ($common === null) {
                $common = (float) $rate;
            } elseif (abs($common - (float) $rate) > self::SAME_RATE) {
                return null;
            }
        }

        return $common;
    }

    /**
     * A rate read from a response or a cache entry: a number, or null.
     *
     * @param mixed $value
     * @return float|null
     */
    public static function read($value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
