# Proposal

## Why

A Magento credit memo with no item quantities and only an **Adjustment Refund** refunds no tax: the adjustment changes only the memo's grand total. The extension nevertheless spreads the adjustment over the order's remaining lines as fractional quantities and reports that to TaxCloud, so TaxCloud returns tax the merchant never refunded — every repeat memo on the same order returns tax again, and an adjustment as large as the remaining order becomes a full return. A production proxy shows about 609 orders across 7 merchants since the behavior shipped (DEV-7407, release 1.1.1). Integrations must mirror the source platform: Magento refunds no tax on an adjustment, so TaxCloud should not either.

## What Changes

- An adjustment-only credit memo (no refunded item quantity, no shipping, no Colorado Retail Delivery Fee, not a tax-only refund) sends **nothing** to TaxCloud. It must never fall back to an empty return list, which both APIs read as "return the whole order".
- A credit memo that refunds items and/or shipping plus an Adjustment Refund or Adjustment Fee reports the items and shipping only; the adjustment is ignored (current behavior, now specified and tested).
- The tax-only refund path (an item-less memo whose total equals the order's tax → full return, then the order is re-filed as exempt) is kept unchanged.
- An item-less credit memo that carries only the Colorado Retail Delivery Fee — the trailing memo completing a return whose items were refunded earlier — now reverses the fee line alone in TaxCloud, on both APIs. Previously the fee stayed filed.
- The refund log no longer says "recorded in TaxCloud" for a memo that sent nothing: it says nothing was reported to TaxCloud and why.
- **BREAKING (internal):** the adjustment distributor class is removed and the request builder's constructor loses its argument. Stores in production mode must run `setup:di:compile` after updating (part of every upgrade already).

## Capabilities

### New Capabilities
- `credit-memo-returns`: what a credit memo reports to TaxCloud on both APIs — the refunded lines only, never an adjustment, nothing at all for an adjustment-only memo, the tax-only special case, and the fee-only trailing memo.

### Modified Capabilities
- `rest-tax-operations`: the v3 refund requirement no longer distributes adjustment-only memos; they send nothing.
- `composite-product-tax`: the "lookup, capture and refund describe the same order" requirement drops the adjustment distribution clause and scenario.
- `cart-item-ids`: the list of payloads deriving item IDs drops the adjustment-only distribution.
- `co-retail-delivery-fee`: the full-return requirement gains the item-less trailing memo that reverses the fee alone.
- `log-correlation`: the refund outcome log gains a third outcome, "nothing to report".

## Store scoping

No new configuration is read. The decision is made from the credit memo and its order alone; the existing store gates (module enabled, order reporting policy, API type routing) keep resolving against the order's store, unchanged.

## Non-goals

- Correcting returns already filed in TaxCloud by earlier versions (a support / filing task under the Data Correction and Disclosure Process).
- Changing how the tax-only refund is detected (still an item-less memo whose total is within $0.02 of the order's tax).
- Reporting adjustments to TaxCloud in any form, or offering a setting to restore distribution.
- Partial capture or any change to capture.

## Impact

- Code: `Model/Gateway/RequestBuilder.php` (return-cart decision, fee line), `Model/Gateway/Rest/RestRequestBuilder.php` (refund items), `Model/Api.php` and `Model/Gateway/Rest/RestGateway.php` (skip reason, fee-only memo), `Observer/Sales/Refund.php` (third log outcome). `Model/RefundDistributor.php` deleted.
- Tests: unit tests on both APIs; distributor tests removed; one integration test that called the distributor updated.
- Docs: `docs/refunds.md`, `docs/common-problems.md`, `docs/logs.md`, `docs/colorado-retail-delivery-fee.md`; CHANGELOG 1.6.3.
