# lookup-capture-agreement Specification

## Purpose
Defines how TaxCloud comes to file, for each order, the tax and the destination Magento charged it at: on V1 SOAP, where a capture files the cart's latest lookup, and on V3 REST, where the order carries its own destination.

## Requirements

### Requirement: A V1 capture files the lookup the order was charged
On a V1 SOAP store, a cached lookup answer SHALL be applied only while that lookup is the latest one TaxCloud received for the cart, because a V1 capture names only the cart and TaxCloud files the latest lookup it received for it. When a cached answer is not the cart's latest lookup, the lookup SHALL be sent to TaxCloud again, making it the latest. If that lookup fails, the cached TaxCloud answer SHALL still be charged, and a warning SHALL be logged.

#### Scenario: An estimate sent after the full address does not get filed
- **WHEN** a cart is priced live at its verified address, then live as an estimate at the ZIP5, then at the verified address again (whose answer is still cached), and the order is placed and captured
- **THEN** the verified-address lookup is sent to TaxCloud again before capture, the last lookup TaxCloud receives for the cart before the capture is the verified one, and the order is charged that lookup's tax

#### Scenario: An unchanged cart is still answered from the cache
- **WHEN** a cart is priced again with exactly the lookup TaxCloud last received for it
- **THEN** the cached answer is applied without calling TaxCloud

#### Scenario: The fresh lookup fails
- **WHEN** a cached answer is not the cart's latest lookup and the lookup sent to replace it fails
- **THEN** the cached TaxCloud answer is charged, not Magento's tax rates or zero, and a warning is logged

#### Scenario: No record of the cart's latest lookup
- **WHEN** a cached answer exists but there is no record of which lookup TaxCloud last received for the cart (expired or flushed)
- **THEN** the lookup is sent to TaxCloud

### Requirement: An order remembers the destination its cart was taxed at
Every pricing SHALL record, for the quote it prices, the destination it sent to TaxCloud after address verification, whether the answer came from TaxCloud or from the cache. An estimate placeholder destination SHALL never be recorded; a pricing that sends one, or that sends nothing, SHALL leave no destination recorded. When the quote becomes an order, the destination recorded by its last pricing SHALL be stored on the order.

#### Scenario: Verified destination reaches the order
- **WHEN** a cart is priced with Verify Address on and the order is placed
- **THEN** the order stores the verified destination, ZIP+4 included

#### Scenario: Estimate is not stored
- **WHEN** the last pricing of a quote was an estimate
- **THEN** no destination is stored on the order

### Requirement: Order-side requests file the order at the destination it was taxed at
Requests that report an order's destination to TaxCloud — the V3 order capture and the exempt re-create on both transports — SHALL use the destination stored on the order. For an order without one, the order's own address SHALL be used, verified first when Verify Address is on for the order's store and the address is in the US; a failed verification SHALL leave the address as entered.

#### Scenario: V3 capture at the taxed destination
- **WHEN** a V3 order whose cart was priced at a verified ZIP+4 is captured
- **THEN** the v3 order carries the destination the cart was priced at, not the ZIP5 the customer typed

#### Scenario: Order without a stored destination
- **WHEN** an order placed before destinations were stored is captured on a V3 store with Verify Address on
- **THEN** its address is verified and the verified destination is filed

#### Scenario: Verify Address off
- **WHEN** an order without a stored destination is captured on a store with Verify Address off
- **THEN** its address is filed as entered, without a verification request

### Requirement: The log shows which lookup and destination were used
The log SHALL record when a cached answer is looked up again because it was not the cart's latest lookup, when a cached answer is kept after that lookup failed, when an order's destination is the one its cart was taxed at, and when an order's address is verified because no destination was stored.

#### Scenario: Re-lookup is visible
- **WHEN** a cached answer is looked up again because TaxCloud holds a different lookup for the cart
- **THEN** the log for that lookup says so
