# lookup-address-verification Specification

## Purpose
Defines which tax lookup destinations are sent for address verification before the lookup, so that a verification is only requested where TaxCloud can answer it: US addresses, on either the V1 SOAP or the V3 REST request.

## Requirements

### Requirement: Only US lookup destinations are address-verified

With Verify Address enabled for the quote's store, the destination of a tax lookup SHALL be sent for verification only when it is a US address. A destination known to be in any other country SHALL be left exactly as built, with no verification request, and the lookup SHALL proceed. This SHALL hold for the V1 SOAP request and the V3 REST cart payload alike, whichever code dispatched the lookup's before-event.

#### Scenario: V1 request with a non-US country on the destination
- **WHEN** a V1 lookup before-event carries a destination whose country is `CA`
- **THEN** no verification request is made, and the lookup request is left unchanged

#### Scenario: V1 request for a non-US quote address
- **WHEN** a V1 lookup before-event carries a US-shaped destination with no country, and the quote address in the event context is in a country other than the US
- **THEN** no verification request is made, and the lookup request is left unchanged

#### Scenario: V3 cart with a non-US destination
- **WHEN** a V3 lookup before-event carries a cart whose destination country is `CA`
- **THEN** no verification request is made for that cart, and its destination is sent as built

#### Scenario: US destination is still verified
- **WHEN** a V1 lookup before-event carries a destination with no country, and the quote address in the event context is in the US
- **THEN** the destination is sent for verification, and a verified result replaces it in the lookup request

### Requirement: A destination of unknown country is treated as US

When neither the destination nor the event context says which country a lookup destination is in, it SHALL be treated as a US address and verified as before. The extension's own lookups SHALL keep being verified exactly as before this capability existed.

#### Scenario: Third-party dispatch with no country information
- **WHEN** a V1 lookup before-event carries a destination with no country and no quote address in its context
- **THEN** the destination is sent for verification

### Requirement: A skipped non-US destination is logged

When a destination is not verified because it is outside the US, a debug-level log entry SHALL say that verification was skipped for a non-US destination.

#### Scenario: Debug log on skip
- **WHEN** a lookup destination is skipped because it is outside the US
- **THEN** the TaxCloud log records the skip at debug level
