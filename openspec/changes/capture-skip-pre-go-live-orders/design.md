## Context

`ReportingPolicy::isReported()` is the single gate for capture
(`Observer/Sales/Complete`), refund (`Observer/Sales/Refund`) and cancellation
(`Model/Order/CancellationProcessor`). Today an order without a stored
`taxcloud_outcome` falls back to its store view's *Report orders to TaxCloud*.
`OutcomeRecorder::record()` stores an outcome on every order placed while
TaxCloud is enabled for its store (at quote submission, retried at
`sales_order_place_after`), and since 1.6.0 that is the only reason an order
lacks one — other than having been placed before the install upgraded to 1.6.0.

## Goals / Non-Goals

**Goals:** never capture or refund an order placed while TaxCloud was off for
its store view; keep legacy (pre-1.6.0) orders working; no admin setting.

**Non-Goals:** a merchant-entered go-live date; backfilling outcomes; per-store
cut-offs; orders placed on an off store view between an install's 1.6.0
upgrade and this release.

## Decisions

1. **One install-wide cut-off in `core_config_data`.** Path
   `tax/taxcloud_internal/outcomes_recorded_since`, default scope, a UTC
   `Y-m-d H:i:s` string. Not in `system.xml`, so not shown in admin. Read
   through `TaxcloudConfig::getOutcomesRecordedSince()` at default scope —
   deliberately not store-scoped: it describes the installation, not a store
   view's configuration, and has one value.

2. **Data patch `RecordOutcomeRecordingCutoff` writes it once.**
   - Any `sales_order` row with `taxcloud_captured = 1` or a non-null
     `taxcloud_outcome` → the install has reported before → cut-off = now.
   - None → the install never reported → cut-off = `1970-01-01 00:00:00`, so
     no order falls before it.
   - An existing row at the path is left alone (safe if re-applied).
   Per-store detection was rejected: a store live for a few days on capture
   *On shipment* has no captured order yet, and would lose its in-flight
   legacy orders.

3. **Policy rule.** No outcome → if the cut-off is unset (patch not applied),
   fall back exactly as today; if the order's `created_at` is missing or not
   earlier than the cut-off, not reported; otherwise the store default
   decides. `created_at` and the cut-off are both UTC strings in the same
   format, compared as timestamps. A missing `created_at` means an unsaved
   order, placed now — after the cut-off.

4. **`describe()` names the reason**: "placed before TaxCloud was turned on for
   its store view". Capture, refund and cancel already log `describe()`.

5. **`ReportingPolicy` keeps its one-argument constructor**, so the
   `new ReportingPolicy($config)` fallbacks in the three callers keep working.

## Risks / Trade-offs

- An order placed while TaxCloud is on whose outcome failed to record at both
  attempts (each logs an error) is now not reported, where it used to follow
  the store default. Both attempts would have to throw; accepted.
- On an install that reported before, an order placed on an off store view
  before the upgrade still follows the legacy fallback. In the past, not
  observed; accepted.
- A fresh install where TaxCloud is never turned on keeps the epoch cut-off;
  harmless, the policy is never consulted with TaxCloud off.
