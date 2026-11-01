# Phase 2C isolated test evidence — 2026-11-01

- Baseline: draft PR #15 at `3a130eb34a6274442d351a85e1bce08dc73a808d`; GitHub Windows Integrated Payment Security Regression run `41274395958` completed successfully. Its 904 assertions are historical baseline evidence for this slice.
- Current branch: `codex/security-phase2c-20261101`, based directly on that commit.
- New failing pre-fix check: `tests/payment-security-phase2c-regression.php` failed because `PaymentCoreFixtureEvidenceGate.php` did not exist. The gate was then implemented and the focused check passed: **25/25 assertions**.
- Current isolated Windows execution: `tests/Run-PaymentSecurityPhase2.ps1` with lab PHP 8.2.12 NTS, `-n`, SQLite-only extensions, network transport functions disabled and unique temporary directory. **929/929 assertions passed** across the existing Phase 2/2B suites plus Phase 2C; this includes **113 synthetic loopback HTTP checks**. No real Core DB, actual Payment handler, browser ceremony or provider was used.
- PHP lint for both new PHP files: PASS. PowerShell runner parse: PASS. `git diff --check`: PASS (only local line-ending conversion warnings).
- Phase 2C negative cases: missing schema artifact, wrong hash, wrong host/database, missing owner references, path outside evidence root, unapproved ledger/export/receipt/shift types across all four roles, and denied capability with a permissive reader. Positive metadata case reports `OFFLINE_CANDIDATE_ONLY`, not authority or schema compatibility.

Real Core password, verified TOTP/passkey, lockout and protected Payment route acceptance remain **NOT RUN / BLOCKED** until the authoritative schema, isolated target, synthetic fixture authority, factor policy and handler test conditions are confirmed. G0 NO-GO.
