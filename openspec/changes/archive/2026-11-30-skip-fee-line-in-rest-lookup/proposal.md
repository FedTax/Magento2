# Proposal

## Why

On V3 REST, every tax lookup for a Colorado cart that carries the Retail Delivery Fee logs `v3 cart response line with unknown index N skipped`. TaxCloud echoes the fee line back in its answer; the REST response mapper finds no product for it and warns. The fee line is expected and its tax is already ignored, so no amount is wrong. But a warning on every Colorado checkout reads to merchants and support as a fault. The V1 SOAP handler already skips the fee line on purpose. Found while testing release 1.6.3 manually.

## What Changes

- The REST response mapper skips the fee line (the sentinel item id) silently, as the SOAP handler does. Any tax echoed on it stays ignored.
- A response line matching no request line is still logged as a warning.

## Capabilities

### Modified Capabilities
- `co-retail-delivery-fee`: "Fee stays out of sales tax" gains a scenario stating that the echoed fee line is not reported as an unknown line on REST.

## Store scoping

No configuration is read; the decision uses the response line's item id only.

## Impact

`Model/Gateway/Rest/RestResponseMapper.php`, its unit test, and a REST integration test pricing a Colorado cart. No change to any amount, request or setting. No docs change: the merchant docs do not quote this warning.
