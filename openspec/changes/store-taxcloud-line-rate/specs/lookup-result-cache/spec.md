## ADDED Requirements

### Requirement: A cached lookup result keeps TaxCloud's rates
A cached lookup result SHALL keep the rate TaxCloud returned for each product line, by line position like the amounts, and the shipping rate, so that a cart priced from the cache records the same tax percent as one priced live. An entry that holds amounts but no rates SHALL still be served: its lines record the percent worked out from their amounts. An unreadable rate SHALL be ignored on its own and SHALL NOT make the entry a miss or a rate of zero.

#### Scenario: Cached answer under different line labels
- **WHEN** a V3 REST answer with rate 0.0725 for its only line is cached, and the same cart is priced again with that line carrying a different internal label
- **THEN** the cached result gives the line rate 0.0725 under its new label, and shipping its cached rate

#### Scenario: Entry without rates
- **WHEN** a lookup finds a cache entry that holds amounts by line position but no rates, as one written by V1 SOAP or by an earlier version of the extension
- **THEN** the cached amounts are used without calling TaxCloud, and each line records the percent worked out from its amount

#### Scenario: Unreadable rate
- **WHEN** a cache entry holds a rate that is not a number for one line
- **THEN** that line has no rate, the other lines keep theirs, and the entry is still served
