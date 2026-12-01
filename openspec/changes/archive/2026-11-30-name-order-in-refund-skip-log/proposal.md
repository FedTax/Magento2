# Proposal

## Why

When a credit memo is created for an order a rule keeps from TaxCloud (*Calculate only* or *Skip TaxCloud*), the log line reads `Skipping returnOrder for creditmemo  (outcome: …)` with the number blank: the refund observer runs before Magento assigns the credit memo its number. Found while testing release 1.6.3 manually. The line then names nothing a merchant or support can look up.

## What Changes

- The skip line names the order instead: `Skipping returnOrder for order <number> (outcome: …)`, matching the capture skip line and the other refund outcome lines, which already name the order.

## Capabilities

### Modified Capabilities
- `order-processing-rules`: the refund-of-a-non-reported-order scenario states that the logged reason names the order.

## Store scoping

No configuration is read; the order is the credit memo's own.

## Impact

`Observer/Sales/Refund.php` (one log message) and its unit test. No behavior change and no docs change: the merchant docs do not quote this line.
