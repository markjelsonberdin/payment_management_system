# Phase 2B Core identity fixture readiness (2026-11-01)

## Verified source contract

`includes/authentication.php::smsFindUserByLogin` reads `users` joined to `roles` by `role_key`; login accepts username, email, or student ID and uses the existing password, lockout, password-change and factor paths. `smsCompleteLoginSession` creates the PHP session. `PaymentStaffIdentityAdapter::withCorePdo` reads `users(id, role_key, status)` and `readCoreGeneration` reads `system_settings(setting_key, setting_value)` for `user_kick_epoch_<id>`. The Payment staff role ceiling is `mis_admin`, `accounting_admin`, `accounting_officer`, and `cashier`.

`includes/totp.php` and `includes/passkey.php` contain runtime definitions for `user_authenticators` and `user_passkeys`, respectively. These do not establish the authoritative deployed Core schema. The repository does not contain a validated `users`, `roles`, and `system_settings` schema baseline. Therefore **Core database-backed fixture readiness is BLOCKED**. No Core identity tables, credentials, TOTP seeds, or passkeys were provisioned by Phase 2B.

## Disposable contract fixture delivered

`tests/fixtures/PaymentSyntheticCoreActorContract.php` creates only `sqlite::memory:` tables for the three fields consumed by the Payment adapter and the generation setting. IDs 101–104 represent fake active actors, one per staff role. It creates no password or authenticator, no persistent database, and no HTTP endpoint. `tests/payment-security-phase2b-regression.php` exercises all four roles plus missing/disabled identities, stale roles, revoked generations, and an unavailable generation reader. These are **synthetic adapter contract tests**, not real SMS2 password, TOTP, passkey, or browser login tests.

## Required authoritative evidence before a Core login fixture

Core Identity owner and DBA must supply a versioned, sanitized schema-only export or migration chain for `users`, `roles`, `system_settings`, authentication/lockout tables, `user_authenticators`, `user_passkeys`, session storage and relevant constraints/indexes, plus the approved role identifiers and enabled/disabled status semantics. Security/MIS must approve isolated fake-account creation, factor enrollment and cleanup. The fixture must use an isolated Core database, generated credentials retained only in protected test storage, no institutional records, and a rollback that removes only run-owned rows. Reviewers must reconcile the schema with the actual login and session functions before any real-factor or HTTP test is claimed.

No production Core database or real staff identity was accessed. G0 remains NO-GO.
