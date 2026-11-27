## MODIFIED Requirements

### Requirement: Every payload for an order derives item IDs the same way

The item ID SHALL be derived from the line's SKU alone, with no stored state, and SHALL be applied by every payload that names product lines:
- the tax lookup,
- the v3 order filed at capture,
- the return built from a credit memo,
- the full-order cart used for full returns and exempt re-creates.

A line with a long SKU SHALL therefore be named by the same item ID from lookup through refund.

#### Scenario: A long-SKU line is refunded under the ID it was sold under
- **WHEN** an order containing a line with a SKU longer than 50 characters is looked up, captured and then refunded
- **THEN** the lookup, the filed order and the refund all name that line by the same item ID

#### Scenario: Existing orders keep matching
- **WHEN** an order placed before this rule, whose SKUs all fit, is refunded
- **THEN** the refund names its lines by their unchanged SKUs, matching what TaxCloud recorded
