# How an order becomes exempt

There is no checkout step where a customer declares themselves exempt. The
extension works it out, and the rules are strict on purpose — an exemption
applied where it should not be is tax you owe.

## The conditions

All of these must be true, or the order is taxed:

1. **Exemption certificates are enabled** for the store the order is on.
2. **The customer is signed in.** A guest has no account to hold a certificate.
3. **A certificate is attached** to them — listed is not enough, it must be
   attached. See [Managing certificates](managing-certificates.md).
4. **The certificate covers the destination state.** One registered for New York
   does not exempt a shipment to Georgia.
5. **The certificate is usable** — not disabled, and not a single-purchase
   certificate.
6. **The certificate is filed under the customer's identity** — the one their
   **TaxCloud Customer ID** resolves to.
7. **TaxCloud can be reached** to confirm the certificates.

If any fails, tax is charged. That is the safe direction: an over-charged
customer can be refunded, whereas tax you failed to collect is money out of your
own pocket.

!!! note "Certificates that cannot be retrieved mean tax, not exemption"
    If TaxCloud cannot be reached when the extension asks for the customer's
    certificates, the order is taxed. The extension will not assume an
    exemption it could not confirm.

## When the tax calculation fails

Once a certificate has been confirmed for an order, it stays applied even if
TaxCloud then fails to calculate the tax — it is unreachable, times out, or
returns an error. The order is charged no tax, which is what TaxCloud would
have charged.

This holds whatever [Fallback to Magento Tax
Rates](settings.md#fallback-to-magento-tax-rates) is set to. Magento's own rate
tables know nothing about certificates, so falling back to them would tax a
customer you have exempted. [The log](logs.md) records a warning naming the
certificate each time.

## Why a customer was charged anyway

Work down the list — these are the usual causes, most common first.

**They were not signed in.** The certificate is on the account; checking out as
a guest bypasses it.

**The certificate is listed but not attached.** Creating a certificate does not
apply it. Check the **In use** column in the admin panel.

**The state is not covered.** Compare the shipping address state against the
certificate's **Applies in** list.

**The TaxCloud Customer ID does not match.** If it has been changed, the
customer's certificates may be filed under a different identity. The admin panel
shows what the identity resolves to.

**It is a single-purchase certificate.** Those are never applied automatically.

**A change in TaxCloud has not propagated.** Certificates are cached for an
hour. If you created or enabled one in the TaxCloud dashboard, use **Refresh
from TaxCloud** in the admin panel, or [flush the TaxCloud
cache](clearing-the-cache.md).

**TaxCloud was unreachable when the certificates were checked.** Check [the
log](logs.md) around the time of the order for an error saying the
certificates could not be resolved.

**The certificate was attached after the cart was priced.** The tax shown to
the customer was calculated before the certificate applied, and the order kept
it. The order has no exemption record, and the log has a warning that the
certificate was not recorded because the order carries tax. Refund the tax
(see [Refunding only the tax](refunds.md#refunding-only-the-tax)), or have the
customer place the order again.

## What is recorded on an exempt order

When a certificate is applied, the order keeps its own record: the certificate's
identifier, and a copy of what it said at the time of sale — who it was issued
to, which states, on what grounds.

That copy is the point. Certificates change and get deleted; the evidence for
why *this* order was not taxed does not, because it is stored with the order.

The record only appears on an order that carries no tax. If an order was taxed,
it has no exemption record, even when the customer holds a certificate covering
the destination — so the record never contradicts what the customer paid.

You can see it on the order view in the admin.

![The TaxCloud Exemption block on an order, recording the certificate id, states, purchaser, reason and business type as they stood at the time of sale](images/exempt-order-record.png)

!!! warning "This is your audit trail, not your proof of entitlement"
    The record shows what the customer claimed and what you relied on. The
    signed certificate itself is still the document a state will ask for, and
    holding it is still your responsibility.

## Partial exemptions

An exemption applies to the order, not to individual lines. There is no
mechanism for exempting some products and taxing others on the same order for
the same customer. Product-level taxability is expressed through
[TICs](tics.md), which is a different question from who the buyer is.
