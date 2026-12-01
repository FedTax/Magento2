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

namespace Taxcloud\Magento2\Model\Gateway;

/**
 * Builds the cache keys used across the TaxCloud gateway.
 *
 * Centralizing key construction keeps the discipline in one place: response
 * caches key on a hash of the exact request payload sent to TaxCloud, and the
 * exemption-certificate cache keys per (customer, certificate) so one customer
 * cannot reuse another's cached exempt-state list.
 */
class CacheKeyBuilder
{
    /**
     * Prefix for cached Lookup (tax rate) responses.
     */
    public const PREFIX_RATES = 'taxcloud_rates_';

    /**
     * Prefix for the record of a cart's latest live V1 Lookup.
     */
    public const PREFIX_CART_LOOKUP = 'taxcloud_cart_lookup_';

    /**
     * Prefix for cached address verification outcomes.
     */
    public const PREFIX_ADDRESS = 'taxcloud_address_';

    /**
     * Prefix for cached exemption-certificate state lists.
     */
    public const PREFIX_EXEMPT_CERT_STATES = 'taxcloud_cert_states_';

    /**
     * Prefix for a customer's cached certificate set.
     */
    public const PREFIX_CUSTOMER_CERTS = 'taxcloud_customer_certs_';

    /**
     * Cache key for a Lookup response, derived from the exact request payload.
     *
     * @param array $params The Lookup request params, post-observer
     * @return string
     */
    public function forLookup(array $params)
    {
        return self::PREFIX_RATES . hash('sha256', json_encode($params));
    }

    /**
     * Cache key for the record of which Lookup TaxCloud last received for a
     * cart.
     *
     * A V1 capture names only the cart, and TaxCloud files the latest Lookup
     * it received for it; this key holds that Lookup's own cache key so a
     * cached answer can be told apart from the one TaxCloud would file. Per
     * TaxCloud account, since a cart's Lookups live in the account they were
     * sent under; hashed so the account identifier never appears in cache
     * storage keys.
     *
     * @param string $account TaxCloud API login ID
     * @param string $cartId  Cart ID sent with the Lookup
     * @return string
     */
    public function forCartLookup(string $account, string $cartId)
    {
        return self::PREFIX_CART_LOOKUP . hash('sha256', $account . "\n" . $cartId);
    }

    /**
     * Address fields that identify a verification request, in v1 shape.
     */
    private const VERIFICATION_FIELDS = [
        'Address1', 'Address2', 'City', 'State', 'Zip5', 'Zip4', 'Country', 'PostalCode',
    ];

    /**
     * Cache key for an address verification outcome.
     *
     * Built from the address AS ENTERED (before any observer edits the
     * request), so a read and the save that follows it always use the same
     * key. It identifies the store, the transport (V1 SOAP or V3 REST) and the
     * TaxCloud account the answer came from, and the address normalized for
     * case and whitespace, so "100 Main St" and "100  MAIN ST " share one
     * entry. The account identifier is hashed with the rest, so it never
     * appears in cache storage keys; secret keys are never part of it.
     *
     * @param string          $transport `soap` or `rest` (see ApiType)
     * @param string          $account   TaxCloud API login ID (SOAP) or connection ID (REST)
     * @param array           $address   v1-shaped address (Address1/Address2/City/State/Zip5/Zip4)
     * @param int|string|null $storeId   Store the verification runs for
     * @return string
     */
    public function forVerification(string $transport, string $account, array $address, $storeId)
    {
        $normalized = [];
        foreach (self::VERIFICATION_FIELDS as $field) {
            $raw = trim((string) ($address[$field] ?? ''));
            // preg_replace() returns null on invalid UTF-8: keep the raw value then.
            $value = preg_replace('/\s+/u', ' ', $raw) ?? $raw;
            $normalized[$field] = mb_strtoupper($value, 'UTF-8');
        }

        return self::PREFIX_ADDRESS . hash('sha256', (string) json_encode([
            'v' => 2,
            'store' => (string) $storeId,
            'transport' => $transport,
            'account' => $account,
            'address' => $normalized,
        ]));
    }

    /**
     * Cache key for an exemption certificate's exempt-state list.
     *
     * Keyed per (customer, certificate) so a customer who pastes another
     * customer's certificate UUID into their own profile cannot reuse the
     * other customer's cached state list — and per TaxCloud account (API ID),
     * so under multi-store setups with different TaxCloud accounts a state
     * list fetched under one account is never served to a lookup running
     * under another. The API ID is hashed so the key stays cache-id-safe and
     * the credential does not appear in cache storage keys.
     *
     * @param string $customerId
     * @param string $certificateId
     * @param string $apiId TaxCloud API login ID the states were fetched under
     * @return string
     */
    public function forExemptCertStates($customerId, $certificateId, $apiId = '')
    {
        return self::PREFIX_EXEMPT_CERT_STATES . $customerId . '_' . $certificateId
            . '_' . hash('sha256', (string) $apiId);
    }

    /**
     * Cache key for the whole set of certificates filed under one TaxCloud
     * customer identity.
     *
     * Keyed on the TAXCLOUD IDENTITY, not the Magento customer id: two
     * customers may deliberately share an identity — several buyers at one
     * company covered by that company's certificate — and they resolve the
     * same set, so they should share one entry rather than each cache a
     * private copy that can drift out of step with the other.
     *
     * Per account for the same reason the per-certificate key was: a set
     * fetched under one TaxCloud account must never be served to a store
     * configured with another. Hashed so the credential does not appear in
     * cache storage keys and the key stays cache-id-safe whatever the
     * identity contains.
     *
     * @param string $customerIdentity TaxCloud customer identity
     * @param string $account TaxCloud account discriminator — API login ID on
     *                        SOAP, connection ID on REST
     * @return string
     */
    public function forCustomerCertificates($customerIdentity, $account = '')
    {
        return self::PREFIX_CUSTOMER_CERTS
            . hash('sha256', (string) $customerIdentity)
            . '_' . hash('sha256', (string) $account);
    }
}
