## 1. Cut-off

- [x] 1.1 `TaxcloudConfig`: `XML_PATH_OUTCOMES_RECORDED_SINCE` and `getOutcomesRecordedSince()` (default scope, null when unset)
- [x] 1.2 Data patch `RecordOutcomeRecordingCutoff`: now when any order was captured or has an outcome, epoch otherwise; no-op when the row exists

## 2. Policy

- [x] 2.1 `ReportingPolicy::isReported()`: no outcome and placed at/after the cut-off (or no `created_at`) → not reported; unset cut-off → today's fallback
- [x] 2.2 `ReportingPolicy::describe()`: "placed before TaxCloud was turned on for its store view"

## 3. Tests

- [x] 3.1 `ReportingPolicyTest`: before/after cut-off, epoch cut-off, unset cut-off, missing `created_at`, outcome wins over cut-off, describe reasons
- [x] 3.2 `CompleteTest`: invoice and shipment trigger skip a pre-go-live order without calling the gateway or setting `taxcloud_captured`
- [x] 3.3 `RefundTest`: pre-go-live order refund sends no return
- [x] 3.4 Patch test: reported install, never-reported install, existing row
- [x] 3.5 Legacy-order integration test backdates its orders before a cut-off; `make lint`, `make phpstan`, unit suite pass (check new test code against PHPUnit 9.5/10.5/12.5)

## 4. Docs

- [x] 4.1 `docs/capture.md`, `docs/refunds.md`, `docs/cancellations.md`: orders placed before TaxCloud was turned on are never reported
- [x] 4.2 CHANGELOG under Unreleased
