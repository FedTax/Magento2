## Why

Every Magento 2.4.9 row of the CI matrix now fails before a single test runs: unit, PHPStan, integration and e2e, for both editions (first seen on the 2026-12-11 `workflow_dispatch` run 48755722082 on `1.6.4`; the 2026-12-09 run passed). Composer 2.9+ blocks advisory-affected packages during resolution, and Magento 2.4.9 requires `predis/predis ^2.0`. Two advisories cover every 2.x release:

- `PKSA-f9j7-4qg7-xnh7` (`<=3.6.0`): `AbstractAggregateConnection::write()` re-parses its buffer on CRLF, enabling command injection on cluster connections.
- `PKSA-b567-hr8h-6y87` (`>=0.7.2,<=3.7.0`): quadratic-time regex in MONITOR event parsing.

So `composer update` for 2.4.9 cannot resolve at all. predis's other advisories affect 3.x only. 2.4.7 and 2.4.8 do not require predis and are unaffected.

## What Changes

- Every Magento 2.4.9 install the test suites perform ignores exactly those two advisory IDs. With them ignored, Composer resolves predis 2.4.1. Every other advisory, on every version, keeps blocking.
- This covers the CI unit job and the CI PHPStan job (`.github/workflows/test.yml`; PHPStan is pinned to 2.4.9 and had no exception list), and `scripts/install-magento.sh` (CI integration/e2e and the local install targets).
- The comment on each install path names the advisories and the exit condition: remove them once Adobe ships a 2.4.9 patch on a predis release clear of both, or when 2.4.9 leaves the matrix.
- Developer docs (`README.md` CI paragraph, `docs/INTEGRATION_TESTS.md` install steps) describe the exception.

## Capabilities

### New Capabilities

_None._

### Modified Capabilities

_None._ Test infrastructure only, no change to extension behavior, so the change sets `skip_specs: true`.

## Non-goals

- **Turning off advisory blocking**, or ignoring the whole `predis/predis` package.
- **Changing what merchants install.** predis is Magento core's dependency; the extension neither requires nor pins it. A merchant store already has it locked, so no merchant documentation.

## Store-scoping implications

None. No runtime code, configuration or store resolution changes.

## Impact

- `.github/workflows/test.yml`: the unit job's and the PHPStan job's *Install Magento codebase* steps.
- `scripts/install-magento.sh`: the advisory exception before `composer update`.
- `README.md`, `docs/INTEGRATION_TESTS.md`: developer documentation.
- No production code, tests or release artifacts change. The Marketplace zip excludes `scripts/` and `.github/`.
