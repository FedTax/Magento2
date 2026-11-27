# Tasks

## 1. V1 latest-lookup rule

- [x] 1.1 `CacheKeyBuilder::forCartLookup(account, cartId)`
- [x] 1.2 `ResultCache::isLatestLookup()` / `markLatestLookup()` (lookup TTL, `taxcloud_rates` tag, no-cart-ID pass-through)
- [x] 1.3 `Api::lookupTaxes()`: serve a hit only when it is the cart's latest lookup; otherwise go live, log it, mark after a live success
- [x] 1.4 A failed re-lookup returns the cached TaxCloud answer with a warning (no client, SOAP fault, error response)

## 2. Taxed destination

- [x] 2.1 `Model/Address/TaxDestination` (record/recorded on the quote, encode/decode, `fromV3`, `mergeVerified`, normalisation rejecting estimates and unusable values)
- [x] 2.2 Record the post-verification destination in both gateways' `lookupTaxes()` (cleared first, recorded before the cache check)
- [x] 2.3 `sales_order.taxcloud_tax_destination` in `db_schema.xml` and the whitelist
- [x] 2.4 `Observer/Sales/PersistTaxDestination` on `sales_model_service_quote_submit_before`
- [x] 2.5 `Observer/Sales/Address` uses the shared `mergeVerified()` rule

## 3. Order side

- [x] 3.1 `RequestBuilder::buildDestinationFromOrder()` prefers the stored destination (Canada only when allowed); `hasTaxedDestination()`; log suffix
- [x] 3.2 `RestGateway::orderDestination()` for capture and the exempt re-create: stored, else verified when Verify Address is on, else as entered
- [x] 3.3 `RestRequestBuilder::buildOrderPayload()` accepts the resolved destination
- [x] 3.4 `Api` SOAP exempt re-create verifies the order address when no destination is stored

## 4. Tests

- [x] 4.1 Unit: `TaxDestinationTest`, `CacheKeyBuilderTest`, `ResultCacheTest` (latest-lookup record)
- [x] 4.2 Unit: `ApiTest` (re-lookup after another lookup of the cart, stale answer kept on failure, destination recorded, estimate not recorded, exempt re-create stored/verified/as entered)
- [x] 4.3 Unit: `RestGatewayTest` (verified destination recorded; capture stored/verified/failed verification/verify off/Canada)
- [x] 4.4 Unit: `RequestBuilderTest` (stored destination preferred, unreadable fallback, Canada gate, log), `RestRequestBuilderTest` (payload uses the resolved destination), `PersistTaxDestinationTest` (copy, nothing when unrecorded, event and schema wiring)
- [x] 4.5 Integration (approved by the maintainer): `LookupCaptureAgreementTest`, covering the SOAP checkout sequence (full address, estimate, full address cached, placement; the lookup filed before capture is the verified one) and REST placement (`POST /orders` carries the cart's verified destination; the order stores it)
- [x] 4.6 PHPUnit 9.5/10.5/12.5 compatibility audit of the added test code

## 5. Docs and release notes

- [x] 5.1 `docs/checkout.md`, `docs/capture.md`, `docs/settings.md`, `docs/logs.md`
- [x] 5.2 `CHANGELOG.md` 1.6.3: Fixed, Changed, Tests; the intro now says `setup:upgrade` adds a column
