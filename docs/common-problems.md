# Common problems

Symptoms first, in rough order of how often they come up.

!!! tip "Contacting support? Send a diagnostics file first"
    If the checks on this page do not solve it, create a diagnostics file and
    attach it to your ticket — from the order itself if the problem is about one
    order. It gives support your settings, versions, logs and a live connection
    test in one go, so they can start on the answer instead of asking questions.
    See [Sending diagnostics to support](diagnostics.md).

## No tax is charged at all

**Is TaxCloud enabled?** *Stores → Configuration → Sales → Tax →* **TaxCloud
Settings** → **Enabled**. Check you are looking at the right store view — see
[Multi-store setups](multi-store.md).

**Is the origin address complete?** Missing or malformed origin ZIP stops the
lookup happening. It needs the full ZIP+4.

**Are the credentials valid?** Click **Verify Credentials**. Rejected
credentials mean every lookup fails.

**Is the destination in the US?** Orders shipping elsewhere are left to Magento.
For orders to Canada, see [No tax on Canadian orders](#no-tax-on-canadian-orders).

**Is the product's tax class `None`?** Those are never sent to TaxCloud. See
[Assigning TICs](assigning-tics.md).

**Is the customer exempt?** Check whether a certificate was applied — see
[How an order becomes exempt](how-an-order-becomes-exempt.md).

**Did the call fail?** With [fallback](settings.md#fallback-to-magento-tax-rates)
off, a failed lookup means no tax. [The log](logs.md) will say.

**Is another tax extension installed?** Only one extension can calculate tax.
If another one has taken over, TaxCloud still shows as enabled and its
credentials still verify, but it is not calculating. See
[Another extension is calculating tax](extension-conflicts.md).

## No tax on Canadian orders

**Is Calculate Canadian Tax set to `Yes` for that store view?** And is that store
view on `V3 REST`? See [Canadian tax](canadian-tax.md).

**Does your TaxCloud account have Canada?** Click **Check Canada Access**. If it
says Canada is not enabled, contact TaxCloud support to enable it.

**Is the address complete?** The customer must pick a province and enter a valid
Canadian postal code, such as `M5H 2N2`.

## No tax on the cart page

Expected until the shopper gives a destination. Once they fill in *Estimate
Shipping and Tax* on the cart page with a country, state and ZIP, an estimated
tax appears. If it still does not:

- **Is the destination somewhere you collect?** A state you do not collect in
  shows no tax, exactly as it would at checkout.
- **Is the ZIP valid for the state?** A ZIP that does not belong to the chosen
  state cannot be priced. The reason is recorded in [the log](logs.md).
- **Is it a Canadian address?** Canadian estimates need [Canadian
  tax](canadian-tax.md) turned on.

See [Estimated tax on the cart
page](checkout.md#estimated-tax-on-the-cart-page).

## The cart estimate differs from the tax at checkout

Expected in some ZIPs. The cart estimate is based on the ZIP alone; checkout
uses the full street address. Where a ZIP crosses a city or district boundary,
the two can differ. The amount charged at checkout is the correct one. See
[Estimated tax on the cart
page](checkout.md#estimated-tax-on-the-cart-page).

## A download-only order was taxed in the wrong state

Check the billing address on the order. An order made only of downloads,
licences, virtual products or virtual gift cards has no shipping address —
Magento skips the shipping step for it — so it is taxed against the billing
address. Add anything shippable to the same basket and the whole order,
downloads included, is taxed against the shipping address instead. See
[Digital and downloadable
products](checkout.md#digital-and-downloadable-products).

A customer whose billing address is a company head office or a PO box in a
different state from where they live will be taxed at the head office. That is
the address you hold for them, and it is the one the sale is sourced to.

## The tax amount looks wrong

**Check the TIC first.** This is the usual answer. A product taxed as general
goods when it is clothing or food will be confidently wrong. See
[How TICs work](tics.md).

**Check the origin ZIP+4.** A five-digit ZIP can span several jurisdictions.

**Check the shipping TIC.** `11010` and `11000` are taxed differently in several
states — see [Shipping and handling](shipping-and-handling.md).

**Is it cached?** A figure from before your change may still be being served.
[Flush the TaxCloud cache](clearing-the-cache.md) and try again.

**Is fallback masking the problem?** With [fallback](settings.md#fallback-to-magento-tax-rates)
on, a failed lookup silently produces Magento's own rate instead of TaxCloud's.
The number looks plausible and is not TaxCloud's. Check the log. (An exempt
customer's order is the exception: a failed lookup charges it no tax.)

## The tax on one line is two or three times too high

A line showing a tax percentage no real rate has — 20%, 29% — while other lines
in the same order look right. The log marks it: a critical
`line tax above 16% of the line` entry for the cart, or `order tax … does not
equal its lines' tax` when the order was placed. See
[Reading the log](logs.md#what-to-look-for).

1. **Look at the source in that entry.** `magento_fallback` means TaxCloud
   failed and Magento's own tax rates priced the cart. Two or three Magento tax
   rules covering the same address add up, so check *Stores → Tax Rules* for
   overlapping rules on that destination.
2. **Compare with TaxCloud's record of the cart.** If TaxCloud has the right
   tax and Magento shows more, the extra did not come from TaxCloud.
3. **Look for the two warnings that point at another extension**
   (`shared a tax calculation label`, `no TaxCloud tax was written`), which
   name the lines involved.
4. Send support a [diagnostics file](diagnostics.md) created from the order,
   with **Logging** on `Enable - Basic` or higher when the order was placed. Its
   summary repeats these checks and lists any tax rates Magento's own rules
   recorded on the order.

Orders already placed keep the tax they were charged.

## Percentages differ slightly from TaxCloud's dashboard

On **V3 REST**, each order line's **Tax Percent** is the rate TaxCloud returned
for it, such as 7.25%, and should match TaxCloud.

A line's percentage is instead worked out from its tax and its price before
discounts. It can be off by a rounding fraction (6.998% for a 7% rate), and on
a discounted line by more (6.3% for a 7% rate with 10% off), when:

- the store is on **V1 SOAP**, which returns no rates;
- [fallback](settings.md#fallback-to-magento-tax-rates) priced the cart with
  Magento's own rates because TaxCloud could not be reached;
- the line is a bundle whose items are taxed at different rates. Each item in
  the bundle shows its own rate, and the bundle line the overall percentage.

The **amounts** should match exactly. If the amounts differ,
that is worth investigating: create a [diagnostics file](diagnostics.md) from the
order and send it to support. In the log, a warning that a cached answer was used
because a lookup failed means TaxCloud may have reported an earlier calculation
for that cart (V1 SOAP only).

## Credentials are rejected

**Re-copy them.** A trailing space or a truncated paste is the usual cause.

**Right API type?** V1 credentials in the V3 fields will not work. The fields
change with **API Type**.

**Right connection?** In TaxCloud, open the connection under *Integrations*
and compare the Connection ID on its **API Credentials** tab. A well-formed
Connection ID that TaxCloud does not recognise means the wrong connection.

**Right scope?** Credentials saved at Default Config while you are testing a
specific store view — or the reverse — is a common mix-up.

## "Could not reach TaxCloud"

Not a credentials problem: your server cannot get out to TaxCloud. Ask your host
about outbound HTTPS, a firewall, or a proxy. It affects everything the
extension does.

## Orders are missing from TaxCloud

**Which capture trigger?** With *On payment* or *On shipment*, orders that never
reached that point were never reported. See [Capture](capture.md).

**Kept out on purpose?** Open the order and read its history. A comment
starting *TaxCloud:* names the [order processing rule](order-processing-rules.md)
that kept it out of TaxCloud. With no such comment, check whether the store
view has [Report orders to TaxCloud](settings.md#report-orders-to-taxcloud) set
to *No* — then nothing is reported unless a rule says so, by design.

**Did capture fail?** Check [the log](logs.md) around the order.

**Which store?** Orders from a store view with different credentials go to a
different TaxCloud account.

**Was it a download-only order?** [The log](logs.md) records which address each
order was reported against. An order with no usable shipping *or* billing
address cannot be reported at all, and the log says so by order number.

## A refund is not showing in TaxCloud

**Was there a credit memo?** Refunding through your payment provider alone does
not reach TaxCloud. Record it as a credit memo.

**Was the order captured on a different API?** An order created under V1 SOAP
cannot be refunded under V3 REST, or vice versa. See
[Refunds](refunds.md#refunding-an-order-from-before-an-api-switch).

**Was the order ever captured?** Nothing to reverse if it was not.

**Was it an adjustment-only credit memo?** A credit memo that refunds only an
**Adjustment Refund**, with no items or shipping, sends nothing to TaxCloud —
Magento refunded no tax on it. The log says `nothing to report to TaxCloud` for
that order. See [Refunds](refunds.md#adjustments).

## An exempt customer was charged tax

Work through the checklist in
[How an order becomes exempt](how-an-order-becomes-exempt.md). The most common
causes are: they were not signed in, the certificate is listed but not attached,
or the certificate does not cover the destination state.

## A certificate change is not taking effect

Certificates are cached for an hour. Use **Refresh from TaxCloud** in the
customer's certificate panel, or
[flush the TaxCloud cache](clearing-the-cache.md).

## Checkout has become slow

**Is the TaxCloud cache type disabled?** Then every page load calls TaxCloud.
See [Clearing the TaxCloud cache](clearing-the-cache.md).

**Is Cache Lifetime set to 0?** Same effect, from the settings side.

**Is TaxCloud responding slowly?** Advanced logging records per-call timing.
[API Timeout](settings.md#api-timeout-seconds) caps how long a shopper waits.

## The TaxCloud settings section is missing

The extension is not installed or not enabled. Check with
`bin/magento module:status Taxcloud_Magento2` — see
[Installing the extension](installing.md).

## The exemption certificates tab is missing

Either [exemptions are off](exemptions-setup.md), or your admin role lacks the
**TaxCloud Exemption Certificates** permission.

## Still stuck

Gather this before contacting TaxCloud support:

- The order number and roughly when it happened
- What you expected and what you got
- A log extract with **Logging** set to `Enable - Advanced` while reproducing it
  — see [Reading the log](logs.md)
- Your API Type, and whether the store is on a test or production connection
