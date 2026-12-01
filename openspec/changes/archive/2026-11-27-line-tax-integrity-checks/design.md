# Design

## Context

`Tax::collect()` builds Magento's tax details (`getQuoteTaxDetails()` → `mapItems()`), looks up TaxCloud tax keyed by each item's tax-calculation label (`tax_calculation_item_id`), writes each line's tax onto its tax detail, and lets core `processProductItems()` copy those onto the quote items. Every map in that chain is keyed by label, and the last item with a given label wins: `$keyedAddressItems` in `Tax::collect()` and in core `processProductItems()`, `$indexedItems` in the request builder, core `TaxCalculation`. An item whose label another item also holds is never written and keeps whatever tax it carried before: Magento's native tax from the subtotal collector, a clone's tax, or a stale amount.

Labels are transient (`sequence-N` from a per-collector counter in `CommonTaxCollector::mapItem()`, assigned only when an item has none). Two ways to end up with a shared label:

- `Quote\Item::__clone()` keeps `tax_calculation_item_id`, so a cloned item (`Quote::merge()` at login, extensions duplicating lines) arrives labelled like its original.
- `tax_subtotal`, `tax` and `weee` are separate collector instances with separate counters. An item added after `tax_subtotal` labelled the cart (a free-gift rule adding a line mid-collect) gets its label from the `tax` collector's counter, which can hand out `sequence-1` again.

The remaining candidate causes for Andra's lines (pre-1.6.2 cache, Magento's own rates via fallback or a skipped collector) cannot be guarded against in code, only made visible.

## Goals / Non-Goals

**Goals:** make shared labels impossible inside the TaxCloud collector; make an over-taxed line, an unwritten line, and an order whose lines do not add up show in the TaxCloud log and in the diagnostics bundle; say where each lookup's tax came from.

**Non-goals:** root cause for Andra; changing any amount when a check fails; settings.

## Decisions

### 1. Label guard runs in `Tax::collect()` before `getQuoteTaxDetails()`

Walk `$shippingAssignment->getItems()` in order, considering the items `mapItems()` will label: top-level items, and children of a parent with `getHasChildren() && isChildrenCalculated()` (dynamic-price bundle children). Configurable children are skipped, as core never labels them.

- An item whose label is already held by a different object (compared by `spl_object_id`) is relabelled.
- An item with no label is labelled now, rather than leaving it to `mapItem()`, so the label is guaranteed unused.
- New labels come from the collector's own `getNextIncrement()` in the same `sequence-N` format `mapItem()` uses, skipping values any item already holds. This is exactly what `mapItem()` would have done, minus the collision.
- A shared label is logged as a warning (quote ID, item IDs, SKUs). Filling a missing label is not logged: on a normal cart nothing is missing at this point, and when something is, the outcome is identical to core's.

Because `mapItem()` only assigns a label when the item has none, both `getQuoteTaxDetails()` calls (base and quote currency) see the guarded labels.

Interaction with the 1.6.2 cache: cached answers are stored by line position and applied to the current request's labels, and the cache key is built from the request (item IDs from SKUs, prices, quantities, positions), not labels. Relabelling therefore changes neither the key nor which answer a line receives.

*Alternative considered:* clearing the duplicate's label and letting `mapItem()` assign it. Rejected: the `tax` collector's counter can hand out a label the subtotal collector already used.

### 2. Lookup source travels as a transient quote flag

`Tax::collect()` unsets `taxcloud_lookup_source` on the quote before the lookup. The gateways set it to `cache` on a cache hit and `live` on a successful live lookup (one line each, SOAP and REST), and `MagentoTaxFallback::calculate()` sets `magento_fallback`. Unset after the lookup means `none` (incomplete address, invalid ZIP, a failed lookup without fallback or with a certificate applied). Constants live in `Model\LineTax\LookupSource`.

*Alternative considered:* adding the source to the returned amounts array. Rejected: the array is what the cache stores, so a cache hit would report the source of the original lookup.

### 3. Rate rules in one place: `Model\LineTax\LineTaxInspector`

A dependency-free service holding the ceiling and the arithmetic, used by the collector, the placement observer and the diagnostics bundle so all three agree:

- `RATE_CEILING = 0.16`, `TOLERANCE = 0.02`.
- A line is implausible when `tax − 0.16 × basis > 0.02`, where `basis = row total − discount`. With `basis ≤ 0` this reduces to "more than two cents of tax on a free line".
- Order totals: sum of line tax (excluding parents with `isChildrenCalculated()`, and children of parents without it) plus shipping tax, compared with the order's tax, mismatch above one cent. The Colorado Retail Delivery Fee is its own total (`taxcloud_rdf_amount`), never part of the order's tax or an item, so it needs no exclusion.

**Why 16%.** The highest combined US sales tax rates are around 13.5% (a few Alabama and Louisiana localities); Canadian GST + QST is 14.975% and HST is at most 15%. 16% clears every legitimate rate with headroom, while a doubled ordinary rate (2 × 8% = 16%+) or tripled one is caught. A line at 2x a low rate (e.g. 2 × 6%) is not caught; the order placement check and the bundle's per-line rates cover those. The two-cent tolerance stops one-cent rounding on very cheap lines ($0.05 taxed $0.01) from being reported.

### 4. Checks in the collector are log-only and run after the existing writes

- **Rate check and summary** use the amount the collector just wrote and the tax detail's row total (quote currency) minus the quote item's discount — the same basis the TaxCloud request uses (`price − discount / qty`). Bundle parents priced by their children are skipped; their children are checked.
- **Summary** is one `info` line per pass, e.g. `Line tax (source: cache): sequence-1 SKU-A 27.30x1=2.68; sequence-2 SKU-B 27.30x1=2.68; shipping 0.00`. Info is written under Basic logging; payloads remain Advanced-only. SKUs, prices and labels only; no customer or address data.
- **Unwritten-line warning** compares the top-level, non-deleted items in the shipping assignment against the objects the collector wrote. With the label guard in place this should never fire; it exists to catch whatever else drops a line (Magento's address item cache, an extension swapping items mid-collect).
- **Critical** for an implausible line, with the full line table and source. The collector's logger is already scoped to the quote's store by the gateway.

### 5. Order placement check: `Observer\Sales\VerifyLineTaxTotals`

On `sales_model_service_quote_submit_before`, next to `VerifyTaxCollector`. It runs when the order's store has TaxCloud enabled and the quote carries `Tax::COLLECTED_FLAG` (our collector priced it in this request). Orders with Fixed Product Tax on any line are skipped: Magento prices FPT, and any tax on it, through its own extra-taxable items outside the line tax the collector writes, so the comparison would be unreliable. A mismatch is logged as critical via `GatewayLogger` (store set to the order's), with the order's increment ID, quote ID, line tax, shipping tax, order tax and difference. It also catches tax added by another module that is not attached to any line (a taxed extra fee), which the message says plainly.

Not rate-limited: each order is a separate event and the message is the per-order evidence support needs.

### 6. Diagnostics bundle

- `AppliedTaxReader` wraps core's `Sales\Order\Tax\Collection::loadByOrder()` (rates: code, title, percent, amount, base amount, priority, process) and `Sales\Model\ResourceModel\Order\Tax\Item::getTaxItemsByOrderId()` (per-item rows). Read failures return an `error` entry instead of failing the section.
- `order.json` gains `items.lines[].effective_rate_percent`, `magento_applied_taxes` (`rates`, `items`, `note`) and `line_tax_checks` (`rate_ceiling_percent`, `rate_outliers`, `totals`).
- `summary.md` shows a "Line tax checks" line under the order and warns on outliers, a total mismatch, and applied-tax rows unless the order's outcome is an order-rule skip. TaxCloud-priced lines and the fallback clear Magento's applied taxes, so rows mean part of the tax came from Magento's own rules (or FPT, which the warning names).

### 7. Comment fix

The comment above the pre-tax snapshot in `Tax::collect()` claims the snapshot prevents the compounding seen on order #2000543282. Core overwrites those fields afterwards, and the order's symptom was the tax amount, not the incl-tax display. The comment is corrected; the code stays.

## Risks / Trade-offs

- **Relabelling changes a label core or another extension already keyed on.** Labels are transient per-request keys; the subtotal collector's results for that pass are already final. A cloned duplicate was previously priced as its original (or not at all), so any observer keyed on the shared label was already wrong.
- **More log volume at Basic.** One summary line per pricing pass (checkout runs several). Accepted: it is the only per-line evidence available without Advanced logging.
- **False critical at placement** for stores whose extensions add tax not on any line. The message names that possibility; it is still useful evidence.
- **The ceiling misses 2x on low-rate destinations.** Accepted; the totals check and the bundle's per-line rates remain.

## Migration Plan

None. No schema, no setting, no cache change. Rollback is reverting the code.

## Open Questions

None blocking. The root cause question stays open pending Andra's data (listed in the proposal's non-goals).
