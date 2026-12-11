# Refunds and credit memos

When you refund an order, the tax has to come back out of what you will remit.
Creating a credit memo in Magento does that automatically — the refund is
reported to TaxCloud, which reduces what is filed.

## How it works

Issue a credit memo the way you always do: *Sales → Orders →* open the order
*→ Credit Memo*.

![The credit memo screen, with per-item quantities to refund and the refund totals](images/refund-credit-memo.png)

When it is refunded, the extension reports the reversal to TaxCloud
automatically. Nothing extra to click.

Both **full and partial refunds** are supported. Refund three of five items and
only those three are reversed; the rest stay reported as sold.

## What is included

**Products.** Every item on the credit memo, at the price actually paid —
discounts and promotions accounted for.

**Shipping**, if you are refunding it. Refund the goods but keep the shipping
charge and the shipping line stays reported as a sale, which is correct: you
kept that money and you owe tax on it if it was taxed.

**The [Colorado Retail Delivery Fee](colorado-retail-delivery-fee.md)**, on
full returns only. A credit memo that returns everything refunds the fee and
removes it from what is remitted; a partial return leaves the fee in place —
the delivery happened, so under Colorado's rules the fee stands. If you return
the items over several credit memos, the fee comes back with the last item. If
every item has been refunded and the fee has not, a further credit memo with no
items refunds it, and only the fee is reported for it.

## Adjustments

The credit memo's **Adjustment Refund** and **Adjustment Fee** are never
reported to TaxCloud. Magento refunds no tax on an adjustment, so TaxCloud does
not return any tax for it either.

- **A credit memo with only an Adjustment Refund** — every item quantity at 0,
  no shipping — sends nothing to TaxCloud. Your customer gets the money; the
  sale stays filed as it was.
- **A credit memo with items or shipping and an adjustment** reports the items
  and shipping only. The adjustment changes what the customer gets back, not
  what is reported.

To return tax on part of an order, refund the items or the shipping it was
charged on, not an adjustment.

## Refunding only the tax

There is one exception: a credit memo with no items and no shipping whose total
equals the order's tax. The extension reads it as "refund the tax, keep the
sale" — for example, a customer who sends an exemption certificate after
ordering. TaxCloud returns the whole order, and the order is then filed again
as an exempt sale under the order number with `-exempt` added, so the sale is
still counted but no tax is owed on it.

To do this, open the credit memo, set every item quantity and the shipping
refund to 0, and enter the order's tax amount as the **Adjustment Refund**. See
[How an order becomes exempt](how-an-order-becomes-exempt.md).

!!! warning "Watch for an adjustment that equals the tax"
    An Adjustment Refund that happens to equal the order's tax, with no items or
    shipping refunded, is treated as a tax refund, even if you meant it as a
    goodwill credit. Add a cent or refund an item instead if that is not what you
    want.

## Checking it worked

Compare the credit memo in Magento against the transaction in your TaxCloud
dashboard. The refunded items and shipping, and the tax on them, should match
exactly. Percentages may look slightly different because of rounding; the
amounts should not. The credit memo's total in Magento also includes any
adjustment, which TaxCloud does not see — see [Adjustments](#adjustments).

If the reversal failed it is in [the log](logs.md). A failed reversal does not
block the refund — your customer gets their money — but TaxCloud still shows the
full sale, so it would be over-filed until you sort it out.

## Refunding an order from before an API switch

This is the one case that catches people out.

An order captured on one API cannot be refunded through the other. If you have
moved a store from V1 SOAP to V3 REST, an order placed before the switch is not
found by the new API, and its reversal fails.

**The fix:** set **API Type** back temporarily, issue the credit memo, then set
it forward again. Since the setting is per store view, this does not disturb your
other stores. See [Choosing your API](choosing-your-api.md).

## Refunds without a credit memo

If you refund a customer outside Magento — through your payment provider's
dashboard, or by sending them money directly — the extension knows nothing about
it. TaxCloud keeps the full sale and you over-file.

!!! warning "Always issue the credit memo in Magento"
    Even for a refund you processed elsewhere, record it as a credit memo so the
    tax reversal reaches TaxCloud. Magento supports an offline credit memo for
    exactly this.

## Orders that were never captured

If an order was never reported to TaxCloud — because an
[order processing rule](order-processing-rules.md) or the
[Report orders to TaxCloud](settings.md#report-orders-to-taxcloud) setting kept
it out, it was placed before TaxCloud was turned on for its store view, a failed
capture, or a capture trigger it never reached — there is nothing to reverse.
Orders kept out by a rule or the setting, and orders placed before TaxCloud was
turned on, send no refund at all; for the others the reversal will not find the order. Check whether the order is in your
TaxCloud dashboard at all before chasing a failed refund.

## Cancelling instead of refunding

An order cancelled before it was ever invoiced is handled differently — see
[Cancellations](cancellations.md).
