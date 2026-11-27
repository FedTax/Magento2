## MODIFIED Requirements

### Requirement: Address verification executes over the v3 verify-address endpoint

For a REST-selected store, address verification SHALL submit the address parts to the v3 verify-address endpoint and return the normalized address in the same shape the SOAP implementation returns (Address1, Address2, City, State, Zip5, Zip4), so transport-unaware callers behave identically. Verification failures SHALL return false, leaving the caller's address unchanged. Verification outcomes, successes and failures, SHALL be remembered and cached as the `address-verification-cache` capability defines. In-lookup verification SHALL only be attempted for US destinations; a destination in any other country SHALL be left unchanged without a verification request.

#### Scenario: Verified address is normalized and cached
- **WHEN** an address is verified successfully on a REST-selected store
- **THEN** the normalized address is returned in the established shape and cached, and a repeat verification within the cache lifetime does not call the v3 API

#### Scenario: Unverifiable address returns false
- **WHEN** the v3 API cannot verify the address
- **THEN** the operation returns false, the original address remains in use, and the failure is remembered so the address is not sent again on the next totals pass

#### Scenario: Non-US destination is not verified
- **WHEN** a lookup with address verification enabled carries a Canadian destination
- **THEN** no verify-address request is made and the destination is sent as built

### Requirement: v3 errors and retries follow the established outcome semantics

REST operations SHALL map v3 HTTP outcomes onto the module's established error semantics: transport failures, 5xx responses, and rate-limit (429) responses are retryable per the existing retry policy for idempotent operations, except address verification, which is sent once without retry; other 4xx responses are terminal; an unauthorized response on a Bearer-authenticated call SHALL invalidate the cached token and retry once with a fresh token. Every failure SHALL be logged through the store-gated logger with credentials and tokens redacted, and advanced logging SHALL record request and response bodies at debug level.

#### Scenario: Rate-limited idempotent call retries
- **WHEN** a lookup receives a 429 response
- **THEN** the call is retried per the retry policy before reporting failure

#### Scenario: Revoked token retries once
- **WHEN** an operation authenticated with a cached Bearer token receives 401
- **THEN** the token cache for that scope is invalidated, a fresh token is exchanged, and the call is retried exactly once

#### Scenario: Terminal client error does not retry
- **WHEN** an operation receives a 422 validation error
- **THEN** the call is not retried and the response detail is logged

#### Scenario: Address verification is not retried
- **WHEN** a verify-address request receives a 503 response
- **THEN** it is not retried, verification returns false, and the lookup proceeds with the address as entered
