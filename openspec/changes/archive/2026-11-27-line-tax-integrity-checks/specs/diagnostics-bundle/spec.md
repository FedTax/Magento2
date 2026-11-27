# Spec Delta

## ADDED Requirements

### Requirement: The order section shows how the order's tax adds up
`order.json` SHALL record the order's Magento applied-tax rows (rates and per-item rows) and line tax checks: each line's effective rate, lines whose tax exceeds 16% of their row total after discount by more than two cents, or that carry more than two cents of tax on a zero total, and whether the lines' tax plus shipping tax matches the order's tax. `summary.md` SHALL warn on a rate outlier, on a total mismatch, and on applied-tax rows when no order rule skipped TaxCloud.

#### Scenario: Line taxed above the ceiling
- **WHEN** an exported order has a $27.30 line carrying $8.03 of tax
- **THEN** `order.json` lists the line as a rate outlier at 29.41% and the summary warns about it

#### Scenario: Magento's tax rules recorded rates
- **WHEN** an exported order has `sales_order_tax` rows and no order processing rule skipped TaxCloud for it
- **THEN** `order.json` lists the rows and the summary warns that part of the order's tax came from Magento's tax rules

#### Scenario: Everything adds up
- **WHEN** every line is under the ceiling, the lines and shipping add up to the order's tax and there are no applied-tax rows
- **THEN** the summary shows the checks as passed and raises no warning for them
