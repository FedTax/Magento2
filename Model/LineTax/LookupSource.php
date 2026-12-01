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
 * Where the tax amounts of the latest lookup for a quote came from.
 *
 * Carried as transient quote data (no db_schema column): the tax collector
 * clears it before each lookup, the gateways and the Magento fallback set it,
 * and the collector reads it back to label its line-tax log lines. It is not
 * part of the lookup result on purpose: that array is what the result cache
 * stores, so a cache hit would report the original lookup's source.
 */
class LookupSource
{
    /**
     * Quote data key holding the source of the latest lookup.
     */
    public const QUOTE_KEY = 'taxcloud_lookup_source';

    /**
     * A live TaxCloud lookup answered.
     */
    public const LIVE = 'live';

    /**
     * The cached TaxCloud answer for an identical request was reused.
     */
    public const CACHE = 'cache';

    /**
     * TaxCloud failed and Magento's own tax rates were used.
     */
    public const MAGENTO_FALLBACK = 'magento_fallback';

    /**
     * No tax was looked up (incomplete address, invalid ZIP, a failed lookup
     * with no fallback or with a certificate applied).
     */
    public const NONE = 'none';
}
