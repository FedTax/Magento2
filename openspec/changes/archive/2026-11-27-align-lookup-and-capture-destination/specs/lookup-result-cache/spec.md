## ADDED Requirements

### Requirement: A cached V1 answer is served only while it is the cart's latest lookup
On the V1 SOAP transport, a cache entry SHALL be served only when its lookup is the latest one TaxCloud received for the cart, as the `lookup-capture-agreement` capability defines. Otherwise the lookup SHALL be sent live and its result SHALL replace the entry. The record of a cart's latest lookup SHALL be kept per TaxCloud account and cart, for as long as the lookup's own cache entry, and SHALL be written by every live V1 lookup. V3 REST cache entries are unaffected.

#### Scenario: Entry for an earlier lookup of the cart
- **WHEN** a V1 cache entry exists for a lookup, but a different lookup of the same cart was sent live afterwards
- **THEN** the entry is not served; the lookup is sent live and becomes the cart's latest

#### Scenario: Caching off
- **WHEN** the store's Cache Lifetime is 0
- **THEN** nothing is recorded, and every lookup is sent live as before
