# Design

## Context

`Observer\Sales\Address` runs on the lookup before-events (`taxcloud_lookup_before`, `taxcloud_rest_lookup_before`) and calls `verifyAddress()` on the store's gateway. Both gateways checked `ResultCache::getAddress()` under the request as built, called TaxCloud with one retry, and saved only successes. Magento collects totals several times per checkout (estimate-shipping-methods, totals-information, shipping-information, payment-information, place order, quote saves), and each pass is one call to `lookupTaxes()`.

## Decisions

### D1. Outcomes live in `ResultCache`, with an in-memory layer

`ResultCache` is a DI singleton already used by both gateways, so one in-memory list serves SOAP and REST alike. The list is checked before the persistent cache and is filled on every save and on every persistent hit. It works when Cache Lifetime is 0 (where `get()`/`save()` do nothing) and when the cache type is disabled (Magento turns loads and saves into no-ops). That respects "every change is reflected immediately" across requests while stopping repeats within one.

The list is capped at 50 entries and drops the oldest, because cron and queue consumers keep the instance alive.

### D2. Two kinds of failure

| Kind | Examples | Memory | Cache |
|---|---|---|---|
| Definitive | SOAP `ErrNumber` ≠ 0; REST 4xx except 401/403/429; REST 2xx without address fields | yes | min(Cache Lifetime, 3600 s) |
| Transient | transport error or timeout, SOAP fault, no SOAP client, malformed SOAP response, REST 5xx/429/401/403 | yes | no |

A definitive failure is a property of the address, so later requests can reuse it. The one-hour cap bounds the cost of a TaxCloud-side fix. A customer who corrects a typo produces a different key and is verified at once. Credential and server failures are not properties of the address and must not outlive the request.

A failure is stored as `['taxcloud_unverifiable' => true]`, because `ResultCache::get()` reads an empty value as a miss. `getVerification()` returns the verified array, `false` for a remembered failure, or `null` for nothing remembered.

### D3. Key: store, transport, account, normalized address as entered

`CacheKeyBuilder::forVerification($transport, $account, $address, $storeId)` hashes a versioned JSON of those parts. The address fields (Address1, Address2, City, State, Zip5, Zip4, Country, PostalCode) are trimmed, have runs of whitespace collapsed and are upper-cased. The account is the API login ID on SOAP and the connection ID on REST. Secret keys are never part of the key, and the hash keeps the account out of cache storage keys. The key uses the `taxcloud_address_` prefix and `taxcloud_address` tag as before, so **Flush TaxCloud cache** still clears it.

The key is computed from the gateway's input address, before `taxcloud_verify_address_before` / `taxcloud_rest_verify_address_before`, and used for both read and save. An observer that edits the request no longer breaks reuse. The before-event still fires only on live calls, so its meaning is unchanged.

Store objects and store ids map to the same key (`StoreInterface::getId()`).

### D4. No retry for verification

`callSoapWithRetry(..., 0)` and `executeForResponse(..., 0)`. The lookup proceeds unverified on failure, so a retry only doubles the calls during an outage. Other operations keep their retry policy.

### D5. Logging

- `Using cached verifyAddress failure: this address could not be verified earlier, using it as entered`
- `Caching verifyAddress failure for N s` (definitive, cache on)
- `Remembering verifyAddress failure for the rest of this request` (transient, or cache off)

A cached success keeps logging `Using Cache`.

## Risks / Trade-offs

- The key change makes old success entries unreachable. Each address is verified once more after updating. The old entries expire with their TTL.
- Custom code calling `ResultCache::getAddress()`/`saveAddress()` or `CacheKeyBuilder::forAddress()` breaks. These are internal helpers; the CHANGELOG names the replacements.
- The REST classification depends on how v3 verify-address answers an address it cannot verify. The existing fixtures use 422 and `{}`; both are definitive. A 2xx with partial fields is mapped by `RestResponseMapper::mapVerifiedAddress()` as before.
