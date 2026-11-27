# Tasks

## 1. Shared rules and source marker

- [x] 1.1 Add `Model/LineTax/LineTaxInspector.php`: 16% ceiling, two-cent tolerance, effective rate, implausible-line test, order line/shipping/order-tax totals with bundle-parent and configurable-child exclusion, Fixed Product Tax detection
- [x] 1.2 Add `Model/LineTax/LookupSource.php` (constants only: quote flag key and `live` / `cache` / `magento_fallback` / `none`)
- [x] 1.3 Mark the source: cache hit and live success in `Model/Api.php` and `Model/Gateway/Rest/RestGateway.php`; fallback in `Model/Fallback/MagentoTaxFallback.php`

## 2. Collector

- [x] 2.1 Label guard in `Tax::collect()` before `getQuoteTaxDetails()`: relabel shared labels (warning), fill missing labels, both with unused `sequence-N` values
- [x] 2.2 Unset the source flag before the lookup; build the per-line table while applying amounts
- [x] 2.3 Info summary line per lookup; critical line for implausible lines; warning for top-level items left unwritten
- [x] 2.4 Correct the snapshot comment (code unchanged)
- [x] 2.5 Wire `LineTaxInspector` into `Tax` (optional constructor argument, defaulted, bound in `etc/di.xml`)

## 3. Order placement

- [x] 3.1 Add `Observer/Sales/VerifyLineTaxTotals.php` (store-aware enabled check, collected flag, FPT skip, critical on mismatch)
- [x] 3.2 Register it on `sales_model_service_quote_submit_before` in `etc/events.xml`; bind `GatewayLogger` in `etc/di.xml`

## 4. Diagnostics bundle

- [x] 4.1 Add `Model/Diagnostics/Bundle/AppliedTaxReader.php` (rates and per-item rows, errors reported not thrown)
- [x] 4.2 `OrderSection`: per-line effective rate, `magento_applied_taxes`, `line_tax_checks`
- [x] 4.3 `SummaryRenderer`: "Line tax checks" line and warnings for outliers, mismatch, applied-tax rows outside an order-rule skip

## 5. Tests

- [x] 5.1 Unit tests for `LineTaxInspector` (rates, tolerance, zero basis, totals with bundle and configurable items, FPT)
- [x] 5.2 Unit tests for the collector: shared label relabelled and each line taxed separately, missing label filled, unique labels untouched, unwritten-line warning, critical on 3x line and none on normal rates, summary line with source
- [x] 5.3 Unit tests for the source marker on SOAP and REST (cache hit, live) and the fallback
- [x] 5.4 Unit tests for `VerifyLineTaxTotals` (match, mismatch, TaxCloud disabled, not collected, FPT, bundle parent excluded)
- [x] 5.5 Unit tests for `OrderSection` and `SummaryRenderer` (outlier, mismatch, applied-tax rows, clean order)
- [x] 5.6 Propose integration coverage to the maintainer — approved; added `Test/Integration/Model/Tax/SharedTaxLabelTest.php` (SOAP mock): a priced line cloned with its label kept, both lines taxed separately, lines + shipping equal the cart's and the order's tax, shared-label warning logged via a Monolog `TestHandler`. E2E not warranted

## 6. Docs and release notes

- [x] 6.1 `docs/logs.md`: the summary line, the shared-label and unwritten-line warnings, the critical lines
- [x] 6.2 `docs/diagnostics.md`: applied-tax rows and line tax checks in the bundle
- [x] 6.3 `docs/common-problems.md`: reading a "line tax looks too high" or "order tax does not add up" line
- [x] 6.4 `CHANGELOG.md` under 1.6.3

## 7. Verify

- [x] 7.1 Unit suite, `make lint`, `make phpstan` exit 0; PHPUnit 9.5/10.5/12.5 self-audit on new test code
