<?php
/**
 * Taxcloud_Magento2
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 */

namespace Taxcloud\Magento2\Test\Unit\Model\Address;

use Magento\Framework\DataObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Taxcloud\Magento2\Model\Address\EstimateAddress;
use Taxcloud\Magento2\Model\Address\TaxDestination;

/**
 * Pins how the destination a cart was taxed at is recorded, stored on the
 * order and read back.
 */
class TaxDestinationTest extends TestCase
{
    private const VERIFIED = [
        'Address1' => '1 MAIN ST',
        'Address2' => '',
        'City' => 'OLYMPIA',
        'State' => 'WA',
        'Zip5' => '98501',
        'Zip4' => '1234',
    ];

    public function testRecordKeepsTheDestinationOnTheQuote()
    {
        $quote = new DataObject();

        TaxDestination::record($quote, self::VERIFIED);

        $this->assertSame(self::VERIFIED, TaxDestination::recorded($quote));
    }

    public function testRecordingNullClearsAnEarlierDestination()
    {
        $quote = new DataObject();
        TaxDestination::record($quote, self::VERIFIED);

        TaxDestination::record($quote, null);

        $this->assertNull(TaxDestination::recorded($quote));
    }

    public function testAnEstimateIsNeverRecorded()
    {
        $quote = new DataObject();
        TaxDestination::record($quote, self::VERIFIED);

        TaxDestination::record($quote, EstimateAddress::fill(['Address1' => '', 'City' => ''] + self::VERIFIED));

        $this->assertNull(TaxDestination::recorded($quote), 'an estimate replaces, never keeps, an earlier destination');
    }

    public function testRecordIgnoresSomethingThatIsNotAQuote()
    {
        TaxDestination::record(null, self::VERIFIED);

        $this->assertNull(TaxDestination::recorded(null));
    }

    public function testEncodeAndDecodeRoundTrip()
    {
        $encoded = TaxDestination::encode(self::VERIFIED + ['Extra' => 'dropped']);

        $this->assertIsString($encoded);
        $this->assertSame(self::VERIFIED, TaxDestination::decode($encoded));
    }

    public function testCanadianDestinationRoundTrips()
    {
        $canadian = [
            'Address1' => '1 Rue', 'Address2' => '', 'City' => 'Montreal', 'State' => 'QC',
            'Zip5' => '', 'Zip4' => '', 'Country' => 'CA', 'PostalCode' => 'H2X 1Y4',
        ];

        $this->assertSame($canadian, TaxDestination::decode(TaxDestination::encode($canadian)));
    }

    /**
     * @dataProvider unusableProvider
     */
    #[DataProvider('unusableProvider')]
    public function testUnusableValuesDecodeToNull($value)
    {
        $this->assertNull(TaxDestination::decode($value));
    }

    public static function unusableProvider(): array
    {
        return [
            'null' => [null],
            'empty string' => [''],
            'not JSON' => ['{oops'],
            'JSON scalar' => ['"98501"'],
            'no state' => [json_encode(['State' => '', 'Zip5' => '98501'])],
            'bad ZIP' => [json_encode(['State' => 'WA', 'Zip5' => '9850'])],
            'estimate' => [json_encode(['Address1' => 'ESTIMATE', 'City' => 'ESTIMATE', 'State' => 'WA', 'Zip5' => '98501'])],
            'Canada without postal code' => [json_encode(['State' => 'QC', 'Country' => 'CA'])],
        ];
    }

    public function testEncodeRejectsAnUnusableDestination()
    {
        $this->assertNull(TaxDestination::encode(['State' => 'WA', 'Zip5' => '']));
    }

    public function testFromV3SplitsZipPlusFour()
    {
        $v1 = TaxDestination::fromV3([
            'line1' => '1 MAIN ST', 'city' => 'OLYMPIA', 'state' => 'WA', 'zip' => '98501-1234', 'countryCode' => 'US',
        ]);

        $this->assertSame(self::VERIFIED, $v1);
    }

    public function testFromV3KeepsACanadianPostalCode()
    {
        $v1 = TaxDestination::fromV3([
            'line1' => '1 Rue', 'line2' => 'Apt 2', 'city' => 'Montreal', 'state' => 'QC',
            'zip' => 'H2X 1Y4', 'countryCode' => 'CA',
        ]);

        $this->assertSame('CA', $v1['Country']);
        $this->assertSame('H2X 1Y4', $v1['PostalCode']);
        $this->assertSame('', $v1['Zip5']);
        $this->assertSame('Apt 2', $v1['Address2']);
    }

    public function testMergeVerifiedKeepsTheEnteredStreetWhenVerificationOmitsIt()
    {
        $entered = ['Address1' => '1 Main St', 'Address2' => 'Apt 2', 'City' => 'Olympia', 'State' => 'WA', 'Zip5' => '98501'];

        $merged = TaxDestination::mergeVerified($entered, ['Address1' => '', 'Address2' => ''] + self::VERIFIED);

        $this->assertSame('1 Main St', $merged['Address1']);
        $this->assertSame('Apt 2', $merged['Address2']);
        $this->assertSame('1234', $merged['Zip4']);
        $this->assertSame('OLYMPIA', $merged['City']);
    }
}
