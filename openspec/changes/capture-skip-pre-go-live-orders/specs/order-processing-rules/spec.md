## MODIFIED Requirements

### Requirement: Orders placed before rules existed keep their previous behaviour

An order with no stored outcome — placed before this capability was installed — SHALL be reported or not according to its store view's *Report orders to TaxCloud* setting at the time each reporting operation runs, exactly as before. Rules SHALL never be applied to such an order retroactively.

Whether an order without an outcome predates this capability SHALL be decided by when it was placed, against the moment the installation began recording outcomes. On an installation that had reported orders to TaxCloud before that moment, it is the moment the installation was upgraded; on one that had never reported an order, no existing order qualifies. An order without an outcome placed after that moment was placed while TaxCloud was off for its store view, and SHALL NOT be reported.

#### Scenario: A legacy order on a reporting store view
- **WHEN** an order placed before the upgrade, on a store view set to *Yes*, is shipped after the upgrade
- **THEN** it is captured according to the store's capture trigger, regardless of which rules it would match

#### Scenario: An order placed while TaxCloud was off
- **WHEN** an order is placed after the installation began recording outcomes, on a store view with TaxCloud off, and TaxCloud is later turned on for that store view
- **THEN** the order is not reported to TaxCloud by any reporting operation, whatever the store view's *Report orders to TaxCloud* setting

#### Scenario: Existing orders on an installation that never reported
- **WHEN** the extension is installed, or upgraded on an installation that has never reported an order to TaxCloud, while the store holds orders placed earlier
- **THEN** none of those orders is reported to TaxCloud by any reporting operation after TaxCloud is turned on

### Requirement: Reporting operations follow the stored outcome

Only orders whose outcome is *Report* SHALL be captured, refunded or cancelled in TaxCloud. Orders whose outcome is *Calculate only* or *Skip TaxCloud* SHALL never cause a TaxCloud capture, return or cancellation call, and SHALL be left without a recorded capture. The same holds for an order placed while TaxCloud was off for its store view.

#### Scenario: Refund of a non-reported order
- **WHEN** a credit memo is created for an order whose outcome is *Calculate only*
- **THEN** no TaxCloud return is sent, and the reason is logged naming the order's number

#### Scenario: Cancellation of a non-reported order
- **WHEN** an order whose outcome is *Skip TaxCloud* is cancelled
- **THEN** no TaxCloud cancellation is sent

#### Scenario: Refund of an order placed before TaxCloud went live
- **WHEN** a credit memo is created for an order placed while TaxCloud was off for its store view
- **THEN** no TaxCloud return is sent, and the log names the order and says it was placed before TaxCloud was turned on for its store view
