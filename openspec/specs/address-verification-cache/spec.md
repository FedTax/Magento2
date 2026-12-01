# address-verification-cache Specification

## Purpose
Defines how the outcome of a shipping address verification is remembered and reused, so an address is not sent to TaxCloud again on every totals pass of a checkout, on either the V1 SOAP or the V3 REST transport.

## Requirements

### Requirement: Verification outcomes are reused within a request
Within one request, an address SHALL be sent for verification at most once per store, transport and TaxCloud account, whatever the outcome. A later verification of the same address in that request SHALL return the remembered verified address, or false for a remembered failure, without calling TaxCloud. This SHALL hold when Cache Lifetime is 0 and when the TaxCloud cache type is disabled, on both V1 SOAP and V3 REST.

#### Scenario: Unverifiable address over several totals passes
- **WHEN** a checkout request collects totals several times for a cart whose shipping address TaxCloud cannot verify
- **THEN** one verification request is sent, every lookup is sent with the address as entered, and the later passes log that a cached failure was used

#### Scenario: Cache Lifetime 0
- **WHEN** Cache Lifetime is 0 for the quote's store and the same address is verified twice in one request
- **THEN** TaxCloud is called once and nothing is written to the cache

#### Scenario: Another address is unaffected
- **WHEN** one address fails verification and another address is verified in the same request
- **THEN** the second address is sent to TaxCloud and its result is used

### Requirement: Definitive failures are cached for at most an hour
A verification failure that states TaxCloud cannot verify the address SHALL be cached for the Cache Lifetime of the store, capped at 3600 seconds, and served as a failure to later requests without calling TaxCloud. Definitive failures are: a V1 SOAP response with a non-zero `ErrNumber`; a V3 REST response with a 4xx status other than 401, 403 or 429; and a V3 REST 2xx response without usable address fields.

#### Scenario: Unverifiable address on a later request
- **WHEN** TaxCloud answered that an address cannot be verified, and the same address is verified on a later request within the hour and within the Cache Lifetime
- **THEN** no verification request is sent and the address is used as entered

#### Scenario: Short Cache Lifetime
- **WHEN** Cache Lifetime is 300 seconds and a definitive failure is cached
- **THEN** the failure is kept for 300 seconds

### Requirement: Successful verifications are cached for the Cache Lifetime
A successful verification SHALL be cached for the full Cache Lifetime of the store. Nothing SHALL be written to the cache when Cache Lifetime is 0.

#### Scenario: Verified address on a later request
- **WHEN** an address was verified successfully and is verified again on a later request within the Cache Lifetime
- **THEN** the cached verified address is returned without calling TaxCloud

### Requirement: Transient failures are not cached
A verification failure that does not describe the address — a transport error or timeout, a SOAP fault, an unavailable SOAP client, a malformed SOAP response, or a V3 REST 5xx, 429, 401 or 403 response — SHALL be remembered for the rest of the request only, and SHALL NOT be written to the cache.

#### Scenario: TaxCloud unavailable
- **WHEN** a verification fails with a server error
- **THEN** the same request does not try that address again, and the next request does

### Requirement: Verification calls are not retried
An address verification request SHALL be sent once, without retry, on both transports, because the lookup proceeds with the address as entered when verification fails.

#### Scenario: SOAP fault
- **WHEN** the SOAP VerifyAddress call raises a fault
- **THEN** it is not repeated and verification returns false

### Requirement: Outcomes are keyed by store, transport, account and the address as entered
A verification outcome SHALL be keyed by the store it runs for, the transport, the TaxCloud account (V1 API login ID or V3 connection ID) and the address as passed to verification, before any `taxcloud_verify_address_before` or `taxcloud_rest_verify_address_before` observer edits the request. Address fields SHALL be compared ignoring case, surrounding whitespace and runs of inner whitespace. Secret keys SHALL NOT be part of the key.

#### Scenario: Same address on another store
- **WHEN** an address failed verification for one store and is verified for another store
- **THEN** a verification request is sent for the second store

#### Scenario: Observer edits the request
- **WHEN** an observer of the verify-address before-event changes the request, and the same address is verified again
- **THEN** the remembered outcome is used without calling TaxCloud

#### Scenario: Case and spacing differ
- **WHEN** an address is verified as `100 Main St` and later as ` 100  MAIN ST`
- **THEN** both share one outcome
