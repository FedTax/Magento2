## Why

With *Capture in TaxCloud* set to *On payment* or *On shipment*, an order placed
before TaxCloud went live for its store is filed as a live sale when it is
invoiced or shipped afterwards. `Observer/Sales/Complete::execute` checks the
trigger event, the reporting policy and the `taxcloud_captured` flag, but never
asks whether TaxCloud priced the order in the first place. On v3 REST the
capture builds the TaxCloud order from the Magento order, so it succeeds and
files tax TaxCloud never calculated (Magento's own, or none). Latent — no live
capture dated before go-live seen on cart 16 or 120 in 2026 — but the first
merchant to switch on TaxCloud with a backlog of unshipped orders hits it.

The module stores no go-live date, so "placed before go-live" has to be read
from the order itself. Since 1.6.0 every order placed while TaxCloud is on for
its store view gets a stored processing outcome (`taxcloud_outcome`). An order
without one was therefore placed either while TaxCloud was off for its store
(pre-go-live), or before the install upgraded to 1.6.0 (legacy — today's
fallback to the store's *Report orders to TaxCloud* exists for these). The two
cannot be told apart by the order alone; they can by *when* outcome recording
began on the install.

## What Changes

- **Record when outcome recording began.** A data patch stores a single
  install-wide cut-off timestamp:
  - an install that has already reported orders (any order captured in
    TaxCloud or carrying an outcome) gets the time the patch runs — orders
    placed before it may be legacy orders placed with TaxCloud on;
  - an install that has never reported anything (fresh install, or installed
    but never switched on) gets no legacy window at all — every existing order
    predates go-live.
- **Orders without an outcome placed after the cut-off are never reported.**
  `ReportingPolicy::isReported()` — the single gate for capture, refund and
  cancellation — returns false for them: TaxCloud was off for their store when
  they were placed, so it priced nothing and holds nothing. Legacy orders
  placed before the cut-off keep today's behaviour (store setting decides).
- **The skip is logged** with its own reason ("placed before TaxCloud was
  turned on for its store view") through `ReportingPolicy::describe()`, so the
  capture and refund log lines explain it.
- Refunds of such orders are skipped for the same reason (there is no TaxCloud
  sale to return). Cancellation already keys off `taxcloud_captured`, which
  these orders never get, so it is unaffected.

Out of scope: a merchant-set go-live date; backfilling outcomes on old orders;
orders placed on a store view that was off between an install's 1.6.0 upgrade
and this release (in the past, and not observed).

## Capabilities

### New Capabilities

_None._

### Modified Capabilities

- `order-capture-lifecycle`: the reporting gate gains the rule that an order
  placed while TaxCloud was off for its store view is never captured, with the
  legacy-order fallback narrowed to orders placed before outcome recording
  began on the install.
- `order-processing-rules`: "Orders placed before rules existed keep their
  previous behaviour" is narrowed to the same cut-off, and "Reporting
  operations follow the stored outcome" covers the refund side.

## Impact

- `Model/OrderRule/ReportingPolicy.php` — the cut-off check and its describe()
  reason. Capture (`Observer/Sales/Complete.php`) and refund
  (`Observer/Sales/Refund.php`) pick it up without code changes.
- New data patch under `Setup/Patch/Data/` writing the cut-off to
  `core_config_data` (default scope, not shown in admin); a
  `TaxcloudConfig` accessor to read it.
- Unit tests for the policy (with/without outcome, before/after cut-off, no
  legacy window), the capture observer's pre-go-live skip, and the patch's two
  install paths.
- No admin setting, no schema change. Docs: capture page gets a sentence on
  orders placed before TaxCloud was turned on; CHANGELOG entry under
  Unreleased (ships with the next release, no release of its own).
