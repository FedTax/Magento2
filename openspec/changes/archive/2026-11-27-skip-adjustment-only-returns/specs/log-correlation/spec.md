## MODIFIED Requirements

### Requirement: Capture and refund outcomes are logged
Every capture and refund attempt SHALL end with an info record stating that the order was captured, or the refund recorded, in TaxCloud, or a warning stating that it was not, naming the order increment id. A refund that had nothing to report to TaxCloud SHALL instead end with an info record saying so and giving the reason, and SHALL NOT claim that the refund was recorded.

#### Scenario: Failed capture
- **WHEN** TaxCloud rejects a capture
- **THEN** the log records the rejection and a warning that the order was not captured in TaxCloud

#### Scenario: Refund with nothing to report
- **WHEN** a credit memo refunds only an adjustment, so nothing is sent to TaxCloud
- **THEN** the log ends with an info record naming the order and stating that nothing was reported to TaxCloud and why, not that the refund was recorded
