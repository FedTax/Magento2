# credit-memo-returns Specification

## Purpose
Defines what a Magento credit memo reports to TaxCloud as a return, on both the V1 SOAP and the V3 REST APIs, so that TaxCloud returns exactly the tax Magento refunded: the refunded lines only, never an adjustment.

## Requirements

### Requirement: A return reports only the lines the credit memo refunds
A credit memo SHALL be reported to TaxCloud as the product lines it refunds (at their refunded quantities), the shipping it refunds, and — when the memo carries it — the Colorado Retail Delivery Fee line. An Adjustment Refund or Adjustment Fee on the memo SHALL NOT be reported in any form: it SHALL NOT add lines, change quantities, or turn the return into a full return. This SHALL hold on both APIs.

#### Scenario: Items plus an Adjustment Refund
- **WHEN** a credit memo refunds one unit of a product and also carries an Adjustment Refund
- **THEN** the return names that product at quantity 1 and nothing else, and no line carries a fractional quantity derived from the adjustment

#### Scenario: Items plus an Adjustment Fee
- **WHEN** a credit memo refunds items and carries an Adjustment Fee
- **THEN** the return names the refunded items at their refunded quantities, unaffected by the fee

#### Scenario: Shipping plus an adjustment
- **WHEN** a credit memo refunds shipping only and carries an Adjustment Refund
- **THEN** the return names the shipping line at the refunded shipping amount and nothing else

### Requirement: An adjustment-only credit memo reports nothing
A credit memo that refunds no item quantity, no shipping and no Colorado Retail Delivery Fee, and is not a tax-only refund, SHALL send no return to TaxCloud and SHALL report success. It SHALL NOT be sent as an empty item list, which TaxCloud reads as a return of the whole order. Repeating such a memo on the same order SHALL never return tax.

#### Scenario: Adjustment Refund alone
- **WHEN** a credit memo has every item quantity at zero, no shipping, and an Adjustment Refund of $10
- **THEN** no return is sent to TaxCloud on either API, and the refund is logged as having nothing to report

#### Scenario: Adjustment as large as the remaining order
- **WHEN** an adjustment-only credit memo's Adjustment Refund equals or exceeds everything left unrefunded on the order
- **THEN** no return is sent; the order is not fully returned in TaxCloud

#### Scenario: Repeated adjustment memos
- **WHEN** several adjustment-only credit memos are issued for the same order
- **THEN** none of them sends a return

### Requirement: A tax-only refund returns the order and re-files it as exempt
An item-less credit memo with no shipping whose grand total is within $0.02 of the order's tax SHALL be treated as a refund of the tax alone: the order SHALL be returned in full in TaxCloud and then re-filed as an exempt order under a distinct order identifier, on both APIs.

#### Scenario: Refunding exactly the tax
- **WHEN** an item-less credit memo's Adjustment Refund equals the order's tax
- **THEN** the order is returned in full in TaxCloud and re-filed as exempt

### Requirement: A fee-only trailing memo reverses the fee alone
An item-less credit memo carrying the Colorado Retail Delivery Fee — granted when the order's items were already fully refunded by earlier memos — SHALL reverse the fee line alone in TaxCloud, on both APIs. It SHALL NOT be sent as a full return, and SHALL NOT return shipping the memo does not refund.

#### Scenario: Fee refunded after the items
- **WHEN** an order charged the fee has had all its items refunded without the fee, and a further item-less credit memo refunds the fee
- **THEN** the return sent to TaxCloud names the fee line only, once
