# Design

## Context

How each transport files an order:

- **V1 SOAP.** `AuthorizedWithCapture` sends `cartID`, `orderID` and dates, and no address or amounts. TaxCloud files the latest Lookup it received for that cart.
- **V3 REST.** `POST /orders` is a self-contained order: lines, Magento's tax amounts and a destination. It never references the v3 cart.

How checkout prices a cart:

- The cart is priced on every totals pass: shipping estimates, `totals-information` when a method is picked, `shipping-information`, payment and placement.
- Repeats are answered from `ResultCache`, keyed on the full request (cart ID, lines, destination after verification).
- Address verification changes only the request. The quote and order addresses keep what the customer typed.

The field case (merchant order 001069539):

1. The full address goes live, verified to ZIP+4, and its answer is cached.
2. `totals-information` sends only country, region and postcode, so a guest's stored address has no street or city. An estimate goes live at the ZIP5.
3. Every later pricing, including placement, uses the full address and hits the cache.

So TaxCloud's latest Lookup for the cart is the estimate, and that is what it files. Magento charges the cached ZIP+4 answer.

Before 1.5.0 there were no estimate lookups. There, the ZIP5 Lookup came from a verification that failed or was skipped. The cache masked it the same way.

## Goals / Non-Goals

**Goals**
- On V1, the Lookup TaxCloud files is always the Lookup whose answer Magento charged, whatever path places the order.
- On V3, the order is filed at the destination its cart was priced at.
- No extra TaxCloud calls when nothing changed.

**Non-Goals:** see the proposal.

## Decisions

### 1. V1: serve a cached answer only while it is the cart's latest Lookup

`ResultCache` gets `markLatestLookup($params, $store)` and `isLatestLookup($params, $store)`.

- **Writing the record.** After every successful live Lookup, `Api::lookupTaxes()` stores the Lookup's own cache key under `CacheKeyBuilder::forCartLookup(apiLoginID, cartID)`. The record uses the same TTL as the Lookup entry (Cache Lifetime capped at the store's midnight) and the same `taxcloud_rates` tag.
- **Reading it.** On a cache hit, the answer is applied only if the record equals the hit's key.
  - Otherwise the Lookup goes live. On success it is cached and recorded as usual, so the next pricing is a plain hit.
  - If the record is missing (expired, flushed), the hit is treated as not the latest and the Lookup goes live. Being unsure costs one Lookup, never a wrong filing.
  - Params without a cart ID cannot be compared, and hits are served as before. This only happens for an unsaved quote, which cannot be placed.
- **Failure.** If the live call fails (no client, SOAP fault, error response), the cached answer is returned with a warning. The shopper was quoted that TaxCloud answer, and Magento's rates or zero would be worse. A capture may then file another Lookup, as before this change; the warning makes that visible.

Alternatives considered:

- **A placement-scoped "fresh lookup" flag (a plugin around `QuoteManagement::submit()`), as first proposed.** Rejected because `submit()`/`submitQuote()` never collect totals:
  - Storefront `placeOrder()` prices the cart in `placeOrderRun()`, through `Payment::importData()` or `collectTotals()`, before calling `submit()`.
  - Admin order creation prices it in the Save controller before `createOrder()`.

  A flag set inside `submit()` would never see a pricing. Moving it to `placeOrder()` would miss admin and API paths. It would also cost one Lookup per order even when nothing changed, and still let a stale cache hit through on any path it doesn't wrap.
- **Separate cart IDs for estimates.** Doesn't cover verification failures. Kept as a non-goal.

V3 lookups don't use the rule: a v3 order never converts the cart, so which cart lookup is "latest" doesn't affect filing.

### 2. Record the taxed destination on the quote, copy it to the order

`TaxDestination` is a static helper with a v1-shaped value object.

- **Recording.**
  - **Where.** `Api::lookupTaxes()` and `RestGateway::lookupTaxes()` clear the record once they know the address, then record the post-verification destination just before the cache check. That covers cached and live answers alike, since the cache key includes the destination.
  - **What.** REST converts its v3 destination with `fromV3()`. Estimate placeholders, missing states and invalid ZIP/postal codes normalise to "nothing recorded".
- **On the quote, in memory.** The record lives on the quote object (`taxcloud_tax_destination` data key, no quote column).
  - Recording on the quote *address* was tried first. `Quote\Address::setData()` consults EAV attribute metadata (`AbstractAddress::isAddressMultilineAttribute`), which costs more per totals pass and needs a fully constructed address.
  - The quote is what both the collector and the quote-submit event receive, as the same instance.
  - The billing-address totals pass of a shippable cart has no items, so `Tax::collect()` returns before the lookup and can't clear the shipping pass's record.
- **No quote column.** Every placement path prices the cart in the request that places it: storefront `placeOrderRun()`, admin Save, REST/GraphQL through the same management service. So the record is in hand at `sales_model_service_quote_submit_before`. A path that skips that pricing falls back to Decision 3's verification, which normally hits the verification cache. A persisted quote column would add a schema change for no path that needs it.
- **Copying to the order.** The new `PersistTaxDestination` observer on `sales_model_service_quote_submit_before` writes the JSON to `sales_order.taxcloud_tax_destination`, directly on the order. The quote-to-order fieldset drops custom columns; see `PersistRetailDeliveryFee`.

### 3. Order side: prefer the stored destination, else verify

- **`RequestBuilder::buildDestinationFromOrder()`** returns the stored destination when it decodes as usable. A Canadian one counts only when the caller allows Canada. It logs `... destination sourced to its <shipping|billing> address, as taxed at checkout`. `hasTaxedDestination()` tells callers which one they got.
- **`RestGateway::orderDestination()`** (capture and exempt re-create) and **`Api::verifyOrderDestination()`** (SOAP exempt re-create) handle orders without a stored destination:
  - With Verify Address on for the order's store and a US destination, they verify the order address through the gateway's own `verifyAddress()`.
  - That path has fix 4's in-memory and persistent outcome cache, so an address verified at checkout costs nothing.
  - The result is merged with the rule the lookup uses (`TaxDestination::mergeVerified()`, now shared with `Observer\Sales\Address`). Any failure keeps the address as entered.
- **`RestRequestBuilder::buildOrderPayload()`** takes the resolved destination as an optional fifth argument and falls back to building one itself.
- **No circular dependency.** A separate DestinationVerifier service would need the address gateway (the Router), which depends on both gateways. Each gateway verifying through itself avoids that.

### 4. Storage format

JSON of the v1 keys (`Address1`, `Address2`, `City`, `State`, `Zip5`, `Zip4`, plus `Country`/`PostalCode` for Canada) in a nullable `text` column. It is written once at placement and never revised: what was taxed doesn't change. The column follows the existing `sales_order` column comments.

## Risks / Trade-offs

- **Extra Lookups.** One per return to an earlier destination of the same cart within the cache lifetime: estimate then full address, or an address edited back. In the field sequence that is one extra Lookup per affected order. No extra calls otherwise.
- **Parallel checkout requests** for one cart can interleave a live Lookup between another request's hit and its placement. The window is milliseconds, and the next pricing repairs it.
- **Merchant edits an order address after placement.** The order is still filed where it was taxed, which is what the tax charged corresponds to.
- **Cache type disabled while Cache Lifetime > 0.** Hits never happen, so every Lookup goes live. That is correct, just as before.

## Migration Plan

`setup:upgrade` adds the nullable column. Existing orders have no stored destination and fall back to Decision 3. Downgrading leaves an unused column. Cached Lookup entries from before the update have no latest-lookup record, so each cart's first cached pricing after updating goes live once.

## Open Questions

None blocking. TaxCloud support could confirm, for an affected V3 store, whether a v3 order's destination is used for sourcing or only stored.
