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

namespace Taxcloud\Magento2\Model;

use Taxcloud\Magento2\Api\LookupGatewayInterface;
use Taxcloud\Magento2\Model\LineTax\LineRate;
use Taxcloud\Magento2\Model\LineTax\LineTaxInspector;
use Taxcloud\Magento2\Model\LineTax\LookupSource;

/**
 * Tax totals calculation model
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class Tax extends \Magento\Tax\Model\Sales\Total\Quote\Tax
{
    /**
     * Quote data key marking that this collector ran for the quote.
     *
     * Read by \Taxcloud\Magento2\Observer\Sales\VerifyTaxCollector at order
     * placement. Deliberately not a db_schema column: it only has to survive
     * from collectTotals() to submit within the same request.
     */
    public const COLLECTED_FLAG = 'taxcloud_tax_collected';

    /**
     * TaxCloud store-scoped configuration reader
     *
     * @var \Taxcloud\Magento2\Model\Config\TaxcloudConfig
     */
    protected $taxcloudConfig;

    /**
     * TaxCloud tax-lookup gateway
     *
     * @var \Taxcloud\Magento2\Api\LookupGatewayInterface
     */
    protected $tcapi;

    /**
     * TaxCloud Logger
     *
     * @var \Psr\Log\LoggerInterface
     */
    protected $tclogger;

    /**
     * Decides whether an order processing rule takes this quote away from
     * TaxCloud. Null only under a stale compiled DI, where rules are not applied.
     *
     * @var \Taxcloud\Magento2\Model\OrderRule\QuoteSkipResolver|null
     */
    private $skipResolver;

    /**
     * Rate and total rules shared with the order placement check and the
     * diagnostics bundle.
     *
     * @var LineTaxInspector
     */
    private $lineTaxInspector;

    /**
     * Class constructor
     *
     * @param \Magento\Tax\Model\Config $taxConfig
     * @param \Magento\Tax\Api\TaxCalculationInterface $taxCalculationService
     * @param \Magento\Tax\Api\Data\QuoteDetailsInterfaceFactory $quoteDetailsDataObjectFactory
     * @param \Magento\Tax\Api\Data\QuoteDetailsItemInterfaceFactory $quoteDetailsItemDataObjectFactory
     * @param \Magento\Tax\Api\Data\TaxClassKeyInterfaceFactory $taxClassKeyDataObjectFactory
     * @param \Magento\Customer\Api\Data\AddressInterfaceFactory $customerAddressFactory
     * @param \Magento\Customer\Api\Data\RegionInterfaceFactory $customerAddressRegionFactory
     * @param \Magento\Tax\Helper\Data $taxData
     * @param \Taxcloud\Magento2\Model\Config\TaxcloudConfig $taxcloudConfig
     * @param \Taxcloud\Magento2\Api\LookupGatewayInterface $tcapi
     * @param \Psr\Log\LoggerInterface $tclogger Config-gated proxy, bound in di.xml
     * @param \Magento\Framework\Serialize\Serializer\Json $serializer
     * @param \Taxcloud\Magento2\Model\OrderRule\QuoteSkipResolver|null $skipResolver Bound in di.xml
     * @param LineTaxInspector|null $lineTaxInspector Bound in di.xml; stateless, so defaulted when absent
     */
    public function __construct(
        \Magento\Tax\Model\Config $taxConfig,
        \Magento\Tax\Api\TaxCalculationInterface $taxCalculationService,
        \Magento\Tax\Api\Data\QuoteDetailsInterfaceFactory $quoteDetailsDataObjectFactory,
        \Magento\Tax\Api\Data\QuoteDetailsItemInterfaceFactory $quoteDetailsItemDataObjectFactory,
        \Magento\Tax\Api\Data\TaxClassKeyInterfaceFactory $taxClassKeyDataObjectFactory,
        \Magento\Customer\Api\Data\AddressInterfaceFactory $customerAddressFactory,
        \Magento\Customer\Api\Data\RegionInterfaceFactory $customerAddressRegionFactory,
        \Magento\Tax\Helper\Data $taxData,
        \Taxcloud\Magento2\Model\Config\TaxcloudConfig $taxcloudConfig,
        \Taxcloud\Magento2\Api\LookupGatewayInterface $tcapi,
        \Psr\Log\LoggerInterface $tclogger,
        ?\Magento\Framework\Serialize\Serializer\Json $serializer = null,
        ?\Taxcloud\Magento2\Model\OrderRule\QuoteSkipResolver $skipResolver = null,
        ?LineTaxInspector $lineTaxInspector = null
    ) {
        $this->taxcloudConfig = $taxcloudConfig;
        $this->skipResolver = $skipResolver;
        $this->lineTaxInspector = $lineTaxInspector ?? new LineTaxInspector();
        $this->tcapi = $tcapi;

        $this->tclogger = $tclogger;

        parent::__construct(
            $taxConfig,
            $taxCalculationService,
            $quoteDetailsDataObjectFactory,
            $quoteDetailsItemDataObjectFactory,
            $taxClassKeyDataObjectFactory,
            $customerAddressFactory,
            $customerAddressRegionFactory,
            $taxData,
            $serializer
        );
    }

    /**
     * Collect tax totals for quote address
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @param \Magento\Quote\Api\Data\ShippingAssignmentInterface $shippingAssignment
     * @param \Magento\Quote\Model\Quote\Address\Total $total
     * @return $this
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function collect(
        \Magento\Quote\Model\Quote $quote,
        \Magento\Quote\Api\Data\ShippingAssignmentInterface $shippingAssignment,
        \Magento\Quote\Model\Quote\Address\Total $total
    ) {
        // Diagnostics marker, set before the enabled check on purpose: it
        // records that OUR class got the tax collector slot, which is a
        // different question from whether the store has TaxCloud switched on.
        // Its absence at order placement is how
        // \Taxcloud\Magento2\Observer\Sales\VerifyTaxCollector detects that
        // another module displaced us — a silent failure otherwise. Transient
        // quote data with no db_schema column, so it is never persisted.
        $quote->setData(self::COLLECTED_FLAG, true);

        // Resolve against the QUOTE's store, not the ambient request store:
        // in admin/API contexts (admin order creation, webhooks) the ambient
        // store is the default store view, not the store this cart belongs to.
        if (!$this->taxcloudConfig->isEnabled($quote->getStoreId())) {
            return parent::collect($quote, $shippingAssignment, $total);
        }

        // An order processing rule with the Skip TaxCloud action: tax this
        // quote exactly as if TaxCloud were off for its store. No Lookup means
        // no address verification, exemption or Canadian tax either — all
        // three only happen inside one.
        $skip = $this->skipResolver ? $this->skipResolver->resolve($quote) : null;
        if ($skip !== null) {
            $this->tclogger->info(
                'Skipping TaxCloud for quote ' . $quote->getId()
                . ' (order rule "' . $skip->getRuleName() . '"); Magento tax rules apply'
            );
            return parent::collect($quote, $shippingAssignment, $total);
        }

        $this->clearValues($total);
        if (!$shippingAssignment->getItems()) {
            return $this;
        }

        // Every map from here on is keyed by an item's tax-calculation label,
        // and the last item holding a label wins: an item sharing its label
        // with another would never get its own tax.
        $this->ensureUniqueLabels($quote, $shippingAssignment->getItems());

        $baseTaxDetails = $this->getQuoteTaxDetails($shippingAssignment, $total, true);
        $taxDetails = $this->getQuoteTaxDetails($shippingAssignment, $total, false);

        //Populate address and items with tax calculation results
        $itemsByType = $this->organizeItemTaxDetailsByType($taxDetails, $baseTaxDetails);

        // Fetch tax amount from TaxCloud. The gateways and the Magento
        // fallback record where the amounts came from; clear any earlier mark.
        $quote->unsetData(LookupSource::QUOTE_KEY);
        $taxAmounts = $this->tcapi->lookupTaxes($itemsByType, $shippingAssignment, $quote);

        // Typed as core types them (CommonTaxCollector::processProductItems):
        // a shipping assignment's items are quote items, and the composite
        // accessors below live on AbstractItem rather than CartItemInterface.
        /** @var \Magento\Quote\Model\Quote\Item\AbstractItem[] $keyedAddressItems */
        $keyedAddressItems = [];
        /** @var \Magento\Quote\Model\Quote\Item\AbstractItem $item */
        foreach ($shippingAssignment->getItems() as $item) {
            // Configurable/composite lines expose a child item with no tax
            // calculation id; using null as an array key is a PHP 8 deprecation
            // (fatal in developer mode). Tax details are keyed by the parent's
            // id, so children are safe to skip here.
            $taxCalculationItemId = $item->getTaxCalculationItemId();
            if ($taxCalculationItemId === null) {
                continue;
            }
            $keyedAddressItems[$taxCalculationItemId] = $item;
        }

        $productTaxTotal = 0.0;

        // Per-line record of what this pass wrote, for the integrity checks.
        $lines = [];
        $writtenItems = [];

        if (isset($itemsByType[self::ITEM_TYPE_PRODUCT])) {
            foreach ($itemsByType[self::ITEM_TYPE_PRODUCT] as $code => $itemTaxDetail) {
                $taxDetail = $itemTaxDetail[self::KEY_ITEM];
                $baseTaxDetail = $itemTaxDetail[self::KEY_BASE_ITEM];

                $quoteItem = $keyedAddressItems[$code];

                // A bundle child's qty is stored per parent while its row total
                // is already parent-multiplied; CompositeItemResolver reconciles
                // the two the same way the Lookup request does.
                $effectiveQty = CompositeItemResolver::quoteQty($quoteItem);
                $isPricedByChildren = CompositeItemResolver::isQuoteParentPricedByChildren($quoteItem);

                // TaxCloud's rate for the line, when the lookup returned one;
                // null makes the percent fall back to tax over row total.
                $rate = null;
                if ($quoteItem->getProduct()->getTaxClassId() === '0' || $effectiveQty <= 0) {
                    $taxAmount = 0;
                    $taxAmountPer = 0;
                } elseif ($isPricedByChildren) {
                    // Never sent to TaxCloud, so it has no amount of its own: show
                    // the sum of its children, which is the tax this line bears.
                    $taxAmount = $this->sumChildTaxAmounts($quoteItem, $taxAmounts);
                    $taxAmountPer = $taxAmount / $effectiveQty;
                    $rate = $this->commonChildRate($quoteItem, $taxAmounts);
                } else {
                    $taxAmount = $taxAmounts[self::ITEM_TYPE_PRODUCT][$code] ?? 0;
                    $taxAmountPer = $taxAmount / $effectiveQty;
                    $rate = LineRate::read($taxAmounts[LookupGatewayInterface::RATE_PRODUCT][$code] ?? null);
                }

                if (!$isPricedByChildren) {
                    // The parent's amount is an echo of its children's, and core
                    // keeps it out of the address total for the same reason.
                    $productTaxTotal += (float) $taxAmount;
                }

                $writtenItems[spl_object_id($quoteItem)] = true;
                if (!$isPricedByChildren) {
                    // A bundle parent priced by its children only echoes their
                    // tax; the children are recorded as lines of their own.
                    $lines[] = [
                        'code' => (string) $code,
                        'sku' => (string) $quoteItem->getSku(),
                        'price' => (float) $taxDetail->getPrice(),
                        'qty' => (float) $effectiveQty,
                        'tax' => (float) $taxAmount,
                        'basis' => (float) $taxDetail->getRowTotal() - (float) $quoteItem->getDiscountAmount(),
                    ];
                }

                // Snapshot pre-tax values on first collect and reuse them on later
                // passes, so the incl-tax fields below never build on an amount a
                // third-party collector changed in between. Core's
                // updateItemTaxInfo() (via processProductItems()) rewrites these
                // fields from the tax details afterwards, so this only governs the
                // values seen until then; it does not affect the tax amount itself.
                // Snapshot invalidates on qty change so genuine cart edits are picked up.
                $currentQty = $effectiveQty;
                if ($quoteItem->getData('taxcloud_pretax_price') === null
                    || (float) $quoteItem->getData('taxcloud_pretax_qty') !== $currentQty
                ) {
                    $quoteItem->setData('taxcloud_pretax_price', (float) $quoteItem->getPrice());
                    $quoteItem->setData('taxcloud_pretax_base_price', (float) $quoteItem->getBasePrice());
                    $quoteItem->setData('taxcloud_pretax_row_total', (float) $quoteItem->getRowTotal());
                    $quoteItem->setData('taxcloud_pretax_base_row_total', (float) $quoteItem->getBaseRowTotal());
                    $quoteItem->setData('taxcloud_pretax_qty', $currentQty);
                }
                $snapPrice        = (float) $quoteItem->getData('taxcloud_pretax_price');
                $snapBasePrice    = (float) $quoteItem->getData('taxcloud_pretax_base_price');
                $snapRowTotal     = (float) $quoteItem->getData('taxcloud_pretax_row_total');
                $snapBaseRowTotal = (float) $quoteItem->getData('taxcloud_pretax_base_row_total');

                // Persist tax onto quote item so tax does not get lost downstream
                // This ensures tax is available when quote is converted to order
                // tax_percent is what Magento copies to the order item: TaxCloud's
                // rate when there is one, otherwise worked out from the amount.
                $quoteItem->setTaxAmount($taxAmount);
                $quoteItem->setBaseTaxAmount($taxAmount);
                $quoteItem->setTaxPercent(
                    LineRate::percent((float) $taxAmount, (float) $taxDetail->getRowTotal(), $rate)
                );
                $quoteItem->setPriceInclTax($snapPrice + $taxAmountPer);
                $quoteItem->setBasePriceInclTax($snapBasePrice + $taxAmountPer);
                $quoteItem->setRowTotalInclTax($snapRowTotal + $taxAmount);
                $quoteItem->setBaseRowTotalInclTax($snapBaseRowTotal + $taxAmount);

                $taxDetail->setRowTax($taxAmount);
                $taxDetail->setPriceInclTax($taxDetail->getPrice() + $taxAmountPer);
                $taxDetail->setRowTotalInclTax($taxDetail->getRowTotal() + $taxAmount);
                $taxDetail->setAppliedTaxes([]);
                // Core's updateItemTaxInfo() copies this onto the quote item.
                $taxDetail->setTaxPercent(
                    LineRate::percent((float) $taxAmount, (float) $taxDetail->getRowTotal(), $rate)
                );

                $baseTaxDetail->setRowTax($taxAmount);
                $baseTaxDetail->setPriceInclTax($baseTaxDetail->getPrice() + $taxAmountPer);
                $baseTaxDetail->setRowTotalInclTax($baseTaxDetail->getRowTotal() + $taxAmount);
                $baseTaxDetail->setAppliedTaxes([]);
                $baseTaxDetail->setTaxPercent(
                    LineRate::percent((float) $taxAmount, (float) $baseTaxDetail->getRowTotal(), $rate)
                );
            }

            $this->processProductItems($shippingAssignment, $itemsByType[self::ITEM_TYPE_PRODUCT], $total);
        }

        $this->reportUnwrittenItems($quote, $shippingAssignment->getItems(), $writtenItems);

        if (isset($itemsByType[self::ITEM_TYPE_SHIPPING])) {
            $shippingTaxDetails = $itemsByType[self::ITEM_TYPE_SHIPPING]
                [self::ITEM_CODE_SHIPPING][self::KEY_ITEM];
            $baseShippingTaxDetails = $itemsByType[self::ITEM_TYPE_SHIPPING]
                [self::ITEM_CODE_SHIPPING][self::KEY_BASE_ITEM];

            $taxAmount = $taxAmounts[self::ITEM_TYPE_SHIPPING];
            $taxAmountPer = $taxAmount / 1;
            $shippingRate = LineRate::read($taxAmounts[LookupGatewayInterface::RATE_SHIPPING] ?? null);

            $shippingTaxDetails->setRowTax($taxAmount);
            $shippingTaxDetails->setPriceInclTax($shippingTaxDetails->getPrice() + $taxAmountPer);
            $shippingTaxDetails->setRowTotalInclTax($shippingTaxDetails->getRowTotal() + $taxAmount);
            $shippingTaxDetails->setAppliedTaxes([]);
            $shippingTaxDetails->setTaxPercent(
                LineRate::percent((float) $taxAmount, (float) $shippingTaxDetails->getRowTotal(), $shippingRate)
            );

            $baseShippingTaxDetails->setRowTax($taxAmount);
            $baseShippingTaxDetails->setPriceInclTax($baseShippingTaxDetails->getPrice() + $taxAmountPer);
            $baseShippingTaxDetails->setRowTotalInclTax($baseShippingTaxDetails->getRowTotal() + $taxAmount);
            $baseShippingTaxDetails->setAppliedTaxes([]);
            $baseShippingTaxDetails->setTaxPercent(
                LineRate::percent((float) $taxAmount, (float) $baseShippingTaxDetails->getRowTotal(), $shippingRate)
            );

            $this->processShippingTaxInfo($shippingAssignment, $total, $shippingTaxDetails, $baseShippingTaxDetails);
        }

        $this->reportLineTax($quote, $lines, (float) ($taxAmounts[self::ITEM_TYPE_SHIPPING] ?? 0));

        //Process taxable items that are not product or shipping
        $this->processExtraTaxables($total, $itemsByType);

        //Save applied taxes for each item and the quote in aggregation
        $this->processAppliedTaxes($total, $shippingAssignment, $itemsByType);

        // Defensive safeguard: if Magento only kept shipping tax in totals, add product tax
        // This handles cases where processAppliedTaxes() or other Magento processes
        // might have dropped product tax from the order totals
        $shippingTaxTotal = (float) ($taxAmounts[self::ITEM_TYPE_SHIPPING] ?? 0);
        $currentTaxTotal = (float) $total->getTaxAmount();
        
        // Check if product tax exists but wasn't included in totals
        // Compare current total to shipping tax (with small tolerance for rounding)
        if ($productTaxTotal > 0.0001 && abs($currentTaxTotal - $shippingTaxTotal) < 0.0001) {
            $this->tclogger->info(
                sprintf('Product tax missing from totals. Adding %.2f to total tax.', $productTaxTotal)
            );
            $total->setTaxAmount($currentTaxTotal + $productTaxTotal);
            $total->setBaseTaxAmount((float) $total->getBaseTaxAmount() + $productTaxTotal);
            $total->addTotalAmount('tax', $productTaxTotal);
            $total->addBaseTotalAmount('tax', $productTaxTotal);
        }

        if ($this->includeExtraTax()) {
            $total->addTotalAmount('extra_tax', $total->getExtraTaxAmount());
            $total->addBaseTotalAmount('extra_tax', $total->getBaseExtraTaxAmount());
        }

        return $this;
    }

    /**
     * Give every item Magento will price a tax-calculation label no other item holds.
     *
     * Core assigns a label (`sequence-N`, from this collector's counter) only to
     * an item that has none, and keys every lookup by it. Two ways leave two
     * items holding one label: a cloned item keeps its original's (Quote::merge()
     * at login, extensions duplicating lines), and an item added after the
     * subtotal collector labelled the cart gets its label from this collector's
     * own counter, which can repeat one the subtotal collector handed out. The
     * later item would then never receive its own tax. Labels are transient
     * request-scoped keys, and the result cache maps answers by line position,
     * so a new label changes neither the request nor the cache key.
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @param array $items The shipping assignment's quote items
     * @return void
     */
    private function ensureUniqueLabels($quote, array $items): void
    {
        $priced = [];
        $taken = [];
        foreach ($items as $item) {
            if (!$this->isLabelledByCore($item)) {
                continue;
            }
            $priced[] = $item;
            $label = $item->getTaxCalculationItemId();
            if ($label !== null && $label !== '') {
                $taken[(string) $label] = true;
            }
        }

        /** @var array<string, int> $holders label => spl_object_id of the item keeping it */
        $holders = [];
        $shared = [];
        foreach ($priced as $item) {
            $label = $item->getTaxCalculationItemId();
            $objectId = spl_object_id($item);
            if ($label !== null && $label !== '') {
                $label = (string) $label;
                if (!isset($holders[$label]) || $holders[$label] === $objectId) {
                    $holders[$label] = $objectId;
                    continue;
                }
                $shared[] = $this->describeItem($item) . ' had label ' . $label;
            }

            do {
                $fresh = 'sequence-' . $this->getNextIncrement();
            } while (isset($taken[$fresh]));
            $taken[$fresh] = true;
            $holders[$fresh] = $objectId;
            $item->setTaxCalculationItemId($fresh);
        }

        if ($shared !== []) {
            $this->tclogger->warning(
                'Quote ' . ($quote->getId() ?: '(new)') . ': cart items shared a tax calculation label, so one'
                . ' of them would not have received its own tax; relabelled before pricing: '
                . implode('; ', $shared)
            );
        }
    }

    /**
     * Whether core's mapItems() prices this item under a label of its own:
     * top-level items, and the children of a parent whose children are
     * calculated (dynamic-price bundles). Configurable children are not.
     *
     * @param \Magento\Quote\Model\Quote\Item\AbstractItem $item
     * @return bool
     */
    private function isLabelledByCore($item): bool
    {
        $parent = $item->getParentItem();
        if (!$parent) {
            return true;
        }

        return $parent->getHasChildren() && $parent->isChildrenCalculated();
    }

    /**
     * Warn about any top-level item this pass wrote no tax to.
     *
     * With unique labels this should never happen; it catches whatever else
     * drops a line (a stale address item list, an item swapped mid-collect).
     * The item keeps whatever amounts it already carried.
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @param array $items The shipping assignment's quote items
     * @param array<int, bool> $writtenItems spl_object_id => true
     * @return void
     */
    private function reportUnwrittenItems($quote, array $items, array $writtenItems): void
    {
        $missed = [];
        foreach ($items as $item) {
            if ($item->getParentItem() || $item->isDeleted() || isset($writtenItems[spl_object_id($item)])) {
                continue;
            }
            $missed[] = $this->describeItem($item);
        }

        if ($missed !== []) {
            $this->tclogger->warning(
                'Quote ' . ($quote->getId() ?: '(new)') . ': no TaxCloud tax was written to '
                . implode('; ', $missed) . '; it keeps the tax it already had'
            );
        }
    }

    /**
     * Log this pass's line tax, and any line whose tax no real rate explains.
     *
     * Log-only: amounts are never changed here.
     *
     * @param \Magento\Quote\Model\Quote $quote
     * @param array<int, array{code: string, sku: string, price: float, qty: float, tax: float, basis: float}> $lines
     * @param float $shippingTax
     * @return void
     */
    private function reportLineTax($quote, array $lines, float $shippingTax): void
    {
        if ($lines === []) {
            return;
        }

        $source = $quote->getData(LookupSource::QUOTE_KEY);
        $source = is_string($source) && $source !== '' ? $source : LookupSource::NONE;
        $table = [];
        $outliers = [];
        foreach ($lines as $line) {
            $table[] = sprintf(
                '%s %s %s x %s = %s',
                $line['code'],
                $line['sku'] !== '' ? $line['sku'] : '(no sku)',
                $this->amount($line['price']),
                rtrim(rtrim(number_format($line['qty'], 4, '.', ''), '0'), '.'),
                $this->amount($line['tax'])
            );
            if ($this->lineTaxInspector->isImplausible($line['tax'], $line['basis'])) {
                $rate = $this->lineTaxInspector->effectiveRatePercent($line['tax'], $line['basis']);
                $outliers[] = sprintf(
                    '%s %s taxed %s on %s (%s)',
                    $line['code'],
                    $line['sku'] !== '' ? $line['sku'] : '(no sku)',
                    $this->amount($line['tax']),
                    $this->amount($line['basis']),
                    $rate === null ? 'no taxable amount' : number_format($rate, 2, '.', '') . '%'
                );
            }
        }
        $summary = implode('; ', $table) . '; shipping ' . $this->amount($shippingTax);

        $this->tclogger->info('Line tax (source: ' . $source . '): ' . $summary);

        if ($outliers !== []) {
            $this->tclogger->critical(
                'Quote ' . ($quote->getId() ?: '(new)') . ': line tax above '
                . (int) round(LineTaxInspector::RATE_CEILING * 100) . '% of the line, which no sales tax rate'
                . ' explains: ' . implode('; ', $outliers)
                . '. Source: ' . $source . '. All lines: ' . $summary
            );
        }
    }

    /**
     * Item identification for log lines: quote item ID and SKU only.
     *
     * @param \Magento\Quote\Model\Quote\Item\AbstractItem $item
     * @return string
     */
    private function describeItem($item): string
    {
        $itemId = $item->getData('item_id');
        $sku = (string) $item->getSku();

        return 'item ' . ($itemId !== null ? (string) $itemId : '(new)') . ' (' . ($sku !== '' ? $sku : 'no sku') . ')';
    }

    /**
     * @param float $amount
     * @return string
     */
    private function amount(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }

    /**
     * Total the looked-up tax of a quote item's children.
     *
     * The tax a dynamic-price bundle's parent line displays: it is not sent to
     * TaxCloud itself, so this is the only amount it can honestly carry.
     *
     * @param \Magento\Quote\Model\Quote\Item\AbstractItem $quoteItem
     * @param array $taxAmounts Lookup amounts keyed by tax-calculation item id
     * @return float
     */
    private function sumChildTaxAmounts($quoteItem, array $taxAmounts)
    {
        $sum = 0.0;

        foreach ($quoteItem->getChildren() as $child) {
            $childCode = $child->getTaxCalculationItemId();
            if ($childCode === null) {
                continue;
            }
            $sum += (float) ($taxAmounts[self::ITEM_TYPE_PRODUCT][$childCode] ?? 0);
        }

        return $sum;
    }

    /**
     * The rate a quote item's children share, from the lookup.
     *
     * The rate a dynamic-price bundle's parent line records: its tax is the
     * sum of its children's, so one rate describes it only when every child
     * was taxed at that rate. Null when the children's rates differ or any
     * child has none, which leaves the percent to be worked out from the
     * amount.
     *
     * @param \Magento\Quote\Model\Quote\Item\AbstractItem $quoteItem
     * @param array $taxAmounts Lookup result, rates under LookupGatewayInterface::RATE_PRODUCT
     * @return float|null
     */
    private function commonChildRate($quoteItem, array $taxAmounts): ?float
    {
        $rates = [];

        foreach ($quoteItem->getChildren() as $child) {
            $childCode = $child->getTaxCalculationItemId();
            if ($childCode === null) {
                continue;
            }
            $rates[] = LineRate::read($taxAmounts[LookupGatewayInterface::RATE_PRODUCT][$childCode] ?? null);
        }

        return LineRate::common($rates);
    }
}
