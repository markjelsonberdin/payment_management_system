# Phase 2B Core identity fixture readiness (2026-11-01)

## Verified source contract

`includes/authentication.php::smsFindUserByLogin` reads `users` joined to `roles` by `role_key`; login accepts username, email, or student ID and uses the existing password, lockout, password-change and factor paths. `smsCompleteLoginSession` creates the PHP session. `PaymentStaffIdentityAdapter::withCorePdo` reads `users(id, role_key, status)` and `readCoreGeneration` reads `system_settings(setting_key, setting_value)` for `user_kick_epoch_<id>`. The Payment staff role ceiling is `mis_admin`, `accounting_admin`, `accounting_officer`, and `cashier`.

`includes/totp.php` and `includes/passkey.php` contain runtime definitions for `user_authenticators` and `user_passkeys`, respectively. These do not establish the authoritative deployed Core schema. The repository does not contain a validated `users`, `roles`, and `system_settings` schema baseline. Therefore **Core database-backed fixture readiness is BLOCKED**. No Core identity tables, credentials, TOTP seeds, or passkeys were provisioned by Phase 2B.

## Disposable contract fixture delivered

`tests/fixtures/PaymentSyntheticCoreActorContract.php` creates only `sqlite::memory:` tables for the three fields consumed by the Payment adapter and the generation setting. IDs 101–104 represent fake active actors, one per staff role. It creates no password or authenticator, no persistent database, and no HTTP endpoint. `tests/payment-security-phase2b-regression.php` exercises all four roles plus missing/disabled identities, stale roles, revoked generations, and an unavailable generation reader. These are **synthetic adapter contract tests**, not real SMS2 password, TOTP, passkey, or browser login tests.

## Required authoritative evidence before a Core login fixture

Core Identity owner and DBA must supply a versioned, sanitized schema-only export or migration chain for `users`, `roles`, `system_settings`, authentication/lockout tables, `user_authenticators`, `user_passkeys`, session storage and relevant constraints/indexes, plus the approved role identifiers and enabled/disabled status semantics. Security/MIS must approve isolated fake-account creation, factor enrollment and cleanup. The fixture must use an isolated Core database, generated credentials retained only in protected test storage, no institutional records, and a rollback that removes only run-owned rows. Reviewers must reconcile the schema with the actual login and session functions before any real-factor or HTTP test is claimed.

No production Core database or real staff identity was accessed. G0 remains NO-GO.

## Phase 2C installer, validator and cleanup gate

The [Core schema provenance report](PAYMENT_SECURITY_PHASE2C_CORE_SCHEMA_PROVENANCE.md) records the current evidence conflict. A real installer is **not executable-ready** because the authoritative Core schema and fixture authorization are missing. `tests/fixtures/PaymentCoreFixtureEvidenceGate.php` is a reusable **offline-only** preflight. It requires the exact `127.0.0.1` / `sms2_core_test` target, a schema file inside the chosen evidence root, a matching SHA-256, and nonempty schema-owner and fixture-authority references. It never connects to a database and returns `OFFLINE_CANDIDATE_ONLY`, never “approved.” Its 25-assertion regression includes missing evidence, wrong hash, wrong target and path escape denial.

Before writing an installer, Core Identity/DBA must provide the authoritative versioned schema-only artifact and compare every required column, index, FK and role key with the isolated target; MIS/Security must approve generated synthetic credentials and factor enrollment. The installer must reject any existing real account/row collision, insert only run-tagged fake identities for the four roles through approved Core account creation logic, and keep generated passwords, TOTP seeds and passkeys outside Git in protected test storage. The validator must prove actual password → verified TOTP/passkey → Payment route behavior, lockout, forced change, revocation and negative roles without simulated factor claims. Cleanup must preserve unrelated users and audit history, revoke run sessions/factors first, remove only run-owned rows after evidence capture, and verify no residue. No such provisioning or cleanup was run in Phase 2C.

## Phase 2D read-only target preflight

`tests/Test-PaymentCoreTargetPreflight.ps1` is a Windows PowerShell 5.1 procedure for **later** use after the Core/DBA owner identifies an approved isolated `sms2_core_test` target. It checks lab-root paths and approved binary/config hashes, loopback listener and process/config identity, then issues only metadata `SELECT` queries through an approved client file. It does not read table rows, provision fixtures, inspect secret contents or print credentials. A pass is `TARGET_IDENTITY_ONLY_PASS`; schema compatibility, client grants, institutional authorization and fixture readiness remain separate checks. The script was parsed and its missing-artifact fail-closed path was tested offline; no MariaDB connection was attempted in Phase 2D. The [owner handoff](PAYMENT_SECURITY_PHASE2D_OWNER_HANDOFF.md) lists the exact inputs and decisions.
