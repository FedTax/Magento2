## 1. Carry the rate

- [x] 1.1 Add optional `RATE_PRODUCT` / `RATE_SHIPPING` result keys to `LookupGatewayInterface`
- [x] 1.2 `RestResponseMapper::applyCartTax()` keeps each line's `tax.rate`; one shipping rate, null when shipping lines disagree or lack one
- [x] 1.3 `ResultCache` stores rates by line position and reads entries without rates leniently

## 2. Apply the rate

- [x] 2.1 `LineRate` helper: TaxCloud's rate to four decimals when the line is taxed and the rate is a fraction, otherwise tax over row total
- [x] 2.2 `Tax::collect()` sets the quote item and product tax details from it; shipping tax details from the shipping rate
- [x] 2.3 Dynamic bundle parent records its selections' shared rate, or falls back when they differ
- [x] 2.4 Verify the v3 order payload's item rate follows `tax_percent` (no code change; comment added); shipping line stays worked out

## 3. Tests

- [x] 3.1 Unit: `LineRateTest` (percent, fallbacks, common rate, read)
- [x] 3.2 Unit: mapper keeps rates, leaves lines without a rate out, shipping agreement
- [x] 3.3 Unit: cache round-trips rates by position, old entries serve amounts, unreadable rates dropped
- [x] 3.4 Unit: gateway returns rates live and from the cache under the reader's codes
- [x] 3.5 Unit: collector records TaxCloud's rate, falls back per line, 0 for untaxed lines, shipping rate, bundle parent
- [x] 3.6 Unit: order payload files the four-decimal rate stored on the order item
- [x] 3.7 Integration: `Rest/LineTaxPercentTest` places a real REST order at 8.25% ($0.83 on $10, which divides back to 8.3%) and checks the saved order item's tax percent, the filed order's item rate, and that a cached repricing records the same rate. E2E: nothing to add

## 4. Wrap-up

- [x] 4.1 Docs: `checkout.md`, `choosing-your-api.md`, `common-problems.md`
- [x] 4.2 CHANGELOG Unreleased Fixed entry
