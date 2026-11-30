## 1. Fix

- [x] 1.1 Skip the fee line (FeeService::ITEM_ID) in RestResponseMapper::applyCartTax without a warning
- [x] 1.2 Unit test: fee line skipped silently and its tax not attributed; an unknown index still warns
- [x] 1.3 Integration test: a REST lookup for an eligible Colorado cart logs no unknown-line warning and keeps the fee out of tax
- [x] 1.4 CHANGELOG 1.6.3 Fixed entry
