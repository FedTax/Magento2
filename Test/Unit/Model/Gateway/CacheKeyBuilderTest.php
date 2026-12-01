<?php
/**
 * Taxcloud_Magento2
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 */

namespace Taxcloud\Magento2\Test\Unit\Model\Gateway;

use PHPUnit\Framework\TestCase;
use Taxcloud\Magento2\Model\Gateway\CacheKeyBuilder;

/**
 * Pins the exact cache-key formats extracted from Model\Api so the caching
 * discipline (key on the exact request payload; scope exempt-cert state lists
 * per customer+certificate) cannot silently drift.
 */
class CacheKeyBuilderTest extends TestCase
{
    private CacheKeyBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new CacheKeyBuilder();
    }

    public function testForLookupMatchesLegacyFormat()
    {
        $params = ['apiLoginID' => 'id', 'cartItems' => [['ItemID' => 'sku', 'Qty' => 2]]];

        $this->assertSame(
            'taxcloud_rates_' . hash('sha256', json_encode($params)),
            $this->builder->forLookup($params)
        );
    }

    private const ADDRESS = [
        'Address1' => '100 Main St', 'Address2' => '', 'City' => 'Bronx',
        'State' => 'NY', 'Zip5' => '10451', 'Zip4' => '',
    ];

    public function testForVerificationUsesTheAddressPrefix()
    {
        $key = $this->builder->forVerification('soap', 'api-1', self::ADDRESS, '1');

        $this->assertStringStartsWith(CacheKeyBuilder::PREFIX_ADDRESS, $key);
        $this->assertStringNotContainsString('api-1', $key, 'the account is hashed, never stored in the key');
    }

    /**
     * Case and whitespace differences are the same address to TaxCloud and
     * must share one entry.
     */
    public function testForVerificationIgnoresCaseAndWhitespace()
    {
        $variant = [
            'Address1' => "  100   MAIN st ", 'Address2' => '', 'City' => 'BRONX ',
            'State' => 'ny', 'Zip5' => '10451', 'Zip4' => '',
        ];

        $this->assertSame(
            $this->builder->forVerification('soap', 'api-1', self::ADDRESS, '1'),
            $this->builder->forVerification('soap', 'api-1', $variant, '1')
        );
    }

    public function testForVerificationTreatsMissingFieldsAsEmpty()
    {
        $partial = self::ADDRESS;
        unset($partial['Address2'], $partial['Zip4']);

        $this->assertSame(
            $this->builder->forVerification('rest', 'conn-1', self::ADDRESS, '1'),
            $this->builder->forVerification('rest', 'conn-1', $partial, '1')
        );
    }

    /**
     * @dataProvider verificationKeyDimensions
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('verificationKeyDimensions')]
    public function testForVerificationDiffersAcrossEachDimension(string $transport, string $account, array $address, string $store)
    {
        $this->assertNotSame(
            $this->builder->forVerification('soap', 'api-1', self::ADDRESS, '1'),
            $this->builder->forVerification($transport, $account, $address, $store)
        );
    }

    public static function verificationKeyDimensions(): array
    {
        return [
            'another store' => ['soap', 'api-1', self::ADDRESS, '2'],
            'another transport' => ['rest', 'api-1', self::ADDRESS, '1'],
            'another account' => ['soap', 'api-2', self::ADDRESS, '1'],
            'another street' => ['soap', 'api-1', ['Address1' => '102 Main St'] + self::ADDRESS, '1'],
            'a ZIP+4' => ['soap', 'api-1', ['Zip4' => '1234'] + self::ADDRESS, '1'],
        ];
    }

    public function testForExemptCertStatesScopesByCustomerCertificateAndAccount()
    {
        $this->assertSame(
            'taxcloud_cert_states_42_aaaa-bbbb_' . hash('sha256', 'api-1'),
            $this->builder->forExemptCertStates('42', 'aaaa-bbbb', 'api-1')
        );
    }

    public function testForExemptCertStatesDiffersAcrossTaxcloudAccounts()
    {
        // Two stores configured with different TaxCloud accounts must never
        // share a cached exempt-state list for the same customer+certificate.
        $this->assertNotSame(
            $this->builder->forExemptCertStates('42', 'aaaa-bbbb', 'api-1'),
            $this->builder->forExemptCertStates('42', 'aaaa-bbbb', 'api-2')
        );
    }

    public function testLookupKeyIsSensitiveToPayload()
    {
        $this->assertNotSame(
            $this->builder->forLookup(['a' => 1]),
            $this->builder->forLookup(['a' => 2]),
            'a different request payload must produce a different cache key'
        );
    }

    public function testExemptCertKeyIsScopedPerCustomer()
    {
        $this->assertNotSame(
            $this->builder->forExemptCertStates('1', 'same-cert'),
            $this->builder->forExemptCertStates('2', 'same-cert'),
            'the same certificate under two customers must not collide'
        );
    }

    public function testForCartLookupIsScopedPerAccountAndCart()
    {
        $key = $this->builder->forCartLookup('acct-1', '42');

        $this->assertStringStartsWith(CacheKeyBuilder::PREFIX_CART_LOOKUP, $key);
        $this->assertStringNotContainsString('acct-1', $key, 'the account identifier is hashed');
        $this->assertSame($key, $this->builder->forCartLookup('acct-1', '42'));
        $this->assertNotSame($key, $this->builder->forCartLookup('acct-2', '42'));
        $this->assertNotSame($key, $this->builder->forCartLookup('acct-1', '43'));
    }
}
