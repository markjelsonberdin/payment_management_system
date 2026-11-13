# PAYMENT MANAGEMENT SYSTEM — ARCHITECTURE REBUILD BLUEPRINT

**Version:** 1.0 (proposed; implementation not started)  
**Prepared:** 27 October 2026  
**Scope:** MIS Admin, Accounting Admin, Accounting Officer, Cashier  
**UI objective:** Preserve current Payment Management PHP screens, CSS, JS, icons, theme, and shared layout behavior.  

## 1. Evidence and limitations

- **User-supplied current architecture audit:** staff auth and role grants presently come from SMS2 Core; financial data belongs in `payment_db`; current UI can be retained; Registrar integration has a same-host fallback; no source edits or database commands were run in the user's audit.
- **Uploaded `payment_db-2026-10-27-105042.sql`:** reviewed as *text only*; contains **49 CREATE TABLE**, **49 DROP TABLE IF EXISTS**, **22 INSERT INTO** statements and **4 trigger definitions**. Its header names a deployed MariaDB database; it is NOT a schema-only migration and includes financial/student records. Never import it onto the target as a rebuild schema.
- **Available Payment PHP source ZIP:** `payment_management_system-main (5)(1).zip` (18 September 2026 snapshot). The attached CSV maps **16 existing Payment page routes, 16 HTTP handlers, and 8 relevant Core auth/security UI routes** from that snapshot. **The current 27 October working tree and branch were not available as a live filesystem**, so exact current route behavior, middleware, and permissions require diff verification before code edits.
- **Prior starter SQL draft** includes `INSERT ... ON DUPLICATE KEY UPDATE`; it is not strictly create-only, and it is *not approved for execution*.

## 2. Architecture decision: UI retained, Payment-owned staff identity

**Target:** One Payment staff identity authority and one staff login flow for four Payment staff roles, hosted in the Payment application, backed by authentication tables in `payment_db`. No separate MIS, accounting, or cashier user tables. Preserve all financial tables and accounting rules. Student identity belongs to SMS2/Registrar, *not* to the staff identity authority. Other systems may use delegated student claims or scoped service credentials to call the Payment API.

```text
Payment browser -> Existing Payment PHP UI (same templates/assets)
                -> Payment route/bootstrap
                -> Staff session + CSRF + Role ceiling + explicit grants
                -> Controller -> Payment service -> Repository -> payment_db
                                               -> External adapters (PayMongo, OCR)
SMS2/Student/Registrar/Enrollment -> HTTPS REST API v1 -> API auth + scopes + object authorization
                                  -> Payment application service -> payment_db
PayMongo webhook -> signed endpoint -> dedupe/event ledger -> atomic payment posting -> outbox
```

**Important distinction:** this is centralized *within Payment staff users*, not school-wide single sign-on. If the school requires cross-system SSO, use a federated identity provider (OIDC/OAuth2) instead of replicating passwords across Core and Payment.

**Retain financial invariants:** `payments`, `payment_allocations`, `billing`, `billing_items`, fee versions, cashier transactions, returns/voids, official receipts, OCR matching, bank statement matching, and reporting all remain governed by existing posting/allocation rules. Do not rewrite ledger amounts as part of authentication work.

## 3. Retained UI route-to-service map (September snapshot)

The main interface routes remain available during migration through compatibility wrappers or dispatch, **without unsafe redirects for POST forms**. Frontend layout output and existing CSS/JS should be verified against screenshots before and after each move.

| Existing route (relative to `modules/payment/`) | Current function | Permission to retain/check | New service / wave |
|---|---|---|---|
| `index.php` | Overview | `payment.dashboard` | Staff dashboard shell / P2 read-only |
| `pages/accounting/dashboard.php` | Accounting dashboard | `payment.analytics` | Reporting / dashboard / P2 read-only |
| `pages/accounting/bank-reconciliation.php` | Bank reconciliation | `payment.concern_review` | Bank reconciliation service / P4 write |
| `pages/accounting/collection-reporting-analytics.php` | Collection reports | `payment.analytics` | Collection analytics / P2 read-only |
| `pages/accounting/discount-scholarship-application.php` | Discounts & scholarships | `payment.discount` | Scholarship service / P4 write |
| `pages/accounting/payment-collection-portal.php` | Cashier payment collection | `payment.collection` | Cashier posting / allocation / P4 write |
| `pages/accounting/payment-concern-portal.php` | Receipt/OCR review | `payment.concern_review` | Concern verification / OCR / P4 write |
| `pages/accounting/payment-history-ledger-system.php` | Ledger / walk-in history | `payment.ledger / payment.walkin_history` | Payment history service / P2 read-only |
| `pages/accounting/student-billing-invoicing.php` | Student billing | `payment.billing` | Billing service and workflow / P4 write |
| `pages/accounting/view-soa.php` | Statement of account | `payment.billing` | Billing read service / P2 read-only |
| `pages/accounting/walk-in-transaction-history.php` | Walk-in history alias | `payment.walkin_history` | Payment history service / P2 read-only |
| `pages/admin/collection-analytics.php` | Admin analytics | `payment.collection_analytics_view` | Collection analytics / P2 read-only |
| `pages/admin/fee-setup-configuration.php` | Fee setup | `payment.fee_setup` | Fee catalogue/versioning / P4 write |
| `pages/admin/online-payment-integration.php` | Payment gateway settings | `payment.online_payment_config` | Gateway config service / P4 write |
| `pages/admin/payment-users.php` | Staff users | `payment.user_management` | Local user/RBAC administration / P1 auth |
| `pages/admin/transaction-history.php` | Admin transaction history | `payment.transaction_history_view` | Ledger read service / P2 read-only |

**Shared UI to port:** `login/login.php`, `login/verify-2fa.php`, password-reset pages, `account/profile.php`, `account/security.php`, `api/passkey.php` and the payment-specific parts of `includes/layout-start.php`, `includes/layout-end.php`, sidebar, breadcrumbs, theme and responsive assets. Replace SMS2-specific links and global navigation without visually redesigning Payment pages.

**Existing handler inventory:** All 16 handlers and migration wave suggestions are in `route_inventory.csv`. In the September snapshot, page handlers often use `requireAuth()` + `requirePaymentPermission()`, while other endpoints use `isAuthenticated()` or special signature paths; standardize enforcement but preserve each approved permission rule. The snapshot `includes/authentication.php` has role ceiling logic for `finance`, `accounting_officer`, `cashier`, and `superadmin`; do not rename roles in financial rows without a signed-off identity mapping. `modules/payment/config/config.php` contains a hard-coded `['admin','finance']` check but the current audit says its live use is unverified: classify as **verify reachability**, not an automatically exploitable defect.

## 4. Suggested role permission ceiling (subject to signed-off matrix)

| Capability | MIS Admin | Accounting Admin | Accounting Officer | Cashier |
|---|---|---|---|---|
| Staff users, MFA recovery, security configuration | Manage | No | No | No |
| Integration clients/API credentials and audit configuration | Manage | No | No | No |
| Fee setup, effective fee versions, gateway policies | No | Manage | View as approved | No |
| Billing runs, assessments, scholarships | No | Approve/oversee | Prepare and process (approved scopes) | No |
| Ledger, reconciliation, OCR concern review | No | Approve/oversee | Work queue and adjustments as granted | No |
| Walk-in cashier posting and receipt print | No | View authorized reports | View authorized reports | Manage own lane |
| Reports / transaction history | Technical audit only | Approved financial reports | Approved accounting views | Own shift/records |

**Enforcement algorithm:** authenticated principal -> active account + MFA assurance -> canonical role ceiling -> explicit allow grant -> object/row scope -> mutation-specific approval or dual control. **Deny by default** for missing/unknown permission. Admin does **not** implicitly bypass financial segregation-of-duties rules. Existing Core explicit grants are migration input, not the permanent runtime dependency.

## 5. Identity & historical references migration

The October schema has **42 actor/reference columns across 28 tables** (including columns with `*_by`, `cashier_user_id`, and audit actor references). Examples include `payments.verified_by`, `billing.generated_by`, `billing_runs.initiated_by`/`approved_by`, `payment_concerns.reviewed_by`, `bank_statements.uploaded_by`, `cashier_transactions.cashier_user_id`, `payment_audit_outbox.actor_user_id`, and `ocr_usage_ledger.actor_user_id`. `students.user_id` is a **separate external student identity reference** and must not be assigned to a Payment staff user.

**Recommended first-choice migration (requires proof):** If the four-role Core user IDs are globally unambiguous and no collisions exist, create Payment staff users with the **same numeric IDs** as their Core records, plus an immutable `staff_identity_links` table with `(source_system='sms2_core', source_user_id, payment_user_id, migrated_at, status)`. Existing historical actor ID values then remain resolvable without updating financial rows. Reserve the new Payment ID allocator so subsequent staff users never overlap migrated IDs. Confirm from a complete Core user export, not by guessing.

**Fallback if numeric ID preservation is impossible:** Keep historic ID fields untouched; add explicit `actor_source`/new `payment_actor_id` provenance (or equivalent immutable per-event actor reference) *before any new writes*. Never mix old Core and new Payment numeric user IDs in the same unqualified column. Add a read-only resolver for old history and use a new native principal reference for new events. This costs more schema/service work but avoids silent identity misattribution.

**Migration steps:**
1. Export **schema and staff identities only** from Core using a confidential channel; do not distribute password hashes or MFA secrets in documentation/CSV.
2. Join active staff to approved Payment roles, verify unique username/email + legacy ID, detect status conflicts and dormant accounts; freeze migration roster.
3. Migrate hashes only if algorithms and pepper/config remain compatible; otherwise force secure password reset. Transfer TOTP seeds only if encrypted-key recovery is verified, or require re-enrollment.
4. **Passkeys are RP ID/origin-bound.** If moving to a different domain cannot preserve RP ID/origin, require a controlled re-enrollment path after appropriate strong verification.
5. Establish immutable identity mapping and verified historical display-name snapshots. Record pre-/post- migration cardinalities and sampled actor lookups.
6. Revoke old active sessions after cutover and do not let Core sessions authenticate Payment staff.

## 6. Payment DB plan (DDL design, NOT executable migration)

**Keep:** all 49 current business tables and their valid triggers/constraints; use the current schema as the baseline. Existing `cashier_payment_idempotency`, cashier transaction idempotency keys, `paymongo_transactions.webhook_event_id`, and `payment_audit_outbox` must be assessed for reuse. In particular, the current `payment_audit_outbox` contains delivery-related fields tied to Core audit; design a Payment-authoritative event log and optionally a Core integration delivery outbox. Do not break the existing constraint governing `Delivered` and `core_activity_log_id` without a separate tested migration.

**Add in new forward-only migrations (names proposed):**
- `staff_users` or `users` (one standard chosen after namespace collision check), `roles`, `permissions`, `role_permissions`, `staff_identity_links`, and optionally user-specific explicit grants.
- `staff_passkeys`, `staff_totp_authenticators`, `auth_sessions`, `login_throttles`, password recovery + signed/security challenges, `auth_security_events`.
- `api_clients` / scopes and token metadata, `api_request_idempotency` only where existing financial idempotency does not cover the resource, `integration_event_inbox`/outbox if current webhook tables are insufficient.

**Rules:** `CREATE`/`ALTER` as reviewed versioned migrations only; schema diffs first; no raw dump import; no `DROP TABLE`, `TRUNCATE`, financial `UPDATE`, or permission upsert without migration approval. Backups + restore rehearsal, checksum row counts and SQL engine/collation compatibility. The current October dump uses MariaDB 11.8.8 syntax, collations and `DEFINER` triggers; verify target server compatibility.

## 7. Auth and API security contract

**Staff browser:** secure `PAYMENTSESSID` cookie (`HttpOnly`, `Secure` under HTTPS, `SameSite` appropriate to deployment), session regeneration on login/privilege changes, server-enforced idle expiry (September source defaults to 30 minutes; verify actual policy), absolute session lifetime, logout revocation, rate limiting/lockout, TOTP and/or passkey authentication with recovery flows, CSRF for state-changing browser requests, and authorization on every UI + API action. Do not trust client-submitted role or student ID.

**Service APIs:** TLS, service authentication with scoped access tokens or mTLS (prefer short-lived OAuth2 client credentials where available), token audience/issuer/expiry checking, request schema validation, rate limits, trace IDs, resource/ownership checks, least-privilege scopes, generic public errors, structured internal logs. Do not expose privileged session cookies to SMS2 callers. For student-facing API access, verify delegated student identity so callers can read *only* their own records unless a separately authorized staff scope exists.

**PayMongo webhooks:** Use dedicated signed callback endpoints (not browser CSRF), validate raw-body signature and tolerance/replay policy, unique event IDs, idempotent atomic state transition and allocation, and reliable event inbox/outbox. Existing `paymongo_transactions` contains `signature_verified`, `processing_status`, and unique `webhook_event_id`—compare before adding another provider-event ledger.

### Proposed versioned API v1 (contract proposals, not existing routes)

| Method | Endpoint | Caller and control | Service action |
|---|---|---|---|
| `GET` | `/api/v1/students/{studentNumber}/statement` | delegated student or scoped SMS2 service; student ownership | billing / statement read |
| `GET` | `/api/v1/students/{studentNumber}/payments` | delegated student or scoped SMS2 service; student ownership | payment history read |
| `GET` | `/api/v1/students/{studentNumber}/balance` | delegated student or scoped SMS2 service | outstanding balance |
| `POST` | `/api/v1/checkout-sessions` | delegated student token; per-student limit; idempotency key | PayMongo checkout |
| `POST` | `/api/v1/payment-concerns` | delegated student token; verified uploads, unique reference | proof submission |
| `GET` | `/api/v1/transactions/{id}` | owner / scoped caller | payment status |
| `POST` | `/api/v1/integration/payment-events` | authorized external service only | imported verified event, if needed |
| `POST` | `/api/v1/webhooks/paymongo` | verified PayMongo signature | provider event processing |

**Registrar outbound:** `RegistrarStudentClient` must use a specifically configured HTTPS URL, authenticating as a service with timeout, retries/circuit policy, allowlisted hosts, and no automatic same-host `/modules/user-management/api/students.php` fallback. Preserve local student record (`students.student_id`) as a reference/cache, not a second Registrar system of record. Agree on create/update semantics, enrollment field ownership, outages, and stale-cache behavior with Registrar.

**Example error contract:** `401 unauthenticated`, `403 forbidden`, `404 absent/not visible`, `409 idempotency conflict`, `422 validation error`, `429 throttled`, `5xx transient`. Write requests require idempotency keys where duplicate posting is possible, and all payment writes produce a correlation ID and audit event.

## 8. Staged cutover and rollback gates

| Phase | Deliverable / validation | Go/no-go |
|---|---|---|
| P0: baseline | snapshot deployed routes, source SHA, schema-only export, restore-test backup, screenshot baseline, full auth/permission test matrix | Current files+Core staff identity export available; restore passes |
| P1: standalone authentication | add isolated Payment auth tables; migrate staff IDs in staging; port login, MFA/passkeys, session, recovery and grants | Four-role login/MFA/lockout/session and direct-URL negative tests pass |
| P2: UI read-only routes | preserve templates and assets, replace bootstrap, wire dashboard/ledger/SoA/history/report readers | UI screenshot/DOM parity + row-scope checks + balance parity |
| P3: APIs/integration reads | versioned student/Registrar APIs, scoped service identity, external Registrar path | ownership tests, 401/403/429 and outage tests pass |
| P4: money-changing workflows | port fee setup, billing approval, cashier, returns/voids, OCR decisions, payment creation | zero duplicate posts; reconciled balances/receipts/ledger; authorization tested |
| P5: events and external cutover | signed PayMongo callbacks, Core/Student consumers, outbox retries, logging and operational alarms | duplicate/replayed events do not double-credit; fail/retry monitored |
| P6: production cutover | switch traffic and staff login to Payment, preserve legacy routes as controlled adapters, revoke Core sessions; then remove unused Payment-bundled SMS2 modules | 24-48h monitoring window agreed; rollback rehearsed and ready |

**Rollback rule:** Before *any* money-changing cutover, define rollback of both application version and integration endpoints while preserving financial writes already committed. Do **not** blindly restore an older database backup after live payments have occurred. Switch reads/writes through a controlled freeze and reconcile event queues. Only delete legacy code after route traces show zero dependencies and security/finance sign-off.

## 9. Minimum acceptance tests

- Staff login works for all four roles through **one** identity authority; wrong-role direct URLs and APIs return 403.
- Passkey and TOTP enrollment/login/recovery work under the *actual deployed hostname*; lockout and idle/absolute expiration work server-side; CSRF rejects forged staff POSTs.
- Core `superadmin` privileges do not silently become unrestricted Payment financial actions; explicit grants and separation of duties remain enforceable.
- Historical actor IDs resolve correctly, including null, inactive and deleted legacy users; `students.user_id` cannot resolve as Payment staff.
- Same input/same idempotency key returns original result; modified input/same key returns 409; retried provider webhooks cannot post a second allocation.
- Before/after ledger verification checks `billing.remaining_balance`, `billing_items` paid/remaining, `payments`, `payment_allocations`, receipt sequences, cashier totals, void/reversal trails, and bank reconciliation.
- Receipt files are authorized downloads with private storage; OCR bank-statement uploads reject invalid content/oversized files; no secrets/logs inside public deploy root.
- SMS2/Registrar outage does not alter already-committed payment records; integration retries are observable and bounded.
- Browser pages preserve old UI DOM/layout/major user steps; legacy POSTs are internally dispatched or adapted, not redirected with a method-losing 301/302.

## 10. Work status and requested prerequisites

**Read-only artifact generation only:** SQL parsed as text, source ZIP inspected, blueprint/CSV documents produced. No database connection, SQL execution, Git edits, commits or pushes.

Before any implementation on the named `codex/hostforge-image-optimization` working branch: obtain its latest tree or patch/diff (to compare against September ZIP), a sanitized Core identity schema and staff-mapping extract, **schema-only** `payment_db` export, public hostname(s) for passkey RP configuration, and the signed-off four-role permission matrix. Keep all secrets/credentials out of uploads. Existing modified/untracked files in the user's working tree must be preserved.

**Supplementary files:** `route_inventory.csv` (all observed source PHP endpoints), `actor_reference_inventory.csv` (historical user-ID columns), `database_table_inventory.csv` (October database tables), and `student_identity_fields.csv`.
