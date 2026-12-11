## 1. Install paths

- [x] 1.1 CI unit job (`.github/workflows/test.yml`, *Install Magento codebase*): 2.4.9 gets `PKSA-f9j7-4qg7-xnh7` and `PKSA-b567-hr8h-6y87`; update the comment. Verify the YAML parses and the step's script passes `bash -n`.
- [x] 1.2 CI PHPStan job: install with `--no-install`, set the same two IDs, then `composer update`.
- [x] 1.3 `scripts/install-magento.sh`: the same 2.4.9 IDs, with the same comment. Verify with `bash -n` and by running the version `case` for 2.4.7-p10, 2.4.8-p5 and 2.4.9.
- [x] 1.4 Confirm locally that a 2.4.9 community resolution succeeds with the two IDs ignored and fails without them. (Composer 2.10.3: without, exit 2 on predis only; with, exit 0, predis 2.4.1. Enterprise not checkable locally: no EE access on the local keys.)

## 2. Documentation

- [x] 2.1 `README.md` CI paragraph and `docs/INTEGRATION_TESTS.md` install step: describe the 2.4.9 exception, current state only.

## 3. Verification

- [x] 3.1 Re-run the CI workflow (`workflow_dispatch` on `1.6.4`, full matrix); verify the 2.4.9 rows get past *Install Magento codebase*. (Run 48759408074: all 18 jobs passed, including every 2.4.9 row on both editions.)

## Workflow follow-up

- Archive the change once CI confirms the install resolves.
