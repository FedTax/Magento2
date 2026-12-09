# Proposal

## Why

Ticket DEV-7579 (Linear copy INT-31 was canceled on 2026-11-12 for an unknown reason; the ticket is treated as the requirement anyway).

On V3 REST, TaxCloud answers every cart line with its tax amount and its combined rate (`tax.rate`, a fraction). The extension keeps only the amount and records each line's `tax_percent` as `round(100 * tax / row total, 3)`. Because the amount is rounded to the cent, a 7% line can record 6.998% and a 7.25% line 7.247%. The tax detail's row total is the price before discount, so a discounted line records less still (6.3% for a 7% line with 10% off). Magento copies `quote_item.tax_percent` to `sales_order_item.tax_percent`, so merchants who sync orders into an ERP get a rate table full of near-duplicates. Reported by Glacier Tanks (64347, Odoo via the Sodexis connector).

The same back-calculated percent also reaches TaxCloud: the v3 order payload files each item line's rate as `tax_percent / 100`.

## What Changes

- The REST response mapper keeps each line's `tax.rate` next to its amount: per product line by item code, and one shipping rate (null when shipping lines disagree or one has none). The keys are optional in the lookup result contract (`LookupGatewayInterface::RATE_PRODUCT`, `RATE_SHIPPING`).
- The tax collector sets `tax_percent` on the quote item and on the product and shipping tax details from TaxCloud's rate, to four decimals of a percent (the column's precision), when the line was taxed and the rate is a fraction between 0 and 1.
- The back-calculation stays as the fallback whenever there is no usable rate: V1 SOAP (no rates), Magento's fallback rates, cache entries written without rates, and a dynamic bundle whose selections were taxed at different rates (a bundle whose selections share one rate records it). An untaxed line records 0.
- Cached lookup entries store the rates by line position next to the amounts. An entry without rates still serves its amounts (lenient read).
- The v3 order payload needs no code change: its item rate is `tax_percent / 100`, which now is TaxCloud's rate. Pinned by a unit test.

## Capabilities

### New Capabilities
- `line-tax-rate`: which rate a cart and order line records, and when it falls back to the worked-out percent.

### Modified Capabilities
- `lookup-result-cache`: cached results keep TaxCloud's rates by line position; entries without rates still serve their amounts.

## Non-goals

- No schema change. `quote_item.tax_percent` and `sales_order_item.tax_percent` are decimal(12,4), which holds every US and Canadian combined rate exactly (8.875, 14.975).
- The applied-taxes tables (`sales_order_tax`, `sales_order_tax_item`) stay empty for TaxCloud lines; the collector keeps clearing applied taxes on purpose.
- The shipping line of the v3 order payload keeps its worked-out rate: Magento stores no tax percent for an order's shipping, so carrying TaxCloud's shipping rate to capture time would need a new column. TaxCloud files the amount; the rate on that line is informational.
- Existing orders are not corrected.
- Nothing on the Odoo/Sodexis side.

## Store scoping

No configuration is read. The rate comes from the lookup answer for the quote, which is already resolved against the quote's store.

## Impact

`Api/LookupGatewayInterface.php`, `Model/Gateway/Rest/RestResponseMapper.php`, `Model/Cache/ResultCache.php`, `Model/Tax.php`, new `Model/LineTax/LineRate.php`, a comment in `Model/Gateway/Rest/RestRequestBuilder.php`, `phpcs.xml.dist` (static-helper exclusion), unit tests, one REST integration test. Merchant docs: `checkout.md`, `choosing-your-api.md`, `common-problems.md`. No tax amount changes on any path.

## Open questions

- Which field the Sodexis connector reads. The ticket says it computes amount / subtotal itself; if so, Glacier Tanks sees no change until the connector reads `tax_percent`.
- Which API type Glacier Tanks is on. On V1 SOAP nothing changes for them.
