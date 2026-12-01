# Proposal

## Why

Andra Group (HerRoom) reported orders where one or two lines carried two or three times the expected tax while another line in the same order was correct: order #2000543282 charged $8.03 on each of two $27.30 lines in Olympia WA (29.41%, three times the 9.82% rate) and $2.68 on the third. The ticket blamed the tax-inclusive price setters in the tax collector, but those were already snapshotted in 1.2.0, and Magento core overwrites them afterwards anyway. The investigation found no remaining place where a line's tax is added up across pricing passes.

What remains are causes the extension cannot rule out from code alone, and cannot see in the field today:

- The pre-1.6.2 cache bug, which could give a line another line's tax (fixed in 1.6.2, only fits if the orders had lines the ticket did not list).
- Magento's own tax rates reaching the order through the fallback or a skipped collector, with overlapping native rules.
- Two cart items sharing one internal tax-calculation label, which makes one of them skip the collector's write and keep whatever tax it had. Magento copies the label when an item is cloned (cart merge, extensions), and an item added after the subtotal collector ran can be given a label another item already holds. Nothing guards against this today.

The root cause needs Andra's order data. Until it arrives, the extension should close the one hole it can close (shared labels) and make the others visible: today an over-taxed line leaves no trace in the log, "Using Cache" says nothing about what was applied, and the diagnostics bundle does not show Magento's applied-tax records.

## What Changes

- **Unique labels before pricing.** Before asking Magento to build the tax details, the collector gives any cart item that shares its label with another item, or has none yet, a label no other item holds, and logs a warning naming the items. This is the only change to how tax is calculated.
- **Unwritten lines are reported.** After pricing, a top-level cart item that received no tax from the collector is logged as a warning.
- **Implausible line tax is reported.** A line whose tax exceeds 16% of its discounted row total, or that carries tax on a zero total, is logged as critical with the cart's line table and where the tax came from (TaxCloud live, cache, Magento fallback). Amounts are never changed.
- **One line-tax summary per lookup** at Basic logging: each line's label, SKU, price × quantity, tax and the source.
- **Order placement check.** When an order is placed, if the sum of its lines' tax plus shipping tax does not match the order's tax, a critical line is logged.
- **Diagnostics bundle.** `order.json` gains Magento's applied-tax rows (`sales_order_tax`, `sales_order_tax_item`) and line tax checks (rate outliers, line total against order total); the summary flags both.
- A misleading code comment that tied order #2000543282 to the snapshot code is corrected.
- Docs for the new log lines, bundle content and how to read them; a CHANGELOG entry.

## Non-goals

- Finding or fixing the root cause of Andra's 2x/3x lines. That is pending their order data (extension version, order and tax rows, TaxCloud's record of the carts, logs).
- Correcting tax on orders already placed.
- Changing any tax amount when a check fails: every check except the label fix only logs.
- Removing the pre-tax snapshot code in the collector.
- Changing how the Magento fallback computes tax, or when it is used.
- New settings. The rate ceiling is fixed.

## Store scoping

No new setting. The new log lines go through the existing TaxCloud logger, which is already pointed at the quote's or order's store, so each store's Logging mode decides whether they are written. The order placement check runs only for orders whose own store has TaxCloud enabled (`$order->getStoreId()`), and the bundle's new rows are read for the order being exported.

## Capabilities

### New Capabilities
- `line-tax-integrity`: the guard against shared tax-calculation labels and the logged checks on line tax during pricing and at order placement.

### Modified Capabilities
- `diagnostics-bundle`: the order section records Magento's applied-tax rows and the line tax checks, and the summary flags them.

## Impact

- `Model/Tax.php`: label guard, unwritten-line warning, rate check, per-lookup summary; comment fix.
- New `Model/LineTax/` helpers (rate rules and order totals, lookup source marker).
- `Model/Api.php`, `Model/Gateway/Rest/RestGateway.php`, `Model/Fallback/MagentoTaxFallback.php`: mark where a lookup's tax came from (one line per outcome).
- New observer on `sales_model_service_quote_submit_before`; `etc/events.xml`, `etc/di.xml`.
- `Model/Diagnostics/Bundle/Section/OrderSection.php`, `Model/Diagnostics/Bundle/Summary/SummaryRenderer.php`, a reader for the applied-tax rows.
- Unit tests for all of the above.
- `docs/logs.md`, `docs/diagnostics.md`, `docs/common-problems.md`, `CHANGELOG.md`.
- A few more log lines per checkout at Basic logging (one summary per pricing pass).
