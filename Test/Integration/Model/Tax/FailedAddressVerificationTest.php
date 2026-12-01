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

namespace Taxcloud\Magento2\Test\Integration\Model\Tax;

use Magento\Quote\Model\Quote;
use Taxcloud\Magento2\Model\Config\TaxcloudConfig;
use Taxcloud\Magento2\Test\Integration\CanadianQuoteTrait;
use Taxcloud\Magento2\Test\Integration\IntegrationTestCase;

/**
 * A shipping address TaxCloud cannot verify, priced through the real collector
 * pipeline several times in one process, the way a checkout re-collects totals
 * on every step.
 *
 * Cache Lifetime is 0, so every pass sends a live lookup: that proves each pass
 * really reached the lookup-before observer that verifies the address. The
 * address must still be sent for verification once only, and every lookup
 * must carry the address as entered.
 */
class FailedAddressVerificationTest extends IntegrationTestCase
{
    use CanadianQuoteTrait;

    /** How many times the same quote is priced. */
    private const PASSES = 3;

    /** The street and city newGuestQuote() ships to, as entered. */
    private const STREET = '1401 Lavaca St';
    private const CITY = 'Austin';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setScopedConfig('tax/taxcloud_settings/cache_lifetime', '0');
    }

    public function testSoapSendsAnUnverifiableAddressOnce(): void
    {
        $soap = $this->installSoapMock($this->soapResponsesWith([
            'verifyAddress' => $this->soapResponseFixture('verify_address_error'),
        ]));
        $this->assertVerificationIsOn();

        $this->priceRepeatedly();

        $this->assertSame(1, $soap->callCount('verifyAddress'), 'An unverifiable address is sent once.');
        $lookups = $soap->callsTo('lookup');
        $this->assertGreaterThanOrEqual(self::PASSES, count($lookups), 'Every pass sends a lookup.');
        foreach ($lookups as $lookup) {
            $this->assertSame(self::STREET, $lookup['destination']['Address1'], 'sent as entered');
            $this->assertSame(self::CITY, $lookup['destination']['City']);
            $this->assertSame('', (string) ($lookup['destination']['Zip4'] ?? ''));
        }
    }

    public function testRestSendsAnUnverifiableAddressOnce(): void
    {
        $rest = $this->installRestMock($this->restRespondersWith([
            'POST /tax/verify-address' => $this->jsonRestResponder(422, [
                'title' => 'Unprocessable Entity',
                'detail' => 'Address not found.',
            ]),
        ]));
        $this->useRestTransport();
        $this->assertVerificationIsOn();

        $this->priceRepeatedly();

        $this->assertSame(
            1,
            $rest->callCount('POST', '/tax/verify-address'),
            'An unverifiable address is sent once.'
        );
        $lookups = $rest->callsTo('POST', '/carts');
        $this->assertGreaterThanOrEqual(self::PASSES, count($lookups), 'Every pass sends a lookup.');
        foreach ($lookups as $call) {
            $destination = $call['body']['items'][0]['destination'] ?? [];
            $this->assertSame(self::STREET, $destination['line1'] ?? null, 'sent as entered');
            $this->assertSame(self::CITY, $destination['city'] ?? null);
            $this->assertSame('78701', $destination['zip'] ?? null, 'no ZIP+4 from verification');
        }
    }

    private function assertVerificationIsOn(): void
    {
        $this->assertTrue(
            $this->get(TaxcloudConfig::class)->isVerifyAddressEnabled(),
            'The seeded store verifies addresses — otherwise the call count would pass vacuously.'
        );
    }

    /**
     * Price one quote PASSES times: the first collect-and-save, then further
     * collections with the collected flag cleared, as each checkout step does.
     */
    private function priceRepeatedly(): Quote
    {
        $quote = $this->buildQuoteWithTestProduct();
        for ($pass = 1; $pass < self::PASSES; $pass++) {
            // collectTotals() is a no-op once a quote is flagged collected.
            $quote->setTotalsCollectedFlag(false);
            $quote->collectTotals();
        }

        return $quote;
    }
}
