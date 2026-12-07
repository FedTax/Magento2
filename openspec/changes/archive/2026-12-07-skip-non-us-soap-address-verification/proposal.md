# Proposal

## Why

`Observer\Sales\Address` verifies the lookup destination on two events, `taxcloud_lookup_before` (V1 SOAP request shape) and `taxcloud_rest_lookup_before` (V3 cart payload). The V3 path skips any destination outside the US, because TaxCloud verifies US addresses only. The V1 path (`Address.php:114-131`) has no such check. It sends whatever destination it is given to `verifyAddress()`.

The extension itself never hands the V1 path a non-US address: `Model/Api.php:335` returns before the dispatch at `:405`. The event is documented in `docs/extending.md`, though, so third-party code can dispatch it, and nothing stops a non-US destination there. Each such call is a verification that can never succeed. The failure cache caps it at about one call per address per store per hour, but it is still wasted, and possibly billed (v1 metering is unknown, DEV-10756). Found in the INT-1618 Magento audit, item 3.

## What Changes

- On the V1 path of `Address::execute()`, before the estimate-address check, the observer returns without verifying when:
  - the destination carries a `Country` key that is not `US` (the Canadian V1 shape built by `RequestBuilder::buildCanadianDestination()`), or
  - the event carries an `address` context object and its `getCountryId()` is not `US`.
- A destination with no `Country` key and no `address` context is verified as today, since there is nothing to tell its country by.
- The skip is logged at debug level, as on the V3 path. Whether both paths share one US check is decided in design.
- Unit tests in `Test/Unit/Observer/Sales/AddressTest.php`:
  - a V1 destination with `Country => 'CA'` never calls `verifyAddress()`, and params stay unchanged;
  - a US-shaped V1 destination whose event `address` is non-US never calls `verifyAddress()`;
  - a US V1 destination (no `Country` key, US event `address`) is still verified.
- A CHANGELOG entry under `## Unreleased`, promoted to the next version heading when it is released.

## Non-goals

- Changing which destinations the V3 path verifies. It already skips non-US destinations; it only gains the same debug log line.
- Changing anything the extension's own lookups do. They reach the V1 path only with US destinations, carry no `Country` key and have a US `address`, so they are verified exactly as before.
- Detecting the country of a V1 destination that has neither a `Country` key nor an `address` context, such as by ZIP format.
- Changing what happens after a verification, or the failure cache.
- Merchant documentation. `docs/checkout.md` already says only a US shipping address is verified. `docs/extending.md` needs no change.
- Cutting a release. The change lands on the `1.6.4` branch and ships with the next release.

## Store scoping

No new setting or config read. The Enabled and Verify Address gates keep resolving against the quote's store from the event payload, and the new check reads only the event's own data. Nothing changes for store-scoped behavior.

## Capabilities

### New Capabilities
- `lookup-address-verification`: which lookup destinations the address observer verifies, on both the V1 SOAP request shape and the V3 cart payload.

### Modified Capabilities
- None. The V3 requirement in `rest-tax-operations` and the Canadian requirement in `canada-tax` stay as written. The new capability covers the transport-independent rule they each state part of.

## Impact

- `Observer/Sales/Address.php`: one shared US check, used on the V1 path and by the V3 cart loop.
- `Test/Unit/Observer/Sales/AddressTest.php`: four V1 tests and a debug-log assertion on the V3 non-US test, plus an optional `address` argument on the observer-argument helper. The tests use plain mocks only, so they run on PHPUnit 9.5, 10.5 and 12.5.
- `CHANGELOG.md`: an `## Unreleased` entry.
- No API, schema, config or dependency changes. Integration and e2e tests are not needed: the extension's own checkout cannot reach the changed path with a non-US address.
