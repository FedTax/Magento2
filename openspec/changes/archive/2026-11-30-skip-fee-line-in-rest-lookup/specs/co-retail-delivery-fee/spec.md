## MODIFIED Requirements

### Requirement: Fee stays out of sales tax

Any tax returned by TaxCloud against the fee line SHALL be ignored and SHALL NOT be attributed to any product or shipping line. The fee SHALL NOT be included in the quote's or order's tax amount; it SHALL be its own total, distinct from tax, shipping, and product totals, and SHALL be included in the grand total and in authorized/captured payment amounts.

#### Scenario: Fee excluded from tax total
- **WHEN** totals are collected for an eligible quote
- **THEN** the tax total equals the tax on products and shipping only, and the grand total includes the fee as a separate addend

#### Scenario: Echoed fee line does not pollute item tax
- **WHEN** the lookup response includes the fee line among its response lines
- **THEN** no product or shipping line's tax amount is affected by it

#### Scenario: Echoed fee line is not reported as unknown
- **WHEN** a V3 REST lookup response includes the fee line among its response lines
- **THEN** the line is skipped without a warning, as on V1 SOAP, and a response line matching no request line is still logged as a warning
