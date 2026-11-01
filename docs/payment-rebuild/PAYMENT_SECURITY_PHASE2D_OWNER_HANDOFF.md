# Phase 2D owner handoff and isolated Core preflight — 2026-11-01

This handoff closes no institutional decision by itself. The source findings remain in the [Core provenance report](PAYMENT_SECURITY_PHASE2C_CORE_SCHEMA_PROVENANCE.md) and [record-scope register](PAYMENT_SECURITY_PHASE2B_RECORD_SCOPE_DECISIONS.md). PR #16 and its 929 synthetic assertions are technical baseline evidence only. G0 NO-GO.

## Core Identity + DBA: evidence and decision request

Please return an **authorized, sanitized, versioned schema-only** export or migration chain for the exact deployed Core generation, with source commit/release, SHA-256, applied migration list and target-environment attestation. It must cover `users`, `roles`, `role_permissions`, `system_settings`, `login_throttles`, account lockout/password-change fields, `user_authenticators`, `user_passkeys`, and relevant keys/FKs/indexes. Confirm the stored role keys for MIS Admin, Accounting Admin, Accounting Officer and Cashier; active/disabled/locked semantics; `user_kick_epoch_<id>` revocation behavior; PHP session storage/expiry configuration; and whether the current runtime DDL and repair migration are already applied. Resolve unprefixed versus `sms2_*`-prefixed schema provenance. The two previously referenced `.proposed.sql` files are not present in authorized local roots; if they are supplied, identify their source/version and hash them, but do not call them authoritative without owner confirmation.

**Decision required:** May a dedicated Windows lab Core database named `sms2_core_test` be provisioned with four generated fake staff accounts and test-only TOTP/passkey enrollment? Specify the approved server executable/config/datadir/port, least-privilege fixture and runtime accounts, acceptable account-creation path, credential custody, run-owned audit/session lifecycle and cleanup authority. Provide a reviewed schema-to-code parity result and approval reference. Do not supply real staff rows or credentials. **Owner response/reference: PENDING.**

## Accounting + MIS + Security: record-scope decisions

Please answer each item with the authoritative assignment data source, effective-time/reassignment semantics, allowed roles, denial behavior, audit event, negative test and named approver. A capability grant alone is not a record assignment.

1. **Cashier:** Is receipt/payment access limited to own processed transaction, active own shift, or both? Which shift register and `cashier_id`/`verified_by` provenance is authoritative? Are cross-shift history and exports ever permitted? **PENDING — Accounting + Security.**
2. **Accounting Officer:** Which billing/student portfolio and concern assignment source authorizes SOA, receipt and evidence viewing? How are unassigned, reassigned and closed records handled? **PENDING — Accounting + MIS + Security.**
3. **Accounting Admin:** Which billing approvals require an independent checker? Must self-created, self-modified or previously approved items be denied, and who may grant a documented override? **PENDING — Accounting + Security.**
4. **MIS Admin:** Is a time-bound, ticket-linked technical exception ever allowed to view financial records or concerns? Who approves and audits it? Default remains no record access. **PENDING — MIS + Security + Accounting.**
5. **Ledger/report/export:** Which roles may view/export which rows, filters, date ranges and formats? Is cashier export restricted to own shift? What happens when scope data is unavailable? Current policy does not accept `ledger` or `export` as record types. **PENDING — Accounting + Security.**

No resolver is wired to live routes until these decisions, data contracts and handler-level negative tests are approved.

## Read-only Windows Core target preflight (not executed)

After the above owner references exist, the authorized lab operator records the exact lab-owned MariaDB server/client executable paths, approved SHA-256 values, server config, datadir, loopback port and protected client-file path. Confirm the client account has read-only metadata access and no other database grants through the approved secret-safe process. Keep the server and all artifacts under `D:\Payment-Rebuild-Lab`; never substitute main XAMPP or a live Core connection.

Run `tests/Test-PaymentCoreTargetPreflight.ps1` in Windows PowerShell 5.1 with its required named parameters: `-LabRoot`, `-ServerExecutable`, `-ClientExecutable`, `-ServerConfig`, `-ClientFile`, `-ExpectedDataDir`, `-ApprovedServerSha256`, `-ApprovedClientSha256`, `-ApprovedConfigSha256`, `-Port`, and `-ApprovedTargetReference`. Values must come from approved lab evidence; do not put passwords on the command line. The script fails closed if the path, checksum, listener, process, config, database, datadir or five required table names differ. It issues only `SELECT DATABASE(), @@port, @@datadir, CURRENT_USER()` and an `information_schema.TABLES` count; it prints no row data or secret. A pass proves **target identity only**. Compare the approved full schema artifact separately, then obtain fixture authority and a reviewed installer/rollback before any write.

**Current result:** preflight script syntax PASS; missing-artifact fail-closed PASS; real target query NOT RUN because authoritative schema, target approval and fixture authorization are unavailable. Real Core password → verified TOTP/passkey → Payment handler testing remains BLOCKED.
