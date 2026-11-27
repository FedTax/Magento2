# Tasks

## 1. Remembered verification outcomes

- [x] 1.1 `CacheKeyBuilder::forVerification()`: key from store, transport, account and the normalized address as entered; replaces `forAddress()` (design D3). Verify with `CacheKeyBuilderTest`.
- [x] 1.2 `ResultCache`: in-memory list of outcomes capped at 50; `getVerification()` returning the verified array, false or null; `saveVerification()` for the Cache Lifetime; `saveVerificationFailure()` caching a definitive failure for min(Cache Lifetime, 3600) and holding a transient one in memory only; `getAddress()`/`saveAddress()` removed (design D1, D2). Verify with `ResultCacheTest`.

## 2. Both transports

- [x] 2.1 `Api::verifyAddress()` (V1 SOAP): read and save under the input address before the before-event; `ErrNumber` ≠ 0 is definitive; no client, SOAP fault and malformed response are transient; no retry; log lines (design D4, D5). Verify with `ApiTest` and `VerifyAddressTest`.
- [x] 2.2 `RestGateway::verifyAddress()` (V3 REST): the same, with 4xx except 401/403/429 and an unusable 2xx body as definitive, and 5xx/429/401/403 and transport errors as transient. Verify with `RestGatewayTest`, including a real `ResultCache` over five passes and per-store outcomes.
- [x] 2.3 Self-audit new and changed tests for PHPUnit 9.5/10.5/12.5 compatibility (no `addMethods`, `withConsecutive`, `at()`, `isType()`; data providers `public static` with annotation and attribute).

## 3. Integration coverage

- [x] 3.1 Propose integration coverage to the maintainer rather than adding it. (Approved 2026-11-27; e2e not wanted.)
- [x] 3.2 `Test/Integration/_files/soap_responses/verify_address_error.php` (ErrNumber 97) and `Test/Integration/Model/Tax/FailedAddressVerificationTest`: one quote priced three times with Cache Lifetime 0, on V1 SOAP and on V3 REST (verify-address answering 422); asserts one verification call and that every lookup carries the address as entered.
- [x] 3.3 `IntegrationTestCase`: evict the shared `ResultCache` with the SOAP and REST dependent types, so remembered outcomes never leak between tests.

## 4. Documentation and release notes

- [x] 4.1 Documentation check: `docs/clearing-the-cache.md` (table row, Cache Lifetime 0 and disabled cache type), `docs/settings.md` (Verify Address, Cache Lifetime), `docs/checkout.md` (Address verification), `docs/extending.md` (verify events fire only on a sent request). README: no developer-material change.
- [x] 4.2 CHANGELOG `## 1.6.3` entry: the fix, how it showed up, that old cached verifications are made once more and no flush is needed, and the replaced `ResultCache`/`CacheKeyBuilder` methods. The version bump ships with the first 1.6.3 commit.

## 5. Verification

- [x] 5.1 Run the unit suite, `make lint` and `make phpstan`; judge each by exit code and by a count of ERROR/WARNING lines.

## Workflow follow-up

- Run the integration suite from the main checkout once this commit is on the 1.6.3 branch.
