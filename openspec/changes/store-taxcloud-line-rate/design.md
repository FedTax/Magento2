# Design

## Where the percent lands

`Tax::collect()` writes the percent three times per product line: on the quote item, on the tax detail, and on the base tax detail. Core's `CommonTaxCollector::updateItemTaxInfo()` (run by `processProductItems()`) then copies the tax detail's percent onto the quote item, the base detail last, and the quote-to-order fieldset copies `quote_item.tax_percent` to `sales_order_item.tax_percent`. All three now get the same value from one helper, so nothing downstream can overwrite TaxCloud's rate with the old figure.

## Carrying the rate

The lookup result stays an array so no consumer of the amounts changes. Two optional keys travel next to them:

- `product_rate`: item code => rate (fraction). A line without a numeric `tax.rate` has no entry.
- `shipping_rate`: one rate, or null. Shipping lines accumulate into one amount, so one rate describes them only when every shipping line agrees.

The constants live on `LookupGatewayInterface`, the contract every gateway implements. V1 SOAP and `MagentoTaxFallback` produce neither key and need no change.

## Which rate to trust

`LineRate::percent(tax, rowTotal, rate)`:

- uses `round(rate * 100, 4)` when the rate is set, the tax is above 0, and `0 < rate < 1`;
- otherwise returns today's `round(100 * tax / rowTotal, 3)`, or 0 for a zero row total.

An untaxed line (tax class None, qty 0, an exempt customer) records 0 whatever rate came back, which is what the fallback gives too. The fraction bound stops a misread response (a percent where a fraction is expected) from recording 700%.

Rounding to four decimals matches the column. TaxCloud's combined rates in practice have at most five decimals as a fraction (0.08875, 0.14975), which is four as a percent, so they are stored exactly.

## Composite products

A dynamic-price bundle's parent is never sent to TaxCloud; its tax is the sum of its selections'. It records the selections' rate only when every selection with a label has a rate and they are all equal (`LineRate::common()`); otherwise the worked-out percent. Selections themselves are ordinary lines and record their own rates. Fixed-price bundles and configurables are priced as the parent line and need nothing special.

## Cache

Options considered for entries written before rates were kept:

1. **Lenient read (chosen).** The entry serves its amounts; the lines fall back to the worked-out percent.
2. Treat entries without rates as a miss. V1 entries never have rates, so this needs a transport flag to avoid making every V1 entry a permanent miss.
3. Change the cache key. Same effect as 2 for REST, and orphans every entry.

Lookup entries expire by the store's next local midnight at the latest, and `setup:upgrade` cleans the cache, so an old entry is rarely seen at all. When one is, the worst case is today's behaviour for that cart for at most a day, with identical amounts. Neither alternative is worth an extra lookup per cart or a transport flag.

New entries store `rates` (line index => rate) and `shipping_rate` next to `lines` and `shipping`. Unreadable rates are dropped one by one; they never make an entry a miss or a rate of 0.

## Order payload

`RestRequestBuilder::buildOrderPayload()` files item lines with `rate = tax_percent / 100`, so they carry TaxCloud's rate with no code change (0.08875 for 8.875%). The shipping line keeps `round(shipping tax / shipping amount, 5)`: Magento has no tax percent for an order's shipping, and the order may be captured later (invoice or shipment trigger) when the lookup answer is long gone. Storing it would need a schema change, which this ticket does not justify: TaxCloud files the amount, and ERP connectors read Magento's item lines.

## Applied taxes

Left as is. Filling `sales_order_tax` would give connectors a rate per jurisdiction, but TaxCloud's cart answer carries one combined rate per line and no jurisdiction breakdown, so the extension would have to invent rate codes. Out of scope.
