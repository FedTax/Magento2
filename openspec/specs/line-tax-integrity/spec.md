# line-tax-integrity Specification

## Purpose
Keeps each cart line's TaxCloud tax attached to that line alone, and makes a line or order whose tax does not add up visible in the TaxCloud log instead of silent.

## Requirements

### Requirement: Every cart line is priced under its own label
Before the TaxCloud tax collector builds a cart's tax details, every cart item Magento will price SHALL carry a tax-calculation label no other item in the cart holds. An item that shares its label with an earlier item, or has none, SHALL be given an unused label, and a shared label SHALL be logged as a warning naming the quote and the items' IDs and SKUs.

#### Scenario: Two items share a label
- **WHEN** a cart holds two distinct items that both carry the label `sequence-1`
- **THEN** the first keeps `sequence-1`, the second is given a label no item holds, each line receives its own looked-up tax, and a warning names both items

#### Scenario: An item added mid-pricing has no label
- **WHEN** a cart item has no label yet while the other items hold `sequence-1` and `sequence-2`
- **THEN** it is given a label other than those two before pricing, and no warning is logged

#### Scenario: Labels are already unique
- **WHEN** every item in the cart holds a distinct label
- **THEN** no label is changed and nothing is logged

### Requirement: A line left without tax is reported
After the collector applies the lookup, a top-level cart item that is not deleted and received no tax from the collector in that pass SHALL be logged as a warning naming the quote, the item and its SKU. The item's amounts SHALL NOT be changed.

#### Scenario: One line is missing from the tax details
- **WHEN** a cart has two items and the tax details only contain the first
- **THEN** a warning names the second item and its SKU

### Requirement: Implausible line tax is reported
The collector SHALL log as critical any line whose tax exceeds 16% of its row total after discount by more than two cents, or that carries more than two cents of tax on a row total of zero or less after discount, together with every line's label, SKU, price, quantity and tax and where the tax came from: a live TaxCloud lookup, the cached TaxCloud answer, the Magento fallback, or no lookup. Amounts SHALL NOT be changed.

#### Scenario: A line taxed three times over
- **WHEN** a $27.30 line receives $8.03 of tax
- **THEN** a critical line names it with a 29.41% effective rate, lists every line of the cart and states the tax source

#### Scenario: Ordinary rates are not reported
- **WHEN** every line's tax is at most 16% of its discounted row total, or above it by two cents or less (a $0.05 line taxed $0.01)
- **THEN** no critical line is logged

### Requirement: Each lookup's line tax is summarised
Each time the collector applies a lookup that priced at least one product line, it SHALL log one line at info level (written under Basic logging) listing, for each product line, its label, SKU, price × quantity and tax, then the shipping tax and the tax source. It SHALL NOT include customer or address details.

#### Scenario: Cached answer
- **WHEN** a cart of two lines is priced from the cached TaxCloud answer
- **THEN** the log has one line naming both lines' SKUs and tax and the source `cache`

### Requirement: An order whose tax does not add up is reported at placement
When an order is placed in a store with TaxCloud enabled and the TaxCloud collector priced its cart, the sum of its lines' tax plus shipping tax SHALL be compared with the order's tax. A difference of more than one cent SHALL be logged as critical with both sums and the order and quote IDs. Dynamic-price bundle parents (whose tax is their children's), configurable children and the Colorado Retail Delivery Fee SHALL NOT be counted. Orders carrying Fixed Product Tax SHALL be skipped.

#### Scenario: Lines add up
- **WHEN** an order's lines carry $2.68 and $2.68 of tax, shipping tax is $0.50 and the order's tax is $5.86
- **THEN** nothing is logged

#### Scenario: Order tax exceeds its lines
- **WHEN** an order's lines and shipping carry $5.36 of tax and the order's tax is $16.06
- **THEN** a critical line names the order, both sums and the $10.70 difference

#### Scenario: Store with TaxCloud off
- **WHEN** the order's own store has TaxCloud disabled
- **THEN** no comparison is made
