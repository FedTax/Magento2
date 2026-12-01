## Purpose

Executes the module's seven gateway operations (tax lookup, order capture, refunds, cancellation reversal, order details, address verification, exemption validation) over the TaxCloud v3 REST API, with behavior equivalent to the SOAP implementations wherever the two APIs allow, so a store switched to `api_type = rest` transacts entirely over v3.

## Requirements

### Requirement: Tax lookup executes over the v3 carts endpoint

For a REST-selected store, a tax lookup for a quote SHALL be performed by creating/updating a v3 cart on the store's connection, keyed by a cart identifier stable for the quote, and the per-line tax amounts returned SHALL be applied to the quote's product and shipping tax exactly as the SOAP lookup applies its per-item responses. The request SHALL carry the quote's line items (including shipping as a line item) with their store-resolved TICs, effective prices, quantities, origin and destination addresses — each address carrying its two-letter country code — and, when the destination is in the United States and the customer holds a validated exemption certificate for the destination state, the certificate reference.

A destination lacking a street line or city SHALL NOT short-circuit the lookup; it is priced as an estimate as specified by the `cart-tax-estimate` capability.

#### Scenario: Successful lookup applies per-line tax
- **WHEN** a lookup is performed for a quote on a REST-selected store and the v3 API returns tax for each line item
- **THEN** each product item's tax amount and the shipping tax are populated from the corresponding response lines, keyed back to the originating quote items

#### Scenario: Same-quote lookups reuse the cart identity
- **WHEN** two lookups are performed for the same quote (e.g. the customer changes quantities)
- **THEN** both requests use the same cart identifier so TaxCloud treats them as updates to one cart rather than accumulating abandoned carts

#### Scenario: Addresses state their country
- **WHEN** a lookup is performed for a US destination
- **THEN** both the origin and the destination in the request carry country code `US`

#### Scenario: Pre-flight gates short-circuit without an API call
- **WHEN** the destination is missing a postcode, lacks a region, has a postal code invalid for its country, is outside the US and not an enabled Canadian destination (see the `canada-tax` capability), or the quote has no taxable items
- **THEN** the lookup returns a zero-tax result without calling the v3 API, matching SOAP behavior

#### Scenario: Missing city or street does not short-circuit
- **WHEN** the destination has a valid postcode and region but lacks a city or street line
- **THEN** the lookup calls the v3 API as an estimate rather than returning a zero-tax result

#### Scenario: Lookup results are cached
- **WHEN** a lookup identical to a previously successful one (same post-observer request, same store) occurs within the cache lifetime
- **THEN** the cached result is returned without calling the v3 API

#### Scenario: Failed lookup falls back per store configuration
- **WHEN** the v3 lookup fails (transport error, non-2xx response) for a cart with no applied exemption certificate, and fallback to Magento rates is enabled for the quote's store
- **THEN** tax is calculated from Magento's native tax rules; with fallback disabled, a zero-tax result is returned

#### Scenario: Failed lookup for an exempt cart charges no tax
- **WHEN** the v3 lookup fails for a cart to which an exemption certificate was applied
- **THEN** a zero-tax result is returned regardless of the store's fallback setting, as specified by the `exemption-certificates` capability

### Requirement: Order capture creates a v3 order directly

For a REST-selected store, capturing an order SHALL create a v3 order on the store's connection directly from the Magento order data — line items with their store-resolved TICs, effective prices, quantities, and each line's tax amount and rate as recorded on the Magento order — with the transaction date taken from the order's placement time and the completed date taken from the creation time of the document that triggered the capture, falling back to the current time when no such time is available.

Composite products SHALL file as the lines that carry their taxable basis, which is the same set of lines the cart was filed under (see the `composite-product-tax` capability): a parent-priced composite (configurable, fixed-price bundle) files its parent only, and its zero-priced child rows SHALL never file as additional lines — including when capture runs before the order is persisted and child rows are not yet linked to their parent by ID; a children-priced composite (dynamic-price bundle) files its selections, and the wrapper SHALL NOT file as a line. Because a v3 refund references an order's item identifiers by name, an order filed under identifiers its cart did not use cannot be cleanly refunded.

When capture is triggered, whether it is whole-order, how a repeat attempt is suppressed and how a failed attempt is retried are transport-neutral and specified by the `order-capture-lifecycle` capability; this requirement covers only how a capture, once decided upon, is expressed over v3. The result SHALL be reported as success only when the order is created or already exists in TaxCloud.

#### Scenario: Successful capture
- **WHEN** an order on a REST-selected store is captured per the store's capture trigger
- **THEN** a v3 order is created carrying the order's stored per-line tax, marked completed, and the operation reports success

#### Scenario: Completed date comes from the triggering document
- **WHEN** an order on a REST-selected store is captured on the invoice-payment or shipment trigger
- **THEN** the v3 order's completed date is that invoice's or shipment's creation time, while its transaction date remains the order's placement time

#### Scenario: Composite product files a single line
- **WHEN** an order containing a configurable (or fixed-price bundle) product is captured at order placement, before the order has been persisted
- **THEN** the v3 order carries exactly one line for the composite item — the priced parent — and no zero-priced child line, so later refunds by item reference are unambiguous

#### Scenario: A dynamic-price bundle files its selections
- **WHEN** an order containing a dynamic-price bundle is captured
- **THEN** the v3 order carries one line per selection, at the quantities the order recorded, and no line for the bundle wrapper — the same item identifiers the cart was filed under

#### Scenario: Filed tax matches the tax charged
- **WHEN** an order containing any composite product is captured
- **THEN** the tax filed across the v3 order's lines equals the tax the Magento order charged, with a composite wrapper's tax never counted alongside its selections'

#### Scenario: Duplicate capture is benign
- **WHEN** capture is invoked for an order that was already captured (the v3 API reports the order identifier already exists)
- **THEN** the operation reports success without altering the existing TaxCloud order

#### Scenario: Failed capture reports failure
- **WHEN** the v3 order creation fails for any other reason
- **THEN** the operation reports failure and the error is logged with enough detail to diagnose (status, response detail), with credentials never logged

### Requirement: Order cancellation reverses the capture via full refund

For a REST-selected store, reversing a canceled order's capture SHALL submit a v3 full-order refund (all lines) against the captured order and report success only when TaxCloud accepts it.

#### Scenario: Canceled order is fully refunded
- **WHEN** an uninvoiced captured order on a REST-selected store is canceled
- **THEN** a v3 refund covering the entire order is submitted and the operation reports success on acceptance

### Requirement: Order details are fetched from the v3 order resource

For a REST-selected store, fetching order details SHALL read the v3 order (including its refunds) and expose at minimum whether the order exists, its completion state, and its refund history, in the shape existing callers consume. A missing order SHALL be reported as not-found (null), distinct from errors, which are logged with TaxCloud's reason.

#### Scenario: Existing order returns details
- **WHEN** order details are requested for an order captured via v3
- **THEN** the order's completion date and refund records are returned

#### Scenario: Unknown order returns null
- **WHEN** order details are requested for an order TaxCloud does not know
- **THEN** the operation returns null and callers treat the order as never captured

### Requirement: Address verification executes over the v3 verify-address endpoint

For a REST-selected store, address verification SHALL submit the address parts to the v3 verify-address endpoint and return the normalized address in the same shape the SOAP implementation returns (Address1, Address2, City, State, Zip5, Zip4), so transport-unaware callers behave identically. Verification failures SHALL return false, leaving the caller's address unchanged. Verification outcomes, successes and failures, SHALL be remembered and cached as the `address-verification-cache` capability defines. In-lookup verification SHALL only be attempted for US destinations; a destination in any other country SHALL be left unchanged without a verification request.

#### Scenario: Verified address is normalized and cached
- **WHEN** an address is verified successfully on a REST-selected store
- **THEN** the normalized address is returned in the established shape and cached, and a repeat verification within the cache lifetime does not call the v3 API

#### Scenario: Unverifiable address returns false
- **WHEN** the v3 API cannot verify the address
- **THEN** the operation returns false, the original address remains in use, and the failure is remembered so the address is not sent again on the next totals pass

#### Scenario: Non-US destination is not verified
- **WHEN** a lookup with address verification enabled carries a Canadian destination
- **THEN** no verify-address request is made and the destination is sent as built

### Requirement: Exemption certificates are validated via the v3 exemption-certificates endpoint

For a REST-selected store, the v3 API SHALL supply the certificate operations the `exemption-certificates` capability defines: listing a customer's certificates by their TaxCloud customer identity, creating a certificate on the store's connection, and deleting one. Which certificate then applies to an order, and whether it may be applied at all, is decided by that capability rather than here.

A certificate's covered states SHALL be taken from the two-letter state abbreviation carried on each state entry of the v3 certificate, as the v3 exemption-certificate schema defines it. State entries carrying no usable abbreviation SHALL be discarded rather than causing the whole certificate to be treated as covering nothing.

Where the v3 representation of a certificate omits detail the v1 representation carries, or returns a value outside the range its own schema documents, the omission SHALL be carried through as absent detail rather than substituted — a REST store shows less about a certificate than a SOAP store, and never shows something untrue about it.

The listing SHALL be requested for the store's own connection, so a TaxCloud account carrying several connections does not expose one store's certificates to another.

#### Scenario: Certificate covering the destination state validates
- **WHEN** the customer's certificate lists the destination state among its covered states
- **THEN** the certificate identifier is returned and applied to the lookup

#### Scenario: Certificate not covering the state is rejected
- **WHEN** the certificate does not list the destination state
- **THEN** null is returned and the lookup proceeds without exemption

#### Scenario: Covered states are read as the v3 schema shapes them
- **WHEN** the v3 API returns a certificate whose covered states are the structured state entries the exemption-certificate schema defines, each carrying a two-letter abbreviation
- **THEN** every one of those abbreviations is recognized as a covered state, so a certificate covering the destination state validates rather than being read as covering nothing

#### Scenario: Unusable state entries do not discard the rest
- **WHEN** a certificate's covered states include an entry with no usable two-letter abbreviation alongside entries that have one
- **THEN** the usable abbreviations are still recognized as covered states, and the destination state matches if it is among them

#### Scenario: Certificate with no covered states is rejected
- **WHEN** the certificate is found and enabled but lists no covered state
- **THEN** null is returned and the lookup proceeds without exemption

#### Scenario: v3 supplies the certificate operations
- **WHEN** a REST-selected store lists, creates or deletes a customer's certificates
- **THEN** each is performed against the v3 API and reports success only when v3 accepts it

#### Scenario: Detail v3 does not carry is reported as absent
- **WHEN** a certificate is read over v3 and the representation omits detail the v1 representation would carry, or reports a value outside its documented range
- **THEN** that detail is absent rather than replaced by a substitute value

#### Scenario: Listing is confined to the store's connection
- **WHEN** certificates are listed on an account carrying more than one connection
- **THEN** only certificates belonging to the store's own connection are returned

### Requirement: v3 errors and retries follow the established outcome semantics

REST operations SHALL map v3 HTTP outcomes onto the module's established error semantics: transport failures, 5xx responses, and rate-limit (429) responses are retryable per the existing retry policy for idempotent operations, except address verification, which is sent once without retry; other 4xx responses are terminal; an unauthorized response on a Bearer-authenticated call SHALL invalidate the cached token and retry once with a fresh token. Every failure SHALL be logged through the store-gated logger with credentials and tokens redacted, and advanced logging SHALL record request and response bodies at debug level.

#### Scenario: Rate-limited idempotent call retries
- **WHEN** a lookup receives a 429 response
- **THEN** the call is retried per the retry policy before reporting failure

#### Scenario: Revoked token retries once
- **WHEN** an operation authenticated with a cached Bearer token receives 401
- **THEN** the token cache for that scope is invalidated, a fresh token is exchanged, and the call is retried exactly once

#### Scenario: Terminal client error does not retry
- **WHEN** an operation receives a 422 validation error
- **THEN** the call is not retried and the response detail is logged

#### Scenario: Address verification is not retried
- **WHEN** a verify-address request receives a 503 response
- **THEN** it is not retried, verification returns false, and the lookup proceeds with the address as entered

### Requirement: The outcome of a v3 call is the server's final response

Every v3 REST request the module sends SHALL have its outcome — status, headers and body — taken from the server's final response. This covers every tax operation, the admin credential test, and the exchange of V1 credentials for a short-lived token. An interim `1xx` response SHALL NOT be reported as the outcome of a call, and its headers SHALL NOT be reported as the final response's headers. This SHALL hold regardless of the size of the request body, the HTTP version negotiated, or the version of the server's HTTP library.

v3 requests SHALL NOT ask the server for an interim `100 Continue` response before sending their body: the body is sent with the request. The SOAP transport is not covered by this requirement.

#### Scenario: Large cart lookup on an HTTP/1.1 host succeeds
- **WHEN** a tax lookup for a cart whose request body exceeds 1,024 bytes is sent from a host whose HTTP library talks HTTP/1.1 to TaxCloud and would ordinarily ask for `100 Continue` on bodies that size
- **THEN** the request carries no `100-continue` expectation, TaxCloud's successful response is read as a success, and the per-line tax it returns is applied to the quote instead of falling back to Magento's rates or to no tax

#### Scenario: Interim response before the final status is discarded
- **WHEN** the server or an intermediary sends one or more interim `1xx` responses (such as `100 Continue` or `103 Early Hints`) before the final `200` response
- **THEN** the call's status is `200`, its headers are those of the `200` response only, and its body is processed as a success

#### Scenario: Interim response before an error is discarded
- **WHEN** an interim `100 Continue` precedes a final `422` validation error
- **THEN** the call is reported as a `422` with the error detail from the body, follows the established terminal-error semantics, and is logged as such — never as `HTTP 100`

#### Scenario: Credential exchange with a large or slow-path request
- **WHEN** V1 credentials are exchanged for a Bearer token and the server sends an interim response before the final one
- **THEN** the exchange succeeds or fails based on the final response's status alone

#### Scenario: Small requests are unaffected
- **WHEN** a v3 request is small enough that no interim response is ever involved
- **THEN** its status, headers and body are reported exactly as before

### Requirement: REST operations are store-scoped

Every REST operation SHALL resolve its connection identifier, credentials, auth mode, endpoint, TICs, cache entries, fallback setting, and logging gate against the store of the entity being processed (quote, order, credit memo) or the explicit store argument — never the ambient store — matching the module-wide store-scoping policy.

#### Scenario: Entity store wins over ambient store
- **WHEN** an order belonging to store B is captured while the ambient store is A, and stores A and B have different TaxCloud connections
- **THEN** the v3 order is created on store B's connection with store B's credentials

### Requirement: Credit memo refunds execute over the v3 refunds endpoint for the refunded lines only

For a REST-selected store, refunding from a credit memo SHALL submit a v3 refund against the captured order, expressing refunded product lines and shipping as item references with quantities (fractional where the refunded amount is not a whole multiple of the unit price). The submission SHALL carry at most one entry per item reference: credit memo rows sharing an item reference (a composite product's parent and child rows both carry the child's SKU) SHALL be combined into a single entry whose quantity preserves the total refunded amount against the filed order line, and rows for which nothing was charged SHALL be omitted. Prices SHALL NOT be sent; the v3 API derives amounts from the filed order. The SOAP path's special cases SHALL be preserved (see the `credit-memo-returns` capability): adjustment-only credit memos send no refund, tax-only refunds fully refund the order and re-create it as exempt, a fee-only trailing memo refunds the fee line alone, and credit memos with nothing meaningful to refund succeed without an API call.

#### Scenario: Item and shipping refund
- **WHEN** a credit memo refunds specific items and shipping on a REST-selected store
- **THEN** the v3 refund carries each refunded item and the shipping line by item reference and refunded quantity, and reports success on a created refund

#### Scenario: Composite product rows are combined
- **WHEN** a credit memo for a configurable (or bundle) product carries both the parent row (priced) and its child row (zero-priced), both under the child's SKU
- **THEN** the v3 refund carries a single entry for that SKU whose quantity matches the parent row's refunded quantity — never a duplicate entry and never a doubled quantity

#### Scenario: Adjustment-only refund sends nothing
- **WHEN** a credit memo contains only an adjustment amount (no items, no shipping, no fee, not tax-only)
- **THEN** no v3 refund is submitted, no empty item list is sent, and the operation reports success

#### Scenario: Tax-only refund re-creates the order as exempt
- **WHEN** a credit memo refunds only the order's tax amount
- **THEN** the order is fully refunded in TaxCloud and re-created as a completed exempt v3 order (distinct order identifier), so nexus tracking is preserved without tax liability

#### Scenario: Refunds are not blindly retried
- **WHEN** a v3 refund request fails in a way that may have reached TaxCloud (e.g. timeout after send)
- **THEN** the request is not retried, so the refund cannot be booked twice
