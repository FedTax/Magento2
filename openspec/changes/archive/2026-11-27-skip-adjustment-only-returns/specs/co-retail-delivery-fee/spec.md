## MODIFIED Requirements

### Requirement: Fee is refunded only on full returns

On a full return or cancellation of an order that was charged the fee, the fee SHALL be refundable to the customer and SHALL be reversed in TaxCloud so it is not remitted. On a partial return (some items returned, the delivery having occurred), the fee SHALL NOT be refunded and SHALL NOT be reversed in TaxCloud. When every item has been refunded without the fee, the fee SHALL be refundable on a following item-less credit memo, and that memo SHALL reverse the fee line alone in TaxCloud.

#### Scenario: Full return reverses the fee
- **WHEN** a credit memo returns all items of an order charged the fee
- **THEN** the credit memo includes the fee amount and the TaxCloud reversal includes the fee

#### Scenario: Partial return keeps the fee
- **WHEN** a credit memo returns a strict subset of an order's items
- **THEN** the credit memo excludes the fee amount and the TaxCloud reversal does not touch the fee

#### Scenario: Trailing memo reverses the fee alone
- **WHEN** every item of an order charged the fee was refunded by earlier credit memos that did not carry the fee, and an item-less credit memo then refunds the fee
- **THEN** the TaxCloud reversal names the fee line once and nothing else, on both APIs
