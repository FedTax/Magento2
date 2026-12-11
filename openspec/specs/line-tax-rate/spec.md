# line-tax-rate Specification

## Purpose
Defines the tax percent recorded on each taxed quote and order line, so that it is the rate TaxCloud applied rather than one worked out from the rounded tax amount, and the order filed with TaxCloud carries the same rate.

## Requirements

### Requirement: A taxed line records TaxCloud's rate as its tax percent
When a V3 REST lookup answers a cart line with a rate, the TaxCloud tax collector SHALL record that rate as the line's tax percent on the quote item and on its tax details, rounded to four decimals of a percent, so that Magento copies it to the order item. This SHALL apply to product lines and to shipping. The rate SHALL be used only when the line's tax amount is above zero and the rate is a fraction greater than 0 and less than 1. Tax amounts SHALL NOT be affected.

#### Scenario: Rounded tax no longer skews the percent
- **WHEN** TaxCloud answers a $42.87 line with tax $3.00 and rate 0.07
- **THEN** the quote item and its tax details record a tax percent of 7, not 6.998, and the order item placed from the cart records 7

#### Scenario: Four decimals are kept
- **WHEN** TaxCloud answers a line with rate 0.08875
- **THEN** the line records a tax percent of 8.875

#### Scenario: Shipping records TaxCloud's shipping rate
- **WHEN** TaxCloud answers the shipping line of $7.99 with tax $0.58 and rate 0.0725
- **THEN** the shipping tax details record a tax percent of 7.25, not 7.259

#### Scenario: An untaxed line records zero
- **WHEN** a line's tax amount is zero, as for a product with tax class None, whatever rate TaxCloud answered
- **THEN** the line records a tax percent of 0

#### Scenario: A rate that is not a fraction is ignored
- **WHEN** a line's rate is 0, negative, or 1 or more
- **THEN** the line records the percent worked out from its tax and row total

### Requirement: Without a TaxCloud rate the percent is worked out from the amount
A line with no usable TaxCloud rate SHALL record its tax divided by its row total, as a percent rounded to three decimals, or 0 when the row total is zero. This SHALL apply on V1 SOAP, when Magento's fallback rates priced the cart, when a cached answer holds no rate for the line, and to a shipping amount built from shipping lines with different rates.

#### Scenario: V1 SOAP
- **WHEN** a store on V1 SOAP prices a $42.87 line taxed $3.00
- **THEN** the line records 6.998

#### Scenario: One line without a rate
- **WHEN** a V3 REST answer gives one line a rate and another line none
- **THEN** the first records TaxCloud's rate and the second the worked-out percent

### Requirement: A dynamic bundle records its selections' shared rate
A dynamic-price bundle's parent line, whose tax is the sum of its selections' tax, SHALL record the rate its selections share when every selection has a rate and all are equal. Otherwise it SHALL record the percent worked out from its tax and row total. Each selection SHALL record its own rate.

#### Scenario: Selections share a rate
- **WHEN** both selections of a $20 bundle are taxed at rate 0.0725 ($0.73 each)
- **THEN** the bundle line records 7.25, not 7.3

#### Scenario: Selections taxed at different rates
- **WHEN** one selection is taxed at 0.0725 and the other at 0.06
- **THEN** the bundle line records the percent worked out from its total tax and row total

### Requirement: The filed order carries TaxCloud's rate on item lines
A v3 order filed with TaxCloud SHALL carry each item line's rate as the tax percent recorded on the order item divided by 100, which for a line priced over V3 REST is TaxCloud's rate. The shipping line SHALL carry its tax divided by its amount, because Magento records no tax percent for an order's shipping.

#### Scenario: Four-decimal rate is filed as TaxCloud returned it
- **WHEN** an order item recorded a tax percent of 8.875
- **THEN** the filed line's rate is 0.08875
