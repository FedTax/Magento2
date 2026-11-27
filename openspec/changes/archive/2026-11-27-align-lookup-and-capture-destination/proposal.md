# Proposal

## Why

TaxCloud can file a different tax for an order than the tax Magento charged. A merchant's October return was $847 short of what their store collected. Order 001069539 charged $6.75 from a lookup at the verified ZIP+4, while TaxCloud captured $3.58 from a ZIP5 lookup sent 0.76 seconds later for the same cart. TaxCloud data shows the same pattern on 1,402 carts for that merchant and on 454 carts across 9 other Magento stores (2026-08-24 to 2026-11-24).

There are two mechanisms, one per transport:

- **V1 SOAP.** `AuthorizedWithCapture` names only the cart, and TaxCloud files the latest Lookup it received for that cart.
  - Checkout prices one cart many times, and the extension answers repeats from its cache without calling TaxCloud.
  - So if a different Lookup went out live after the one the cart ends up charged, TaxCloud files the other one and Magento keeps the cached tax. Examples of such a Lookup: an estimate at the ZIP5 (picking a shipping method re-prices with only the postcode on file), or an address that failed verification.
- **V3 REST.** The order is filed with its own destination, rebuilt from the address as typed (ZIP5). The cart was priced at the verified address (ZIP+4). A ZIP5 that straddles a jurisdiction boundary is then filed somewhere other than where it was taxed.

## What Changes

- **V1: a cached answer is applied only while it is the latest Lookup TaxCloud holds for the cart.**
  - After every live Lookup, the extension records which Lookup TaxCloud now holds for that cart.
  - A cached answer for any other Lookup of the same cart is looked up again live. That makes it the latest again, so the capture files what Magento charges.
  - If that live Lookup fails, the cached TaxCloud answer is still charged and a warning is logged, rather than falling back to Magento's rates or no tax.
- **Both transports: the order remembers the destination its cart was taxed at.**
  - Every pricing records the destination it sent, after address verification, on the quote. An estimate placeholder is never recorded.
  - Quote submission copies it to a new `sales_order.taxcloud_tax_destination` column.
- **V3 capture, and the exempt re-create on both transports, file the order at that destination.**
  - An order without one (placed before this release, or priced outside the request that placed it) uses its own address.
  - That address is verified first when Verify Address is on. Verification answers are cached, so this is normally free.
- Log lines name each case: a re-lookup because the cached answer was not the cart's latest, a stale answer kept after a failure, the order's destination being the one it was taxed at, and the order address being verified because no destination was recorded.
- New database column. `setup:upgrade` adds it.

## Non-goals

- **Sending estimate lookups under their own cart ID.** It is redundant once a cached answer is applied only while it is the cart's latest Lookup, and it would not cover the other trigger (verification failing or being skipped).
- **A per-request "placement" flag** that forces the final pricing live. Magento never prices the cart inside `QuoteManagement::submit()`. Storefront checkout prices it earlier in `placeOrder()`, and admin order creation in the controller before `createOrder()`. So such a flag would miss the pricing it targets. The latest-lookup rule covers every placement path, with no extra Lookup when nothing changed.
- **V3 carts.** A v3 order is created directly with its own amounts and never converts a cart, so the latest-lookup rule is not applied to REST lookups.
- **Correcting orders already filed.** They keep what TaxCloud filed. Filing corrections are a support process.
- **Multi-address checkout.** One cart ID with several shipping addresses cannot be captured coherently through a V1 cart; its behavior is unchanged.

## Store scoping

No new setting. Every read resolves against the entity's store:

- the Verify Address gate for an order-side verification, against the order's store;
- the lookup cache lifetime and the latest-lookup record's lifetime, against the quote's store;
- the Canada gate when reading an order's recorded destination, against the order's store.

The latest-lookup record is keyed per TaxCloud account (API ID) and cart, the same way TaxCloud keeps carts.

## Capabilities

### New Capabilities
- `lookup-capture-agreement`: TaxCloud files, for each order, the tax and destination Magento charged it at, on both transports.

### Modified Capabilities
- `lookup-result-cache`: a cached V1 answer is served only while it is the latest Lookup TaxCloud holds for the cart.
- `cart-tax-estimate`: "Checkout replaces the estimate" now holds when the full address is answered from the cache, too.
- `tax-address-sourcing`: an order is filed at the destination its cart was priced at, verification included, instead of an address only "understood as the same".

## Impact

- **Code:**
  - `Model/Api.php`, `Model/Gateway/Rest/RestGateway.php`, `Model/Gateway/Rest/RestRequestBuilder.php`, `Model/Gateway/RequestBuilder.php`
  - `Model/Cache/ResultCache.php`, `Model/Gateway/CacheKeyBuilder.php`
  - new `Model/Address/TaxDestination.php`
  - new `Observer/Sales/PersistTaxDestination.php`; `Observer/Sales/Address.php` (shares the verify-merge rule)
- **Config:** `etc/events.xml`, `etc/db_schema.xml`, `etc/db_schema_whitelist.json`.
- **Tests:** unit tests for each of the above; one integration test class covering a SOAP checkout sequence and a REST placement.
- **Docs:** `docs/checkout.md`, `docs/capture.md`, `docs/settings.md`, `docs/logs.md`, and `CHANGELOG.md` under 1.6.3.
- **Cost:** at most one extra V1 Lookup when a cart's destination changes back and forth during checkout. Nothing extra otherwise.
