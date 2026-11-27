## REMOVED Requirements

### Requirement: Lookup, capture and refund describe the same order

**Reason**: It required an adjustment-only refund to distribute over the filed lines. Adjustment-only credit memos no longer produce a refund (see `credit-memo-returns`); replaced by the requirement below without that clause.

**Migration**: None. No configuration or data changes; the behavior applies on update.

## ADDED Requirements

### Requirement: Lookup, capture and refund name the same items

The payloads built for one order SHALL name the same items: the lines reported at lookup, the lines filed at capture, and the lines referenced by a refund or cancellation. Each is built from a different source — the quote, the order's visible items, the credit memo's items — and each stores composites differently, so agreement SHALL be treated as a property to verify rather than an assumption.

A refund SHALL reference at most one entry per item reference, and SHALL reference only items the order filed.

#### Scenario: A refund names the goods the order filed
- **WHEN** an order containing any composite product is refunded in full
- **THEN** the refund references exactly the item references the order was filed under, at the quantities the order reported

#### Scenario: A cancellation reverses what was reported
- **WHEN** a captured order containing a composite product is cancelled
- **THEN** the reversal names the same items the lookup reported

#### Scenario: A partial refund returns proportional quantities
- **WHEN** half of a composite order is refunded
- **THEN** each referenced line comes back at half the quantity the order reported for it
