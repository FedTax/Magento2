# Proposal

## Why

When TaxCloud cannot verify a shipping address, the extension verifies it again on every totals pass of the checkout, on both V1 SOAP and V3 REST. Only successful verifications are cached. Verification also runs before the lookup cache is checked, so a failing address costs a live verification even when the tax lookup itself is answered from the cache.

Field evidence (Magento audit GEN-10): one merchant's log showed 38 live VerifyAddress calls in a day, 28 of them errors; another reports 5–7 verifications per order; metered address verifications run 1.7–2.1 per live lookup across Magento merchants. A transport error or 5xx doubles each attempt through the single retry.

Two smaller defects sit in the same code:
- The REST cache key holds only the address, with no store or account, although the spec says verifications are cached per store.
- Both transports read the cache under the request as built and write it under the request after the `*_verify_address_before` observers ran. An observer that edits the request makes every verification a miss.

## What Changes

- Every verification outcome, success or failure, is remembered in memory for the rest of the request, also when Cache Lifetime is 0 or the TaxCloud cache type is disabled.
- A failure that says TaxCloud cannot verify the address (SOAP `ErrNumber` ≠ 0; REST 4xx other than 401/403/429; a 2xx response without address fields) is also cached for the Cache Lifetime, at most one hour.
- A passing failure (timeout, transport error, 5xx, 429, 401/403, no SOAP client) is remembered for the request only.
- Verification calls are no longer retried on either transport. The lookup goes ahead with the address as entered anyway.
- One cache key scheme for both transports: store, transport, TaxCloud account (API login ID or connection ID) and the address as entered, normalized for case and whitespace. Read and save use the same key, computed before the before-event.
- Distinct log lines for a cached failure and for how long a failure is kept.
- Unit tests, documentation and a CHANGELOG entry.

## Non-goals

- Changing what happens after a failure: the address stays as entered and the lookup proceeds, as today.
- Changing when verification runs (Verify Address setting, estimate addresses, non-US destinations).
- Retries of any other operation.
- Writing the verified address back to the quote or order.
- Making the lookup cache key independent of verification.

## Store scoping

Every outcome is keyed by the store the verification runs for (the quote's store, passed by the address observer). The Cache Lifetime that bounds a cached success or failure is read for that store, and the account in the key is that store's API login ID (SOAP) or connection ID (REST). A failure remembered for one store is never served to another.

## Capabilities

### New Capabilities
- `address-verification-cache`: how address verification outcomes are remembered and reused, on either transport.

### Modified Capabilities
- `rest-tax-operations`: the address verification requirement points to the new capability for caching, and the retry requirement exempts address verification.

## Impact

- `Model/Cache/ResultCache.php`: `getAddress()`/`saveAddress()` replaced by `getVerification()`, `saveVerification()` and `saveVerificationFailure()`, with an in-memory list of outcomes.
- `Model/Gateway/CacheKeyBuilder.php`: `forAddress()` replaced by `forVerification()`.
- `Model/Api.php`, `Model/Gateway/Rest/RestGateway.php`: `verifyAddress()` uses the new cache, classifies failures and calls without retry.
- Unit tests for the cache, the key builder and both gateways.
- `docs/clearing-the-cache.md`, `docs/settings.md`, `docs/checkout.md`, `CHANGELOG.md`.
- After updating, each cached verification is made once more (the key changed). No cache flush is needed.
