## Why

Every Magento 2.4.7 and 2.4.8 row of the CI matrix now fails before a single test runs: unit, integration and e2e, for both editions (first seen on the 2026-12-07 `workflow_dispatch` run on `1.6.4`; the last green run was on 2026-12-01). Composer 2.9+ blocks advisory-affected packages during resolution. Magento 2.4.7-p10 requires `web-token/jwt-framework ^3.1` and 2.4.8-p5 requires `^3.4`. Two advisories published since then cover every 3.x release, and are fixed only in 4.x:

- `PKSA-nw7t-jkd4-nbqj` (2026-11-29, `<4.2.9`): without GMP, PS256/384/512 verification and RSA-OAEP/RSA1_5 decryption are weakened.
- `PKSA-v91r-5yvq-6fb3` (2026-12-04, `<4.2.10`): denial of service through the shared headers of a general JSON JWE.

So `composer update` for 2.4.7 and 2.4.8 cannot resolve at all. Every other advisory against jwt-framework is fixed in 3.4.13. 2.4.9 requires jwt-framework 4 and is unaffected. `main` fails the same way.

## What Changes

- Every Magento install the test suites perform ignores exactly those two advisory IDs, and only for Magento 2.4.7 and 2.4.8, alongside the existing 2.4.7 flysystem exception (`PKSA-w9tt-7782-78jx`). With them ignored, Composer resolves jwt-framework 3.4.13, which carries none of the other advisories. Every other advisory, on every version, keeps blocking.
- This covers the CI unit job (`.github/workflows/test.yml`) and `scripts/install-magento.sh` (CI integration/e2e and the local install targets).
- The comment on each install path names the advisories, why ignoring them is safe for a throwaway test install, and the exit condition: remove them once Adobe ships 2.4.7 and 2.4.8 patches on jwt-framework 4, or when those versions leave the matrix.
- Developer docs (`README.md` CI paragraph, `docs/INTEGRATION_TESTS.md` install steps) describe the exceptions.

## Capabilities

### New Capabilities

_None._

### Modified Capabilities

_None._ This is test infrastructure only, with no change to extension behavior, so the change sets `skip_specs: true`.

## Non-goals

- **Dropping 2.4.7 or 2.4.8 from the matrix.** Both are supported by Adobe and run by merchants; 2.4.7 is the matrix's PHP 8.2 / PHPUnit 9.5 row and 2.4.8 its PHPUnit 10.5 row.
- **Turning off advisory blocking**, or ignoring the whole `web-token/jwt-framework` package. Either would hide future advisories.
- **Changing what merchants install.** jwt-framework is Magento core's dependency; the extension neither requires nor pins it.
- **Merchant documentation.** A merchant store already has jwt-framework locked, so a partial `composer require` or update of the extension leaves it untouched, as with flysystem.

## Store-scoping implications

None. No runtime code, configuration or store resolution changes.

## Impact

- `.github/workflows/test.yml`: the unit job's *Install Magento codebase* step.
- `scripts/install-magento.sh`: the advisory exception before `composer update`.
- `README.md`, `docs/INTEGRATION_TESTS.md`: developer documentation.
- No production code, tests or release artifacts change. The Marketplace zip excludes `scripts/` and `.github/`.
