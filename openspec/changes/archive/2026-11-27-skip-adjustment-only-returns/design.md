# Design

## Context

Both APIs build a credit memo's return from one shared helper, `RequestBuilder::buildReturnCartItems()`. It collects the memo's refunded item rows (qty > 0, composite rows filtered) and a shipping line, and only when that leaves nothing does it look further:

- an item-less memo whose total is within $0.02 of the order's tax is a tax-only refund (full return, then exempt re-create);
- anything else went to `RefundDistributor`, which spread the net adjustment over the order's remaining lines as fractional quantities, or returned "full return" (an empty list) when the adjustment covered the remainder.

The SOAP gateway (`Api::returnOrder`) sends the helper's lines through `Returned`, appending the Colorado Retail Delivery Fee line when the memo carries the fee and lines exist, or setting `returnCoDeliveryFeeWhenNoCartItems` when the list is empty. The REST builder (`RestRequestBuilder::buildRefundItems`) re-expresses the same lines as v3 item references with quantities, treats an empty list as a full refund, and adds the fee reference only when items are listed.

Magento's own tax collector for credit memos (`Creditmemo\Total\Tax`) builds memo tax from refunded items and shipping only; adjustments never carry tax. A memo always lists every refundable order item, at qty 0 when not refunded, so "no refunded items" is detected by the qty filter, not by an empty item list.

The creditmemo fee collector grants the fee to an item-less memo only when the order's items are already fully refunded and no earlier memo carried the fee. That trailing memo previously reached the distributor with adjustment 0, was skipped, and left the fee filed in TaxCloud.

## Goals / Non-Goals

**Goals:**
- One decision point, shared by both APIs, so SOAP and REST cannot diverge.
- No path that turns an adjustment into an empty "return everything" list.
- A log line that tells support why nothing was sent.

**Non-Goals:**
- Changing the tax-only heuristic.
- Changing composite filtering, shipping conversion, or the zero-charge skip on REST.

## Decisions

### Structural detection, not "mirror the memo's tax amount"
The empty-cart branch becomes: tax-only → unchanged; memo carries the fee → fee-only; otherwise → skip with a reason. A rule of "skip when the memo's tax is 0" was rejected: orders with no tax (exempt certificates, no-nexus destinations, tax-free TICs) still need item and shipping returns filed for gross-receipts and exempt reporting, and neither API accepts a tax amount on a return anyway.

### Tax-only stays first
An item-less memo is checked for tax-only before the fee. A tax-only memo already returns the whole order, which reverses the fee too (SOAP via the no-cart-items flag, REST via the empty-list full refund). Checking the fee first would turn a tax-only refund on a fee-bearing order into a fee-only return.

### Fee-only memo: an explicit flag, one line
`buildReturnCartItems()` returns `feeOnly: true` with an empty line list. The SOAP gateway passes the flag to `appendReturnedRdfLine()`, which then appends the fee line to the empty list (normally it refuses an empty list), so the request carries exactly one line and the no-cart-items flag stays false. The REST builder skips its full-refund interpretation when `feeOnly` is set and lets its existing fee-reference step add the single fee reference. Building the fee line inside the shared helper was rejected: both gateways already add the fee themselves, which would duplicate it, and v3 rejects duplicate references.

### Skip reason travels on the memo
The helper returns a `skipReason`. Each gateway, on a skip, stores it on the credit memo as transient data (`taxcloud_return_skipped`); `Observer\Sales\Refund` reads it after a successful `returnOrder()` and logs "Refund for order X: nothing to report to TaxCloud (reason)" instead of "recorded in TaxCloud". The REST zero-charge skip sets its own reason the same way. Changing `OrderGatewayInterface::returnOrder()`'s boolean return was rejected as a wider public-API change for a log line. The data key is not a column, so saving the memo ignores it.

### Delete the distributor
With the branch gone, `RefundDistributor` has no callers. It is deleted with its tests, and `RequestBuilder`'s constructor loses the argument rather than keeping an ignored nullable one: the parameter sits mid-signature, and keeping dead wiring around invites someone to use it again. Production-mode stores recompile DI on every upgrade already; the CHANGELOG states it.

## Risks / Trade-offs

- [Merchants who used Adjustment Refund as a "refund by amount" get no tax returned in TaxCloud] → That matches what Magento refunded. The refunds page tells merchants to refund the items or shipping to return tax.
- [Stale compiled DI after updating without `setup:di:compile` fatals on the changed constructor, and the request builder also serves lookups] → CHANGELOG instruction; production deployments recompile as part of any module update.
- [A goodwill adjustment that happens to equal the order's tax still triggers the tax-only full return] → Existing behavior, unchanged and documented; out of scope.

## Migration Plan

No data or configuration migration. Deploy with `setup:upgrade` (and `setup:di:compile` in production mode). Rolling back to 1.6.2 restores distribution.
