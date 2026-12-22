# Standalone Payment dependency map — 2026-10-28

## Direction recorded

The user's stated target is a standalone Payment Management System. Legacy organization roles and access rules that belong to other teams' systems should not control Payment authorization. Payment still needs its own staff identities, permissions, audit trail, student references, and provider integrations. This is a target direction only; it does not itself authorize a production migration or identify a replacement login/identity system.

## Key distinction

Payment already defines its own operational roles and permissions in Payment source (for example, MIS Admin, Accounting Admin, Accounting Officer, and Cashier, with Payment permission keys). Those are separate from the current **source of identity and authorization**, which is SMS2 Core authentication/session/permission helpers. Removing the Core dependency must preserve equivalent authentication, authorization, object scope, CSRF, audit, and fail-closed controls. Removing role labels alone would leave routes insecure or unusable.

## Dependency inventory from the existing static review

| Current dependency | Why Payment uses it | Standalone disposition to design | Safe boundary |
|---|---|---|---|
| SMS2 Core staff authentication/session and Core role/permission lookup | Staff sign-in, current actor, session state and route permission checks | Replace with Payment-owned staff identity, session and permission authority; do not inherit another system's role grants | Implement first in a separate source copy; preserve route-level checks and deny on missing identity/permission |
| Core numeric user IDs in Payment actor/audit fields | Identifies historical and current staff actors | Introduce a Payment-owned stable identity and explicit historical-actor mapping policy | Never rewrite historical financial rows by guess; keep old actor references distinguishable |
| Core staff MFA, reset, forced logout, account status and security events | Authentication lifecycle and security response | Decide which Payment-owned lifecycle controls are required and implement before removing Core helpers | No credentials or identity data copied into the test VM |
| Core activity/audit writer | Receives some Payment mutation/security events | Keep Payment's own durable audit/outbox as authority; external delivery is optional integration with retry/status | A failed external audit delivery must not erase the Payment-side audit event |
| Core/Student Portal login and student-user linkage | Student self-service and matching the authenticated user to Payment student records | Decide whether student self-service remains in Payment; if yes, use a separate approved identity/API contract | Staff identity and Payment `student_id` must remain different namespaces |
| Registrar API and current same-host SMS2 student endpoint fallback | Student search and authoritative cohort/enrollment context | Retain an explicit Registrar service boundary if student identity/enrollment is still in scope; remove the same-host fallback after a replacement contract exists | Do not query another team's database directly or silently substitute student data |
| PayMongo | External checkout, payment status and signed webhooks | Retain as an optional external payment-provider integration if online payments remain in scope | Test with local mocks only; keep credentials out of source and sandbox |
| Google Cloud Vision | Optional receipt OCR | Retain only if OCR remains in scope; otherwise separately de-scope it | No live cloud credentials or requests in the sandbox |
| Email/notification delivery | Billing notices and outbox delivery | Decide whether Payment owns the sender or consumes an explicitly contracted service | No real recipients in tests |
| Shared SMS2 layout/navigation | UI shell and static assets | Can be retained visually while replacing shared auth/backend seams | Do not remove shared frontend assets as a side effect of auth decoupling |

## Safe work sequence

1. Build a separate, allowlisted source snapshot that excludes `.env` files, local config, private uploads, storage, logs, dumps, and credentials. Do not use the XAMPP working tree as the test runtime.
2. Add a Payment-owned auth adapter behind the existing Payment authorization calls, with synthetic principals and a disposable `_test` database. Keep the existing Core adapter available only as a compatibility path until route coverage and cutover evidence exist.
3. Create the Payment identity/session/permission schema and migration plan only in the disposable database. Do not map or import real staff/student records yet.
4. Preserve per-route permission checks, object ownership/scope, CSRF, webhook signature validation, idempotency, audit provenance, rate limits and deny-on-error behavior. Replace Core-specific actor lookup and session lifecycle deliberately.
5. Replace the same-host Registrar fallback with an explicit API or local fake in tests. Preserve provider interfaces and use local fakes for PayMongo/OCR/notifications.
6. Complete the VM readiness checklist, then run only the approved isolated test scope. Production/HostForge remains a separate later gate.

## Current result

This is a static dependency review and implementation sequence, not code migration. No application routes, database, providers, production host, or HostForge were accessed. The isolated VM exists and is hardened, but it has no secret-free app snapshot, disposable app database, synthetic fixture set, or app test evidence yet. G0 remains NO-GO and Phase 1 remains unauthorized.

## Source records used

- `ENTRYPOINT_DEPENDENCIES.md`
- `CORE_AUTH_DEPENDENCY_REPORT.md`
- `EXTERNAL_DEPENDENCY_REPORT.md`
- `BR01_OWNER_REVIEW_PACKAGE.md`
- `TEST_ISOLATION_CHECKLIST.md`
- VM evidence outside the repository: `D:\Payment-Test-VMs\PAYMENT-TEST-VM\Evidence\isolation-baseline.txt`
