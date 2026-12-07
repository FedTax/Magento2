# Tasks

## 1. Shared US check in the address observer

- [x] 1.1 Add the private `isOutsideUs(?string $country)` check to `Observer/Sales/Address.php` (non-empty and not `US`, case-insensitive; logs the skip at debug level), and use it in the V3 cart loop in place of the inline `countryCode` comparison; verify `testRestVerificationSkipsNonUsDestinations` still passes and now also asserts the debug log line
- [x] 1.2 On the V1 path, after the V3 branch and before the estimate check, return without verifying when `destination['Country']` or the event `address`'s `getCountryId()` is outside the US; verify with the unit tests in 1.3
- [x] 1.3 Add unit tests to `Test/Unit/Observer/Sales/AddressTest.php`, with an optional `address` argument on `buildObserverArg()` and plain mocks only (PHPUnit 9.5 / 10.5 / 12.5): a V1 destination with `Country => 'CA'` never calls `verifyAddress()` and leaves params unchanged; a US-shaped V1 destination with a non-US event `address` never calls `verifyAddress()`; a US V1 destination with a US event `address` is still verified; a V1 destination with no country and no event `address` is still verified. Verify `make test-unit` exits 0
- [x] 1.4 Integration/e2e: none proposed, since the extension's own checkout cannot reach the changed path with a non-US address (`Api.php:335` returns first); record this in the wrap-up for the maintainer

## 2. Changelog and documentation check

- [x] 2.1 Add the fix to CHANGELOG under `## Unreleased` (no version bump, since no release is cut for this); verify `ModuleVersionConsistencyTest` still passes
- [x] 2.2 Documentation check: confirm `docs/checkout.md` (verification is for US addresses) and `docs/extending.md` stay accurate and need no edit; state the conclusion in the wrap-up

## 3. Checks

- [x] 3.1 Run `make lint`, `make phpstan` and `make test-unit` with `MAGENTO_ROOT=/Users/pgrigoruta/Sites/taxcloud`; verify each exits 0, with no ERROR/WARNING lines in the lint output
- [x] 3.2 Run `openspec validate skip-non-us-soap-address-verification --strict` and verify it passes

## Workflow follow-up

- Archive the change (`/opsx:archive`) once implemented, which creates `openspec/specs/lookup-address-verification/spec.md`.
