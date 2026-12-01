## MODIFIED Requirements

### Requirement: Reporting operations follow the stored outcome

Only orders whose outcome is *Report* SHALL be captured, refunded or cancelled in TaxCloud. Orders whose outcome is *Calculate only* or *Skip TaxCloud* SHALL never cause a TaxCloud capture, return or cancellation call, and SHALL be left without a recorded capture.

#### Scenario: Refund of a non-reported order
- **WHEN** a credit memo is created for an order whose outcome is *Calculate only*
- **THEN** no TaxCloud return is sent, and the reason is logged naming the order's number

#### Scenario: Cancellation of a non-reported order
- **WHEN** an order whose outcome is *Skip TaxCloud* is cancelled
- **THEN** no TaxCloud cancellation is sent
