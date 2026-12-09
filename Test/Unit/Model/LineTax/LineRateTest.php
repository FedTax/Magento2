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

namespace Taxcloud\Magento2\Test\Unit\Model\LineTax;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Taxcloud\Magento2\Model\LineTax\LineRate;

/**
 * DEV-7579: a line records TaxCloud's rate as its percent, and falls back to
 * tax over row total only when there is no usable rate.
 */
class LineRateTest extends TestCase
{
    /**
     * @dataProvider percentProvider
     */
    #[DataProvider('percentProvider')]
    public function testPercent(float $tax, float $rowTotal, ?float $rate, float $expected)
    {
        $this->assertSame($expected, LineRate::percent($tax, $rowTotal, $rate));
    }

    public static function percentProvider(): array
    {
        return [
            // $42.87 at 7%: TaxCloud's rounded $3.00 back-calculates to 6.998%.
            'TaxCloud rate wins over the back-calculation' => [3.00, 42.87, 0.07, 7.0],
            'four decimals of a percent are kept' => [0.89, 10.00, 0.08875, 8.875],
            'Canadian GST + QST' => [14.98, 100.00, 0.14975, 14.975],
            'a rate finer than the column is rounded to four decimals' => [7.12, 100.00, 0.071234567, 7.1235],
            'no rate falls back to tax over row total' => [3.00, 42.87, null, 6.998],
            'no rate and no row total is zero' => [0.0, 0.0, null, 0.0],
            'an untaxed line records 0 whatever rate came back' => [0.0, 50.00, 0.0725, 0.0],
            'a zero rate on a taxed line falls back' => [3.50, 50.00, 0.0, 7.0],
            'a rate that is not a fraction falls back' => [3.50, 50.00, 7.0, 7.0],
            'a negative rate falls back' => [3.50, 50.00, -0.07, 7.0],
        ];
    }

    public function testCommonRateIsTheRateEveryEntryShares()
    {
        $this->assertSame(0.0725, LineRate::common([0.0725, 0.0725, 0.0725]));
        $this->assertSame(0.0725, LineRate::common(['a' => 0.0725]));
    }

    public function testCommonRateIsNullWhenEntriesDifferOrOneHasNone()
    {
        $this->assertNull(LineRate::common([0.0725, 0.06]));
        $this->assertNull(LineRate::common([0.0725, null]));
        $this->assertNull(LineRate::common([null]));
        $this->assertNull(LineRate::common([]));
    }

    public function testCommonRateIgnoresFloatNoise()
    {
        $this->assertSame(0.07, LineRate::common([0.07, 0.07 + 1e-12]));
    }

    public function testReadAcceptsNumbersOnly()
    {
        $this->assertSame(0.07, LineRate::read(0.07));
        $this->assertSame(0.07, LineRate::read('0.07'));
        $this->assertSame(0.0, LineRate::read(0));
        $this->assertNull(LineRate::read(null));
        $this->assertNull(LineRate::read('n/a'));
        $this->assertNull(LineRate::read([]));
    }
}
