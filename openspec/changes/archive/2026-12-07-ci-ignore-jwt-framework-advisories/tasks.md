## 1. Install paths

- [x] 1.1 CI unit job (`.github/workflows/test.yml`, *Install Magento codebase*): set the project-level `audit.ignore` per version: 2.4.7 gets the flysystem ID plus `PKSA-nw7t-jkd4-nbqj` and `PKSA-v91r-5yvq-6fb3`; 2.4.8 gets the two jwt-framework IDs; other versions get none. Update the comment with the advisories, the reason and the exit condition. Verify the workflow YAML parses and the step's script passes `bash -n`.
- [x] 1.2 `scripts/install-magento.sh`: the same per-version IDs inside the app container, still tolerating a Composer without `audit.ignore`, with the same comment. Verify with `bash -n`, and by running the version `case` for 2.4.7-p10, 2.4.8-p5 and 2.4.9 to confirm each gets the intended list.

## 2. Documentation

- [x] 2.1 `README.md` CI paragraph and `docs/INTEGRATION_TESTS.md` install step 2: describe the 2.4.7 and 2.4.8 exceptions; verify both read as current state with no version-history phrasing.

## 3. Verification

- [x] 3.1 Re-run the CI workflow (`workflow_dispatch` on `1.6.4`, full matrix) as the end-to-end check; verify the 2.4.7 and 2.4.8 rows get past *Install Magento codebase*. (Run 47813582096: the 2.4.7 and 2.4.8 unit jobs passed, and all eight 2.4.7/2.4.8 integration and e2e jobs completed their Magento install step.)

## Workflow follow-up

- Archive the change once CI confirms the install resolves.
