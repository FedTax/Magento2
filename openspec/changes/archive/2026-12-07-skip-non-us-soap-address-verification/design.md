# Design

## Context

`Observer\Sales\Address::execute()` branches on payload shape. A payload with an `items` array is a V3 cart request and goes to `verifyRestCarts()`, which skips any cart whose `countryCode` is not `US`. Anything else is treated as a V1 request: the observer skips estimate addresses, then sends `params['destination']` to the address gateway. See proposal.md for why the V1 path needs the same rule.

Two facts shape the check:

- A US V1 destination has no country key at all (`RequestBuilder::buildLookupDestination()`). Only the Canadian V1 shape (`RequestBuilder::buildCanadianDestination()`) carries `Country` and `PostalCode`. So the REST branch's `countryCode ?? 'US'` has no V1 equivalent for a non-US address that was built in the US shape.
- Both lookups pass the quote address as the event's `address` context (`Api.php:405`, `RestGateway.php:305`). A third-party dispatcher may not.

## Goals / Non-Goals

**Goals:**
- One rule for deciding that a destination is outside the US, used by both paths, with one debug log line.
- No change to which destinations the extension's own lookups verify.

**Non-Goals:**
- Reading the event `address` on the V3 path. The V3 payload always states `countryCode`, and the V3 rule stays exactly as specified in `rest-tax-operations`.

## Decisions

**A shared private check, `isOutsideUs(?string $country)`.** It returns true, and logs `Non-US destination, skipping address verification` at debug level, when the country is non-empty and not `US` (case-insensitive). An empty or missing country means "unknown" and returns false. The V3 loop calls it with the cart's `countryCode`. The V1 path calls it with `destination['Country']`, then with the event address's `getCountryId()`.
*Alternative:* inline the V1 condition and leave the V3 `continue` as is. Rejected: it would leave two spellings of one rule and no log on the V3 skip, which the spec now requires on both.

**On the V1 path, the check sits after the V3 branch and before the estimate check.** A non-US destination is then never treated as an estimate either, and the order of the remaining checks is unchanged.

**The event address is read with `getData('address')` and used only if it is a `DataObject`.** A quote address is one. A third party might pass anything or nothing. Anything else counts as unknown, so the destination is still verified, as today.

**V3 behavior stays as it is apart from the new log line.** `countryCode` missing still counts as US there, which matches the existing `?? 'US'` default.

## Risks / Trade-offs

- [A third-party observer that runs before ours rewrites a non-US destination into a real US one, while the event `address` stays non-US] → That destination would no longer be verified. This is contrived: such an observer would be pricing a non-US sale as a US one. It is accepted, and the CHANGELOG states the rule.
- [A V1 destination with neither `Country` nor an event `address` can still be non-US] → It is verified as today, so the waste is no worse than now. There is nothing reliable to detect it by. ZIP-format guessing is a non-goal.
- [The new V3 debug line adds log volume] → Only at debug level, and only for non-US carts with Verify Address on.

## Migration Plan

None. No data, config or cache changes. Rolling back is reverting the commit.
