# Changelog

All notable changes to the TaxCloud Magento 2 extension are documented here.

## Unreleased

### Fixed

- **An order placed before TaxCloud went live could be reported when it was invoiced or shipped afterwards.**
  - With **Capture in TaxCloud** set to *On payment* or *On shipment*, an order placed while TaxCloud was off for its store view was captured when it was invoiced or shipped after TaxCloud was turned on. On V3 REST that filed a sale TaxCloud never priced, with Magento's tax. Not observed on live stores.
  - Every order placed with TaxCloud on has carried a processing outcome since 1.6.0, so an order without one placed after outcome recording began was placed with TaxCloud off. Such an order is now never captured or refunded in TaxCloud. The log reads `placed before TaxCloud was turned on for its store view`.
  - A new data patch records when outcome recording began (`tax/taxcloud_internal/outcomes_recorded_since`, default scope, not an admin setting). On an installation that has reported orders before, it is the time of the upgrade: older orders without an outcome may have been placed with TaxCloud on before 1.6.0, and still follow the store view's **Report orders to TaxCloud** as before. On an installation that never reported an order, it is the epoch: no existing order is reported.
  - Orders with a stored outcome are unchanged.
  - Unit tests for the reporting policy (before, at and after the cut-off, no cut-off, the never-reported cut-off, outcome over cut-off), the capture observer on the payment and shipment triggers, the refund observer, and the data patch. The legacy-order integration test now backdates its orders before the cut-off.

- **Order lines recorded a tax percent worked out from the rounded tax instead of TaxCloud's rate (V3 REST).**
  - TaxCloud answers each line with its tax and its combined rate. The extension kept only the tax and recorded the line's **Tax Percent** as tax ÷ row total, so a 7% line could show 6.998% and a 7.25% line 7.247%. A discounted line showed less still, 6.3% for a 7% line with 10% off, because the row total is the price before the discount. Merchants syncing orders into an ERP got many near-duplicate rates.
  - On V3 REST, quote and order items now record TaxCloud's rate, to four decimals of a percent, and shipping's tax details record TaxCloud's shipping rate. The order filed with TaxCloud carries the same rate on each item line.
  - The percent is still worked out from the amount when there is no TaxCloud rate: on V1 SOAP, when Magento's fallback rates priced the cart, for a cached answer saved by an earlier version, and for a dynamic bundle whose items are taxed at different rates. A bundle whose items share one rate records it.
  - The shipping line of the order filed with TaxCloud still carries a rate worked out from the amount: Magento keeps no tax percent for an order's shipping.
  - Tax amounts are unchanged. Orders already placed keep the percent they were recorded with.

- **Address verification could be requested for a non-US address on the V1 SOAP lookup event.**
  - TaxCloud verifies US addresses only. The V3 REST lookup already skipped any other country, but the V1 SOAP `taxcloud_lookup_before` event sent whatever destination it carried for verification.
  - The extension's own checkout never reached this with a non-US address. Third-party code dispatching the event could, and each such call was a verification that could never succeed.
  - A destination is now skipped when its `Country` is not the US, or when the quote address in the event context is outside the US, on both APIs. The log records `Non-US destination, skipping address verification` at debug level.
  - A destination of unknown country is still verified, as before. Verification of US addresses is unchanged.

## 1.6.3

A bugfix release. Run `bin/magento setup:upgrade` after updating, and in production mode `bin/magento setup:di:compile` as well. `setup:upgrade` adds one column to the orders table.

### Fixed

- **A credit memo with only an Adjustment Refund returned tax in TaxCloud that Magento never refunded.**
  - Magento refunds no tax on an **Adjustment Refund**: it changes only the credit memo's total. A credit memo with no item quantities, no shipping and only an adjustment therefore refunds $0 of tax in Magento.
  - The extension still spread the adjustment over the order's remaining lines and reported part of each line as returned, so TaxCloud gave back tax the store had kept. Every further adjustment-only credit memo on the same order did it again, and an adjustment as large as what remained on the order was reported as a return of the whole order.
  - Such a credit memo now sends nothing to TaxCloud, on both V1 SOAP and V3 REST, and the log says `nothing to report to TaxCloud` with the reason instead of `recorded in TaxCloud`.
  - A credit memo refunding items or shipping as well as an adjustment reports the items and shipping only, as before.
  - Refunding only the tax is unchanged: a credit memo with no items or shipping whose total equals the order's tax still returns the order and files it again as exempt.

  Returns filed by earlier versions are not corrected by updating.

- **A credit memo refunding only the Colorado Retail Delivery Fee left the fee filed in TaxCloud.** When every item of an order had been refunded without the fee, the fee came back to the customer on a further credit memo with no items, but nothing was reported to TaxCloud for it. That credit memo now reverses the fee line alone, on both APIs.

- **An address TaxCloud could not verify was sent for verification again on every checkout step.**
  - With **Verify Address** on, the extension asks TaxCloud to standardise the shipping address before each tax lookup. Checkout recalculates totals several times — on each shipping estimate, when a shipping method is picked, and when the order is placed — and each time the address was verified again.
  - Only successful answers were kept. An address TaxCloud could not verify was sent again every time, on V1 SOAP and V3 REST alike, even when the tax itself came from the cache. A failed call was also retried once, so a TaxCloud outage doubled every attempt.
  - Merchants saw this as many VerifyAddress errors in the TaxCloud log for one order, and as more address verifications than tax lookups in TaxCloud's usage figures.
  - Every verification answer is now remembered for the rest of the page load, even with **Cache Lifetime** set to 0 or the TaxCloud cache disabled.
  - When TaxCloud answers that an address cannot be verified, that answer is also cached for one hour, or for the Cache Lifetime if shorter. A corrected address is verified straight away.
  - When TaxCloud cannot be reached or rejects the credentials, the address is tried again on the next page load, not on the next checkout step.
  - Address verification calls are no longer retried. Tax is still calculated with the address as entered, as before.
  - On V3 REST, cached verifications are now kept per store and per TaxCloud account, as on V1 SOAP.

  Cached address verifications from before this release are not reused: each address is verified once more after updating. No cache needs flushing.

- **TaxCloud could report a different tax for an order than the tax Magento charged.**
  - On **V1 SOAP**, reporting an order names only its cart, and TaxCloud reports the last calculation it received for that cart. Checkout calculates one cart many times and reuses a cached answer for a repeat, so the last calculation TaxCloud received could be one the order was no longer charged.
  - In the field this was a cart-page estimate at the five-digit ZIP, sent when the shopper picked a shipping method, after the full address had been calculated at its verified ZIP+4. The order was charged the ZIP+4 tax and TaxCloud reported the ZIP tax: $6.75 charged and $3.58 reported on one order. An address that failed verification could do the same.
  - A cached answer is now used only while it is the last calculation TaxCloud received for the cart. Otherwise the cart is calculated again, so what TaxCloud reports is what the customer paid. This costs at most one extra calculation, only when a cart goes back to an address it was already calculated for. If that calculation fails, the cached answer is still charged and the log says so.
  - On **V3 REST**, the order was reported with the address as the customer typed it, while its tax had been calculated for the verified address. A five-digit ZIP that crosses a city or district boundary could be reported somewhere other than where it was taxed.
  - The order now keeps the address its tax was calculated for, verification included, and is reported with it. This applies to V3 capture and to re-filing an order as exempt after a tax-only refund on both APIs. An order without that record has its address verified when it is reported.

  Orders already reported are not corrected by updating.

- **Two cart lines carrying the same internal label could share one line's tax.**
  - Magento labels each cart line while pricing it and works out tax per label. A line copied from another keeps the original's label: Magento copies lines when it merges a guest cart into a customer's saved cart, and some extensions do too. A line added part-way through pricing could also be given a label another line already had.
  - Two lines with one label were priced as one. TaxCloud was asked about only one of them, and the other kept whatever tax it already carried.
  - Every line now gets a label of its own before it is priced, so each one gets its own tax, on both V1 SOAP and V3 REST. When two lines arrived sharing a label, the log names them.

- **The log line for a credit memo not reported to TaxCloud named no credit memo.** It read "Skipping returnOrder for creditmemo" followed by a blank, because the credit memo has no number yet at that point. It now names the order.

- **On V3 REST, every tax lookup for a Colorado cart carrying the Retail Delivery Fee logged a warning about an unknown line.** TaxCloud returns the fee line in its answer, and nothing was matched to it. No amount was affected. The fee line is now skipped without a warning, as on V1 SOAP.

### Added

- **Line tax checks in the log.** Each time a cart is priced, one line at Basic logging lists every product's price, quantity and tax, the shipping tax, and where the figures came from: a live TaxCloud answer, the cached answer, Magento's fallback rates, or no lookup.
- **Tax no rate explains is logged as critical.** A line taxed above 16% of its price after discount is logged with its effective rate, the source of the tax and every line of the cart. When an order is placed, an order whose tax is not its lines' tax plus shipping tax is logged too. Both only report: no amount is changed.
- **A cart line left out of the tax calculation is logged as a warning**, naming the line.
- **The order diagnostics file shows how the order's tax adds up:** each line's effective rate, lines above 16%, whether the lines and shipping match the order's tax, and any tax rates Magento's own tax rules recorded on the order. The summary flags each of these.

These checks are there to find the cause of orders reported with one or two lines taxed two or three times over. They do not change the tax on orders already placed.

### Changed

- **The adjustment distributor is removed.** `Taxcloud\Magento2\Model\RefundDistributor` is deleted and `Taxcloud\Magento2\Model\Gateway\RequestBuilder`'s constructor no longer takes it. Stores in production mode must run `bin/magento setup:di:compile` after updating; custom code constructing `RequestBuilder` directly needs the argument removed.

- **`ResultCache::getAddress()` and `saveAddress()` are replaced** by `getVerification()`, `saveVerification()` and `saveVerificationFailure()`, and **`CacheKeyBuilder::forAddress()`** by `forVerification()`. Only custom code that calls these methods directly needs updating.
- **The `taxcloud_verify_address_before` and `taxcloud_rest_verify_address_before` observers no longer affect which cached answer is used.** An answer is remembered under the address as the extension built it, so an observer that changes the request no longer causes every verification to miss the cache.
- **New `sales_order.taxcloud_tax_destination` column** holding the address an order's tax was calculated for. Added by `bin/magento setup:upgrade`.
- **`RestRequestBuilder::buildOrderPayload()` takes an optional fifth argument**, the destination to report. Existing callers are unaffected.

### Tests

- Unit tests for credit memos with only an adjustment, with items and an Adjustment Refund or Adjustment Fee, with shipping and an adjustment, with a zero-priced item and an adjustment, and with only the Colorado Retail Delivery Fee, on V1 SOAP and V3 REST, plus the refund log line for a credit memo with nothing to report.
- Integration tests placing real orders and issuing real credit memos: an adjustment-only credit memo sends nothing and logs `nothing to report to TaxCloud`, and an item refunded next to an adjustment comes back alone at its refunded quantity, on V1 SOAP and on V3 REST; a credit memo refunding only the Colorado Retail Delivery Fee returns the fee line alone.
- The long-SKU integration test now checks that an adjustment-only credit memo sends nothing on either API.

- Unit tests for the remembered answers: successes, definitive and passing failures, the one-hour cap, Cache Lifetime 0, per-store keys, case and spacing, and the in-memory limit.
- Unit tests on both V1 SOAP and V3 REST that a failed address is sent once, is not retried, and that each kind of failure is classified correctly.
- An integration test that prices one cart three times with an address TaxCloud cannot verify, on V1 SOAP and V3 REST, checking one verification call and that every lookup carries the address as entered.

- Unit tests for using a cached answer only while it is the cart's last calculation, keeping the cached answer when the new calculation fails, recording the calculated address on the cart and the order, and reporting an order at that address or its verified address, on V1 SOAP and V3 REST.
- An integration test that runs the checkout sequence behind the field case on V1 SOAP (full address, cart-page estimate, full address again from the cache, order placed) and checks that the calculation TaxCloud reports is the one charged; and one that places a V3 REST order and checks it is reported at the address its cart was calculated for.

- Unit tests for the label check (a shared label, a missing label, a configurable product's child, labels already unique), the line left without tax, the 16% check (including one-cent rounding on cheap lines and tax on a free line), the per-pricing summary and its source on V1 SOAP, V3 REST and the Magento fallback.
- Unit tests for the order placement check (lines that add up, a mismatch, TaxCloud off for the order's store, Fixed Product Tax, dynamic bundles counted once) and for the diagnostics file's new order checks and summary.
- An integration test that copies a priced cart line the way Magento does, keeping its label, and checks that both lines get their own tax, that the lines and shipping add up to the cart's and the order's tax, and that the shared label is logged.

## 1.6.2

A bugfix release for orders charged tax on shipping but not on their products. Run `bin/magento setup:upgrade` after updating. There is no database change and no cache needs flushing.

### Fixed

- **An order could be charged tax on shipping only, although TaxCloud had calculated tax on the products.**
  - The extension reuses a recent TaxCloud answer for an identical cart instead of asking again (see **Cache Lifetime**).
  - The saved answer listed product tax under Magento's internal labels for cart lines. Those labels count up through a page request and are not part of what TaxCloud is asked, so the same cart can carry different labels from one pricing to the next.
  - When they differed, the extension found no tax for the products in the saved answer and charged 0 on them. Shipping tax is not stored per line, so it was still charged.
  - This happened when one page request priced the same cart twice through two separately loaded copies. Magento does this itself when a shopper with a guest cart logs in to an account that already has a cart, and other extensions can do it too. A cart with one product got tax on shipping only. A cart with several products could get a line's tax from another line, or none.
  - The TaxCloud log showed only `Using Cache` for the affected pricing, and TaxCloud's own record of the cart showed the correct tax.
  - A saved answer is now stored by line position and applied to whichever labels the current request uses, on both V1 SOAP and V3 REST.
  - Answers saved before updating are ignored and looked up again, so the first lookup after updating is already correct.

  Orders placed before this release keep the tax they were charged, and are not corrected by updating.

### Changed

- **`ResultCache::getLookup()` and `ResultCache::saveLookup()` take the request's line-to-item map** as a new argument before the store. Only custom code that calls these two methods directly needs updating.
- **When downgrading to 1.6.1 or older, flush the TaxCloud cache** (`bin/magento cache:clean taxcloud`). Older versions cannot read answers saved by this one.

### Tests

- Unit tests for the saved answer: the same labels, different labels, several lines, a line with no amount, and answers saved in the old form.
- Unit tests for a reused answer under different labels on both V1 SOAP and V3 REST.
- An integration test that prices a real cart through two loaded copies in one process, the way Magento does when carts are merged at login, and places the order, checking both carry product and shipping tax.

## 1.6.1

A bugfix release for products whose SKU is longer than 50 characters, such as bundles with **Dynamic SKU**. Run `bin/magento setup:upgrade` after updating. There is no database change, and nothing changes for SKUs of 50 characters or fewer.

### Fixed

- **A cart holding a product with a SKU over 50 characters got no TaxCloud tax.**
  - TaxCloud accepts item IDs of at most 50 characters and rejects the whole request when one line exceeds it. v1 answers "ItemID execeeds 50 characters", and v3 answers HTTP 422.
  - Magento builds such SKUs on its own: a bundle with Dynamic SKU appends every selected item's SKU to its own, and custom options append theirs.
  - The extension sent the SKU unchanged, so the lookup failed. The cart then fell back to Magento's rates or carried no tax, and the order could not be captured or refunded in TaxCloud.
  - A SKU over 50 characters is now sent as its first 39 characters, `~`, and a 10-character code computed from the full SKU, for example `planner_bundle-clos-it-217000-850573-85~601f5fa994`.
  - The ID is derived from the SKU alone, so the lookup, the capture, and every return, refund and cancellation name the line identically without storing anything.
  - Two configurations that share a long prefix still get different IDs.
  - SKUs of 50 characters or fewer are sent exactly as before, so orders placed earlier keep matching what TaxCloud recorded.
- **An adjustment-only refund of a dynamic-price bundle named the bundle instead of its items.** A credit memo with only an adjustment refund spreads the amount over the order's remaining lines. For a dynamic-price bundle it used the bundle line, which no other TaxCloud request for the order names. It now uses the bundle's items, like the lookup, the capture and every other refund.
- **Test coverage.**
  - Unit tests for the item-ID rule: limits, a pinned format, distinct prefixes, characters outside the Basic Multilingual Plane, and SKUs past Magento's 255-character column.
  - Unit tests for each of the five request builders that name product lines, and for the bundle distribution.
  - An integration test placing real Dynamic SKU bundle orders and checking that the lookup, v3 order, returns, refunds and adjustment distribution agree.

## 1.6.0

This release adds order processing rules: decide, order by order, whether
TaxCloud calculates and reports an order, only calculates it, or stays out of
it entirely — for marketplace imports, wholesale invoiced elsewhere, or any
split by store view, customer group, payment method, shipping method or order
number prefix. It also includes the fixes from 1.5.1 and 1.5.2.

Run `bin/magento setup:upgrade` after updating — this release adds a database
table and three order columns. In production mode also run
`bin/magento setup:di:compile` and `bin/magento setup:static-content:deploy`:
the rules screen brings its own admin script and styles. Nothing changes until
you create a rule.

### Added

- **Order processing rules** (*Stores → Taxes → TaxCloud Order Rules*). An
  ordered list of rules, reordered by drag; the first active match decides.
  Each rule filters on store views, customer groups, payment methods, shipping
  methods and order number prefixes (empty = any; several values in one filter
  = any of them; several filters = all of them) and has one action:
  **Report to TaxCloud**, **Calculate only** (TaxCloud calculates, the sale is
  never captured, refunded or cancelled) or **Skip TaxCloud** (Magento's own
  tax rules calculate the order as if TaxCloud were off; no TaxCloud call of any
  kind — no lookup, address verification, exemption certificate, Colorado
  Retail Delivery Fee or Canadian tax). Skip is decided at checkout and cannot
  filter on the order number. Guarded by its own ACL resource,
  `Taxcloud_Magento2::order_rules`.
- **Each order records its outcome** (`taxcloud_outcome`,
  `taxcloud_outcome_rule_id`, `taxcloud_outcome_rule_name` on `sales_order`),
  decided once at placement. Capture, refund and cancellation act on the
  stored outcome, so editing rules never changes an order already placed.
  Orders placed before this release carry no outcome and keep following their
  store view's setting.
- **An order history comment** (not visible to the customer) when a rule keeps
  an order from TaxCloud, naming the rule and the values it matched.
- **Diagnostics** list the rules in order and, for an order, its outcome and
  deciding rule; a skipped order's tax source reads `order_rule_skip`.
- **Test coverage.** Unit tests for rule storage and validation, matching,
  the checkout skip on every TaxCloud touchpoint, outcome recording, the
  comment, the reporting gates and the DI wiring; integration tests for
  outcome recording, native tax on a skipped quote with no TaxCloud call, a
  Report rule on a non-reporting store, rule edits after placement, and orders
  without an outcome; e2e specs for the rules screen (create, validate, drag
  reorder, edit, delete) and a storefront checkout skipped by payment method.

### Changed

- **"Only do tax calculations without further TaxCloud integration" is now
  "Report orders to TaxCloud"** (Yes/No), the outcome for orders no rule
  matches. It keeps the `tax/taxcloud_settings/calculations_only` path and its
  stored values, shown inverted (`0` = Yes, `1` = No), so no value needs
  migrating and deploy scripts keep working.
- **Capture in TaxCloud is always shown** while TaxCloud is enabled, including
  in store views that do not report by default — a Report rule can still send
  their orders.

## 1.5.2

Run `bin/magento setup:upgrade` after updating.

### Fixed

- **Exempt customers were charged tax when a tax lookup failed.** When the
  TaxCloud lookup for a customer's cart failed — TaxCloud unreachable, a
  timeout, or an error response — and **Fallback to Magento Tax Rates** was on,
  the cart was taxed at Magento's own rates even though the customer's
  exemption certificate covered the order. Magento's rate tables know nothing
  about TaxCloud certificates. A failed lookup for a cart with an applied
  certificate now charges no tax, whatever the fallback setting, on both V1
  SOAP and V3 REST, and logs a warning naming the certificate. Carts without a
  certificate fall back as before.
- **Taxed orders could show an exemption record.** The TaxCloud Exemption block
  was written onto an order whenever the customer held a certificate covering
  the destination, whether or not the order was actually untaxed. A lookup that
  fell back to Magento's rates, or a certificate attached after the cart was
  last priced, left an order carrying both tax and the record. The record is
  now only written onto an order with no tax; otherwise a warning names the
  order and the certificate.

  Orders placed before this release that were taxed despite a certificate are
  not corrected by updating.

## 1.5.1

Run `bin/magento setup:upgrade` after updating. In production mode also run
`bin/magento setup:di:compile`: the v3 REST transport now uses its own HTTP
client class.

### Fixed

- **Successful V3 REST calls were read as failures on some servers, so larger
  carts silently fell back to Magento's tax rates.** On servers with an older
  libcurl that talks HTTP/1.1 to TaxCloud (for example libcurl 7.61, as shipped
  with RHEL, AlmaLinux and Rocky Linux 8), every request over 1 KB asked
  TaxCloud to confirm with `100 Continue` before sending its body. Magento's
  HTTP client then reported that interim `100` as the outcome. A request that
  size is a cart of roughly nine lines or more. TaxCloud priced the cart and
  recorded the Lookup, but the extension logged
  `Error encountered during lookupTaxes: HTTP 100`. It then charged Magento's
  own rates (with fallback on) or no tax (with fallback off). Under Magento's
  rates, shipping is untaxed even where it is taxable. Large order captures,
  refunds and exemption-certificate calls could be misreported the same way.
  V3 requests no longer ask for the confirmation, and any interim response is
  now ignored in favor of the final one. The V1 SOAP API was not affected.

  Orders placed before this release from a lookup that logged `HTTP 100`
  carry Magento-rate tax (or none) rather than TaxCloud's, and are not
  corrected by updating.

## 1.5.0

This release adds Canadian tax calculation over V3 REST, lets nominated
customer groups manage their own exemption certificates from My Account, adds
a one-click diagnostics bundle for support tickets, and shows an estimated tax
on the cart page as soon as the shopper fills in *Estimate Shipping and Tax*.
Every TaxCloud log line now carries a correlation id, so one order's lines can
be found with a single search.

Run `bin/magento setup:upgrade` after updating. In production mode also run
`bin/magento setup:di:compile` — this release adds a console command, plugins
and dependency-injection configuration. Canadian tax and customer certificate
self-service are off until you enable them. The cart-page estimate is always
on, and cached V3 lookups miss once after upgrading and repopulate.

### Added

- **Estimated tax on the cart page.** Filling in the cart page's *Estimate
  Shipping and Tax* box (country, state, ZIP — no street or city) now shows a
  ZIP-level tax estimate instead of no tax, on both SOAP and V3 REST and for
  Canadian addresses on Canada-enabled stores. The lookup is sent with the
  placeholder `ESTIMATE` in the missing street and/or city (TaxCloud prices by
  state and ZIP), skips address verification, and is marked in the log. Always
  on. Orders are still filed only against the real checkout address. In ZIPs
  crossing a jurisdiction boundary the estimate can differ from the checkout
  tax.
- **Test coverage for cart-page estimates.** Unit tests for the estimate
  gate, placeholder and verification skip on both transports; integration tests
  pricing an estimator address through the real collector on SOAP, REST and a
  Canada-enabled store (and replacing it with the full address); and an e2e
  spec filling the cart's *Estimate Shipping and Tax* box, run in both the SOAP
  and REST passes.
- **Customers in trusted groups can manage their own exemption certificates.**
  Two new store-scoped settings, **Let Customers Manage Certificates** (default
  `No`) and **Customer Groups That Can Manage Certificates** (default none),
  let nominated customer groups add certificates from My Account, choose which
  one is in use, and refresh them from TaxCloud. Adding requires the customer
  to attest the claim; a new certificate is put in use when none is. Every
  customer change is logged as the customer's. The TaxCloud Customer ID stays
  admin-only. All customers now see which certificate is in use.
- **Test coverage for certificate self-service.** Unit tests throughout;
  integration tests driving the storefront controllers over a recorded v3
  transport (per-store nomination, create / switch / delete, stale
  attachments, the repository guard); and an e2e `self-service-on` pass in
  which a seeded Wholesale customer adds a certificate, checks out exempt,
  switches it off and on, removes it and is taxed again.
- **Canadian tax (opt-in, V3 REST only).** A new **Calculate Canadian Tax**
  setting (default `No`, store-scoped) prices orders shipped to Canada — GST,
  HST, PST and QST — and files, refunds and cancels them in TaxCloud like US
  orders. Canada must also be enabled on the TaxCloud account by TaxCloud
  support. A **Check Canada Access** button runs a sample Canadian lookup and
  reports whether the account has Canada, does not, or could not be checked;
  the same check runs when the tax configuration is saved with the setting on,
  and in the diagnostics bundle's live probe. Canadian postal codes are
  validated and normalized, address verification is skipped for Canadian
  addresses, and exemption certificates never apply to them. A failed Canadian
  lookup logs a hint to confirm Canada access with TaxCloud support.
- **Test coverage for Canadian tax.** Unit tests throughout, integration tests
  driving a Canadian cart, order, refund and cancellation over a recorded v3
  transport (new `installRestMock()` harness) plus the config-save access
  check, and an e2e `canada-on` pass that checks out a guest to Toronto and
  confirms account access from the admin.
- **Diagnostics bundle.** A **Download Diagnostics** button in *Stores →
  Configuration → Sales → Tax → TaxCloud Settings* and a **TaxCloud
  Diagnostics** button on the admin order view create a single ZIP to attach to
  a support ticket: a summary report that flags blockers and anomalies, TaxCloud
  settings at every scope with where each value comes from and whether it is
  locked in `app/etc/env.php` or `app/etc/config.php`, Magento's native tax
  configuration, installed modules, environment, cron and indexer state, the
  tax collector verdict, a live read-only API probe (DNS and TLS measured
  separately from the API result), and the TaxCloud log with TaxCloud-related
  lines from `system.log` and `exception.log`. The order button narrows the
  bundle to that order: totals, items with the TIC used and where it came from,
  addresses, RDF state, documents, and only that order's log lines. A dialog
  sets customer-detail masking, the log window and whether to run the probe
  before anything is generated. Credentials are never included under any
  option — each is replaced by a fingerprint (set, length, last four
  characters, hash prefix, whitespace flags). Access is a new ACL resource,
  **TaxCloud Diagnostics Export**; every export is audited. Also available as
  `bin/magento taxcloud:diagnostics:export [--order=] [--redact] [--output=]`.
  The summary also lists each distinct warning and error found in the included
  logs (count, first and last seen), when TaxCloud last looked up tax, captured
  and refunded, flags a TaxCloud log that has gone silent, and blocks on a
  pending `bin/magento setup:upgrade`.
- **Log correlation.** TaxCloud log lines written during a tax lookup, address
  verification, capture, refund or cancellation now end with a JSON context
  carrying a per-operation `correlation_id`, the `operation`, and the
  `quote_id` / `order_increment_id` when known, so every line for one order can
  be found with a single search.
- **Capture and refund outcomes in Basic logging.** Each capture now ends with
  `Order … captured in TaxCloud` or `Order … was NOT captured in TaxCloud`, and
  each refund with `Refund for order … recorded in TaxCloud` or `… was NOT
  recorded`, so the outcome is visible without Advanced logging.
- **Request identity on every log line.** Each TaxCloud log record ends with
  `{"request":"…","pid":…}` identifying the request, command or background job
  that wrote it, so lines from concurrent requests can be told apart. `pid` is
  omitted on hosts that disable `getmypid()`.

### Changed

- **Deleting the certificate in use from the admin also stops it applying**,
  instead of being refused until it was detached.
- **V3 addresses state their country.** Every origin and destination sent over
  V3 REST (carts, orders, address verification) now carries `countryCode`
  (`US` or `CA`). Cached V3 lookups miss once after upgrading and repopulate.

### Fixed

- **The attached certificate could be set around certificate management.** It
  is a customer attribute, so the customer REST/GraphQL APIs accepted it in
  `custom_attributes`, and the admin customer form carried it for
  administrators without the certificate permission. A repository guard now
  keeps the stored value unless the change comes through certificate
  management, and logs the refusal.
- **Removing the certificate in use from My Account left it attached.** The
  customer was correctly taxed, but the next certificate created for them was
  not put in use. Deletion now clears the attachment, and an attachment to a
  certificate that no longer exists no longer blocks a new one.
- **A repeat capture over V1 SOAP is recognized as the duplicate it is.** Only
  one of TaxCloud's two refusals ("already been marked as authorized") counted
  as benign; the other ("already been captured") was reported as a failed
  capture. The order was then never flagged as captured, so a later
  cancellation skipped its reversal — and the error surfaced in the log for a
  sale TaxCloud already held. Both wordings now count, as they already did on
  V3 REST.

- V1 SOAP log records were multi-line (`print_r` dumps, raw headers and XML),
  so the correlation labels sat on each record's last line where a search for
  the order number missed them. SOAP parameters and responses are now logged as
  single-line JSON, wire traces on one line, and SOAP operations are labelled
  `(v1 SOAP)` as REST ones are labelled `(v3 REST)`.
- The refund log line named the credit memo, which has no number yet at that
  point, and read `for creditmemo ` with nothing after it. It now names the
  order.

## 1.4.0

This release makes TaxCloud's v3 REST API a fully supported transport alongside
V1 SOAP, adds exemption certificate management, Colorado Retail Delivery Fee
collection and TIC search to the admin, and reports when another tax module has
taken over calculation. It includes every fix listed under 1.3.1 below.

Run `bin/magento setup:upgrade` after updating: existing installs are pinned to
their current API and exemption certificate data is migrated. In production
mode also run `bin/magento setup:di:compile` — this release adds
dependency-injection preferences and removes classes.

**This release contains a breaking change**: the `taxcloud_cert` customer
attribute is removed and its values migrated. Existing exemptions keep working
with nothing to re-enter, but anything reading that attribute directly needs
updating — see *Changed*, below.

### Added

- **Full support for TaxCloud's v3 REST API.** A new store-scoped **API Type**
  setting (*Stores → Configuration → Sales → Tax → TaxCloud Settings*) chooses
  between **V1 SOAP (legacy)** and **V3 REST**, with the matching credential
  fields for each (the V3 API Key is stored encrypted). Every TaxCloud
  operation — tax calculation, order capture, refunds, cancellations, address
  verification and exemption certificates — runs over whichever API the store
  selects. Fresh installs default to V3 REST; installs upgrading with saved V1
  credentials are pinned to V1 SOAP, so nothing changes until an admin
  switches. A **Test Connection** button verifies the credentials as entered,
  for either API, before saving.
- **Automatic V1 → V3 credential migration.** At `setup:upgrade`, every scope
  with its own V1 credentials is validated against TaxCloud and its V3
  Connection ID filled in automatically. Until a V3 API Key is saved, REST
  calls for migrated scopes authenticate with short-lived tokens exchanged
  from the V1 credentials — so migrated merchants get a working REST
  connection with no portal action. If validation fails, the upgrade stops
  naming the scope to fix; set `TAXCLOUD_SKIP_CREDENTIAL_MIGRATION=1` to defer
  and run `bin/magento taxcloud:migrate-credentials` later.
- **TIC search.** Every field that takes a Taxability Information Code — the
  product TIC, the category TIC, the Default TIC and the Shipping TIC — now
  offers autocomplete: type what you sell and pick from matching codes, each
  shown with its description. A code already saved is displayed with its
  meaning. The fields stay free-text: a code TaxCloud doesn't recognise is
  kept exactly as entered, and saving is never blocked.
- **Exemption certificate management.** Exempt customers can hold multiple
  TaxCloud exemption certificates, managed without copying identifiers out of
  the TaxCloud portal by hand: a certificate panel on the customer admin page
  lists, creates, attaches and deletes certificates (including a diagnostic
  showing what a customer's TaxCloud ID actually resolves to — previously a
  mismatch meant a silently taxed customer), and customers can review and
  delete their own certificates from My Account. The certificate an
  administrator attaches to a customer applies automatically at checkout
  whenever it covers the destination state, and orders record the certificate
  that untaxed them. Off by default — enable via *Enable Exemption
  Certificates* in TaxCloud Settings. Works identically on both APIs.
- **Colorado Retail Delivery Fee collection.** A new store-scoped "Colorado"
  settings group (off by default) collects Colorado's flat per-order fee on
  motor-vehicle deliveries of taxable goods: the module decides eligibility
  (Colorado destination, taxable tangible item, merchant-mapped shipping
  method), charges the configured amount (default $0.31) as its own
  "Colorado Retail Delivery Fee" total line — never folded into tax — and
  sends it as a discrete zero-rated TIC 11098 line in the same lookup and
  capture payloads on both transports, so TaxCloud files it on the CO RDF
  return. TaxCloud does not price or validate the fee (verified on both APIs
  and confirmed by TaxCloud support), so the amount is config-owned and
  server-side validated to $0.00–$2.00, and the Default/Shipping TIC fields
  now reject the RDF TIC, whose lines TaxCloud silently zero-rates. The fee
  persists quote → order → invoice → credit memo, is refunded and reversed in
  TaxCloud on full returns only (driving the previously hardcoded
  `returnCoDeliveryFeeWhenNoCartItems` SOAP flag), and a lookup that falls
  back to Magento rates on a fee-carrying quote logs a reconciliation
  warning.
- **The extension now detects when another module has taken over tax
  calculation, and says so.** Magento's tax total is winner-take-all: if a
  second tax extension claims the tax collector — by preference, by its own
  `sales.xml` entry, or by an `around` plugin that skips `$proceed` — TaxCloud's
  calculation never runs. Nothing errored; the store simply under-collected tax
  and filed nothing, while the extension still showed as installed, enabled and
  connected. That state is now reported three ways: a critical admin message
  naming the module that won, a warning in the TaxCloud log when an order is
  placed on an affected store (rate limited to one per store per hour), and
  `bin/magento taxcloud:diagnose`, which reports the verdict per store and exits
  non-zero when TaxCloud is not the active collector. The admin message can be
  dismissed, and unlike Magento's own tax notifications the dismissal is scoped
  to the conflict it acknowledged — a different module taking the slot, or the
  same one reaching another store view, raises it again on its own. Stores with
  TaxCloud disabled are not evaluated, so running a different provider on one
  store view raises nothing. A clean verdict means TaxCloud's collector runs; it
  does not verify credentials or calculation.
- **Requests identify the extension.** Every call to TaxCloud carries a
  `User-Agent` naming the extension, Magento and PHP versions, so TaxCloud
  support can tell which versions produced a request without asking. It
  contains no credentials or customer data.

### Changed

- **BREAKING: the `taxcloud_cert` customer attribute has been removed.** Its
  values are migrated automatically at `setup:upgrade` to a new attribute
  supporting more than one certificate per customer, so customers exempt
  before this release stay exempt with nothing to re-enter. Integrations, data
  imports or custom code reading `taxcloud_cert` directly must be updated to
  read `taxcloud_certificate_id`.
- Composite products (bundles, configurables) are now described identically in
  every payload sent to TaxCloud — calculation, capture and refund — on both
  APIs, so a composite order can always be cleanly refunded.

### Fixed

- **Orders made only of downloads are now reported to TaxCloud.** A Magento
  order containing nothing shippable has no shipping address at all — Magento
  converts one onto the order only for a cart that ships something — and the
  module read that address without a fallback when it built a destination. On
  the V3 REST API the result was that no order payload could be built, so a
  download-only order was taxed at checkout, the customer paid, and the sale was
  never filed: it did not reach the merchant's return. The same missing
  destination also abandoned the V1 exempt re-lookup used by tax-only refunds
  and by cancellation reversal. An order's destination now falls back to its
  billing address when it has no shipping address, which is the address the sale
  was already quoted against, so capture, refunds and reversals file where the
  tax was charged. Orders that ship something are unaffected: a known delivery
  address is never displaced. Failure is still loud — an order with no usable US
  address on either side reports failure rather than filing a fabricated one,
  and the log now names which address each order was sourced to.

  Checkout behaviour is unchanged: Magento already assigns a wholly virtual
  cart's items to the billing address and a mixed cart's items — downloads
  included — to the shipping address, so digital sales were being quoted
  correctly all along. That rule is now pinned by tests rather than left
  implicit.

- **A failed order capture is no longer lost on the shipment trigger.** Capture
  was deduplicated partly by counting the order's invoices or shipments, which
  suppressed every document after the first — so a store capturing on shipment
  whose first capture failed (a transport error, an expired credential) never
  filed that order at all, and there is no background job that would have
  retried it. The `taxcloud_captured` flag is now the only dedupe: a successful
  capture still files exactly once for the whole order, and a failed one is
  retried at the order's next invoice or shipment. The invoice and shipment
  triggers now behave identically here; previously the invoice path got one
  accidental retry and the shipment path got none.
- **The sale is filed under the date of the document that triggered the
  capture** — the order, the invoice or the shipment, per the store's capture
  trigger — rather than under the clock at the moment the call was made. For a
  capture that succeeds on its first attempt these are the same instant, so
  nothing changes; it is what keeps a retried capture in the filing period its
  fulfillment belongs to instead of the period the retry happened to run in.
  Applies to both transports (v3 REST `completedDate`, V1 SOAP
  `dateAuthorized`/`dateCaptured`). The transaction date remains the order's
  placement time.

Capture remains whole-order on both APIs: an order fulfilled across several
invoices or shipments is filed once, in full, at the first one. Neither TaxCloud
API can express a partial capture.

## 1.3.1

### Fixed

- **Bundle products with dynamic pricing were taxed on a fraction of their
  value.** A bundle's selections store their quantity per bundle — one unit
  inside a qty-2 bundle is stored as 1, against a row total for 2 — and the
  tax lookup sent that stored number. A qty-2 bundle was therefore taxed as
  one, a qty-3 bundle as one of three, and the shopper was undercharged by the
  difference. Bundle lines now carry the quantity their row total was built
  from. Configurable, grouped, simple and fixed-price bundle products were
  never affected.
- **A bundle's value was reported to TaxCloud twice.** The lookup sent both the
  bundle line and each of its selections, so the transaction recorded against
  the order — and captured with it — covered more than the order was worth,
  while Magento (which excludes the bundle wrapper from its own totals by
  design) charged less. Returns and cancellations described the same order
  differently again. All three now describe a bundle the same way: by its
  selections, which are the lines that carry its price.

  Orders placed with a dynamic-price bundle before this release were charged
  and reported incorrectly and are not corrected by updating; they need
  adjusting in TaxCloud.
- **Refunds named items the order never reported.** A credit memo lists a
  composite's children alongside their parent, so refunding a configurable or a
  fixed-price bundle returned its selections as extra $0 lines — item IDs that
  were never in the original lookup. No tax rode on them, but the three payloads
  for one order each described it differently, which is the condition the bundle
  defect above hid inside. All three now name the same lines.
- A cart line at quantity zero no longer raises a division-by-zero error while
  its discount is being apportioned.

## 1.3.0

Run `bin/magento setup:upgrade` after updating: this release adds a category
attribute, an order column and a new cache type.

### Added

- **Category-level TICs.** Categories now carry their own TIC (*Catalog →
  Categories → TaxCloud*), so a merchant can tag a category once instead of
  every product in it. A product's TIC is taken from the product, then the
  nearest category above it, then the store's Default TIC. TICs inherit down
  the category tree and the most specific category wins. The attribute is
  store-view scoped, and stores that set no category TIC behave exactly as
  before.
- **Multi-store and multi-website support.** Every TaxCloud setting is now
  resolved against the store the order or cart belongs to, so store views can
  run their own TaxCloud account, or turn the extension off entirely, without
  affecting the others. Previously admin-side work (capture, refund,
  cancellation) read the default store's configuration, so a store view with
  its own credentials reported sales to the wrong TaxCloud account, and one
  enabled only at store scope collected tax from shoppers that was never
  reported at all.
- **New "Only do tax calculations without further Taxcloud integration"
  setting.** Keeps tax calculation and address verification running while
  suppressing everything that records or reverses a sale in TaxCloud. For
  merchants who push orders to another system (QuickBooks, for example) that
  is itself connected to TaxCloud, where a second push from Magento would
  report the same sale twice. Store-scoped and off by default.
- **Reliable tax reversal on order cancellation.** Canceling an unpaid order
  now reverses the sale in TaxCloud: the reversal hooks `Order::cancel`
  directly (instead of a broad order-save fallback), and the module tracks its
  own `taxcloud_captured` flag on each order, so cancellation works without
  the license-gated OrderDetails API (kept only as a fallback for orders
  captured before this release).
- **Three-mode Logging setting.** *Enable - Basic*: lifecycle events,
  decisions and errors — enough to confirm the extension works, suitable for
  day-to-day use. *Enable - Advanced*: adds full API requests/responses
  including the raw SOAP XML (credentials redacted) and per-call timing — for
  debugging, too verbose for production. *Disable*: no logs. Upgrading
  installs keep their behavior: the old *Enabled* becomes Basic.
- **Dedicated TaxCloud cache type.** API responses are cached under their own
  entry in System → Cache Management, so they can be flushed without touching
  the rest of Magento's caches. A cached rate never outlives the store's
  current day, so a rate change or a sales-tax holiday that starts at midnight
  is picked up on the day it takes effect, and setting the cache lifetime to 0
  stops the extension writing to the cache at all.
- **Configurable endpoint and log location.** The TaxCloud WSDL endpoint is
  now a store setting (point staging at a sandbox without a code change), and
  the log file path can be overridden via DI.

### Changed

- Log entries now carry real severities (error / warning / info / debug), so
  failures can be grepped and alerted on. Previously everything was logged as
  info.
- Internal restructuring: the monolithic gateway class was split into
  service-contract interfaces and focused, individually tested collaborators,
  creating the seam for a future REST transport. No behavior change.
- CI now enforces the Magento coding standard and PHPStan (level 5) alongside
  the unit, integration and E2E suites.

### Fixed

- A single character that is not valid UTF-8 anywhere in a TaxCloud response —
  an accented letter in a customer name or address, typically — used to discard
  the entire response, so the call was treated as failed and checkout fell back
  to Magento's own tax rates. Those responses are now read correctly.
- "Using default TIC" messages were written to the log even with logging
  disabled; they now respect the logging setting.
- A refund that failed after the request reached TaxCloud is no longer retried
  automatically. TaxCloud's SOAP API does not deduplicate returns, so a retry
  could book the refund twice; only a failure that never left the store — no
  connection, no DNS — is repeated now.
- A single cart line the tax fallback could not price used to zero out tax for
  the whole cart. That line is skipped instead, and every path that leaves a
  cart untaxed is now logged at critical.

## 1.2.0

### Added

- New **API Timeout** admin setting (`tax/taxcloud_settings/api_timeout`,
  default 10 seconds) that caps how long a TaxCloud API call may hang before
  failing over to Magento's tax fallback, instead of stalling checkout for the
  ~60-second socket default.

### Fixed

- Tax no longer compounds across repeated total-collection passes. Pre-tax
  price and row totals are snapshotted on the first pass and reused, so
  third-party collectors that mutate item prices between passes can no longer
  inflate the tax-inclusive amount. The snapshot invalidates on quantity change
  so genuine cart edits are still picked up.
- A TaxCloud failure no longer breaks checkout or refunds. Address
  verification exceptions leave the address unchanged instead of blocking
  checkout, and a failed `returnOrder` during a credit memo no longer surfaces
  an error to the admin (the refund is already committed by Magento).
- Prevented duplicate order cancellations when both the order-cancel and
  order-save events fire for the same order within a single request.
- Fixed adding a configurable product to the cart: composite child lines with
  no tax-calculation id are now skipped instead of using `null` as an array
  key, which is a PHP 8 deprecation (fatal in developer mode).
- Fixed `verifyAddress` returning an undefined value on its error paths; it now
  returns `false` consistently.
- Added SOAP connection and read timeouts plus a single bounded retry on the
  tax-calculation path, replacing the previous blind immediate retry at every
  call site. Retries are skipped on timeouts so checkout does not wait through
  a second stall.
- The `InstallTaxcloudData` setup patch now implements `revert()`, so
  uninstalling the module removes the `taxcloud_tic` and `taxcloud_cert`
  attributes instead of leaving orphaned EAV metadata behind.
- Synced the module version across `composer.json`, `etc/module.xml` and the
  README so all reported versions match.

### Security

- Redact TaxCloud API credentials (`apiLoginID`, `apiKey`) from
  `var/log/taxcloud.log`. Before this release, every SOAP request payload —
  lookupTaxes, authorizedWithCapture, returnOrder, returnOrderCancellation
  and verifyAddress — was written to disk with both credentials in cleartext.
  Logging is enabled by default, so any merchant who had not explicitly
  disabled it was persisting their store's API credentials on every
  checkout, refund, cancellation and address verification, exposing them to
  anyone with file-system or log-aggregation access (sysadmins, hosting
  staff, backup snapshots, log shippers such as Datadog/Splunk, SIEM
  exports). The field names still appear in the log so operators can
  confirm the params were sent; their values are replaced with
  `***REDACTED***`.
- Scope the exempt-states cache for exemption certificates per
  `(customer, certificate)` instead of per certificate alone. The previous
  key allowed a customer who learned another customer's certificate UUID
  (the `taxcloud_cert` Magento attribute is user-editable) to inherit the
  rightful holder's cached state list at checkout. Each customer now gets
  their own cache slot, validated against TaxCloud independently.

### Documentation

- Document the 1-hour propagation window for exemption-certificate changes.
  At checkout the extension caches the list of states covered by a
  certificate for 1 hour, so revocations or covered-state edits made in the
  TaxCloud dashboard may take up to an hour to be reflected in this
  extension's checkout decisions. Operators who need a change reflected
  immediately can flush Magento's cache.

### Testing & CI

- Expanded and hardened the unit test suite, including PHPUnit 12
  compatibility and coverage for previously untested paths.
- Added integration test support against an installed Magento instance.
- Added end-to-end (E2E) test infrastructure covering checkout, refunds and
  configuration flows.
- Unified the CI pipeline into a single workflow that runs across multiple
  Magento and PHP versions, and upgraded the GitHub Actions and CodeQL setup.
