## MODIFIED Requirements

### Requirement: An order is filed against the address it was quoted against

The address an order's destination is resolved from when it is filed SHALL be the same address the destination was resolved from when its cart was priced. A sale SHALL NOT be quoted against one address and filed against another, because the tax the customer paid would then not match the tax the filed order accounts for.

Where address verification is enabled it normalises the destination sent with a lookup (case, street, ZIP+4). The order SHALL be filed at that same normalised destination: the one its cart was priced at, stored on the order when it is placed (see the `lookup-capture-agreement` capability). An order without a stored destination SHALL be filed at its own address, verified the same way when verification is enabled.

#### Scenario: Digital-only sale agrees end to end
- **WHEN** a digital-only cart is priced and the resulting order is captured
- **THEN** both the lookup and the capture are sourced to the billing address

#### Scenario: Mixed sale agrees end to end
- **WHEN** a cart holding both shippable and non-shippable lines is priced and the resulting order is captured
- **THEN** both the lookup and the capture are sourced to the shipping address

#### Scenario: Verified destination agrees end to end
- **WHEN** a cart is priced with Verify Address on, at a ZIP+4 the customer did not type, and the resulting order is captured on V3
- **THEN** the capture carries the same verified destination as the lookup
