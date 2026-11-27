## MODIFIED Requirements

### Requirement: Estimates never reach order-side operations

The estimate placeholder SHALL only ever appear in quote lookups. Every order-side operation that reports a destination to TaxCloud — capture, exempt re-create, refunds, cancellation reversal and order details — SHALL build its destination from the order's real address or from the destination its cart was priced at, and SHALL NOT substitute the placeholder for a missing street or city. On V1 SOAP, where a capture files the cart's latest lookup, an estimate lookup SHALL NOT remain the cart's latest lookup once the cart is priced with a complete address, even when that pricing is answered from the cache.

#### Scenario: Order with a missing city is not filed with a placeholder
- **WHEN** an order whose resolved destination address has no city is captured
- **THEN** the order payload does not contain the `ESTIMATE` placeholder

#### Scenario: Checkout replaces the estimate
- **WHEN** a quote that was priced as an estimate is later totalled with a complete shipping address
- **THEN** the lookup is sent with the real street and city, not the placeholder, and its result replaces the estimate

#### Scenario: Checkout replaces the estimate from the cache
- **WHEN** a V1 quote is priced at its complete address, then as an estimate, then at the complete address again while that answer is still cached
- **THEN** the complete-address lookup is sent to TaxCloud again, so the estimate is not what the order's capture files
