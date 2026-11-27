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

declare(strict_types=1);

namespace Taxcloud\Magento2\Model\Address;

use Magento\Framework\DataObject;
use Taxcloud\Magento2\Model\Gateway\RequestBuilder;

/**
 * The destination a cart was actually taxed at, carried from the lookup to
 * the order so the order is filed against the same address.
 *
 * A lookup's destination is the address after address verification (street
 * standardised, ZIP+4 added), while the order keeps the address as the
 * customer typed it. Filing the order from its own address would report a
 * destination TaxCloud never priced: a ZIP5 that straddles a jurisdiction
 * boundary can resolve to different rates than the verified ZIP+4.
 *
 * Flow:
 *  - every lookup records its destination on the quote it priced, in memory
 *    ({@see record()}), cached answer or live, since the cache key includes
 *    the destination; an estimate placeholder is never recorded;
 *  - the quote-submit observer copies it to the order's
 *    `taxcloud_tax_destination` column;
 *  - order-side operations read it back ({@see decode()}) before falling
 *    back to the order's own address.
 *
 * All destinations are v1-shaped (Address1/Address2/City/State/Zip5/Zip4,
 * plus Country/PostalCode for Canada), the shape every transport-neutral
 * builder speaks.
 */
class TaxDestination
{
    /**
     * Quote data key (in memory only) and sales_order column.
     */
    public const FIELD = 'taxcloud_tax_destination';

    /**
     * Keys kept from a destination. Anything else is dropped on encode.
     */
    private const KEYS = ['Address1', 'Address2', 'City', 'State', 'Zip5', 'Zip4', 'Country', 'PostalCode'];

    /**
     * Record (or, with null, clear) the destination a lookup priced on the
     * quote it priced. An estimate placeholder clears instead: an order must
     * never be filed against one. The quote has no column for it, so saving
     * the quote ignores it: it lives as long as the request.
     *
     * @param DataObject|null $quote The quote the lookup ran for
     * @param array|null      $destination v1-shaped destination as sent, or null to clear
     * @return void
     */
    public static function record($quote, ?array $destination): void
    {
        if (!$quote instanceof DataObject) {
            return;
        }
        $normalized = $destination === null ? null : self::normalize($destination);
        $quote->setData(self::FIELD, $normalized);
    }

    /**
     * The destination recorded on a quote, or null.
     *
     * @param DataObject|null $quote
     * @return array|null
     */
    public static function recorded($quote): ?array
    {
        if (!$quote instanceof DataObject) {
            return null;
        }
        $value = $quote->getData(self::FIELD);

        return is_array($value) ? self::normalize($value) : null;
    }

    /**
     * Serialize a destination for the order column.
     *
     * @param array $destination v1-shaped
     * @return string|null JSON, or null when the destination is not usable
     */
    public static function encode(array $destination): ?string
    {
        $normalized = self::normalize($destination);
        if ($normalized === null) {
            return null;
        }
        $json = json_encode($normalized, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $json === false ? null : $json;
    }

    /**
     * Read a destination back from the order column.
     *
     * @param mixed $value Column value
     * @return array|null v1-shaped destination, or null when absent or unusable
     */
    public static function decode($value): ?array
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? self::normalize($decoded) : null;
    }

    /**
     * Convert a v3 destination (line1/line2/city/state/zip/countryCode) to
     * the v1 shape.
     *
     * @param array $address
     * @return array
     */
    public static function fromV3(array $address): array
    {
        $country = (string) ($address['countryCode'] ?? RequestBuilder::COUNTRY_US);
        $zip = (string) ($address['zip'] ?? '');

        $v1 = [
            'Address1' => (string) ($address['line1'] ?? ''),
            'Address2' => (string) ($address['line2'] ?? ''),
            'City' => (string) ($address['city'] ?? ''),
            'State' => (string) ($address['state'] ?? ''),
            'Zip5' => '',
            'Zip4' => '',
        ];

        if ($country === RequestBuilder::COUNTRY_CANADA) {
            $v1['Country'] = RequestBuilder::COUNTRY_CANADA;
            $v1['PostalCode'] = $zip;
            return $v1;
        }

        if (strpos($zip, '-') !== false) {
            [$zip5, $zip4] = explode('-', $zip, 2);
        } else {
            [$zip5, $zip4] = [$zip, ''];
        }
        $v1['Zip5'] = $zip5;
        $v1['Zip4'] = $zip4;

        return $v1;
    }

    /**
     * Apply a verification result to the address it verified, the way the
     * lookup does: the verified fields win, except that an empty verified
     * street line keeps the line as entered.
     *
     * @param array $entered  v1-shaped address as entered
     * @param array $verified v1-shaped verification result
     * @return array
     */
    public static function mergeVerified(array $entered, array $verified): array
    {
        $verified['Address1'] = ($verified['Address1'] ?? '') ?: ($entered['Address1'] ?? '');
        $verified['Address2'] = ($verified['Address2'] ?? '') ?: ($entered['Address2'] ?? '');

        return $verified;
    }

    /**
     * Keep the known keys as strings, or reject the destination: it needs a
     * state and a US ZIP5 or Canadian postal code, and must not be an
     * estimate placeholder.
     *
     * @param array $destination
     * @return array|null
     */
    private static function normalize(array $destination): ?array
    {
        if (EstimateAddress::isEstimate($destination)) {
            return null;
        }

        $normalized = [];
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $destination) && is_scalar($destination[$key])) {
                $normalized[$key] = (string) $destination[$key];
            }
        }
        foreach (['Address1', 'Address2', 'City', 'State', 'Zip5', 'Zip4'] as $key) {
            $normalized[$key] = $normalized[$key] ?? '';
        }

        if ($normalized['State'] === '') {
            return null;
        }
        $isCanada = ($normalized['Country'] ?? RequestBuilder::COUNTRY_US) === RequestBuilder::COUNTRY_CANADA;
        if ($isCanada) {
            return ($normalized['PostalCode'] ?? '') !== '' ? $normalized : null;
        }
        unset($normalized['Country'], $normalized['PostalCode']);

        return preg_match('/^\d{5}$/', $normalized['Zip5']) === 1 ? $normalized : null;
    }
}
