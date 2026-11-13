# PAYMENT MANAGEMENT SYSTEM
## Phase 0 Execution Checklist & Full Rebuild Master Plan

**Version:** 1.2 — planning document (not an implementation)  
**Prepared:** 27 October 2026  
**Target system:** Payment Management System for Bestlink College of the Philippines (SMS2 integration)  
**Staff scope:** MIS Admin, Accounting Admin, Accounting Officer, Cashier  
**UI policy:** Retain existing PHP pages, layout, CSS, JS, themes, icons, and established workflows; only make visual changes when a specific defect or approved requirement justifies them.  
**Working principle:** Verify → approve → migrate behind the UI → reconcile → cut over → repair individual portals.

> **Status and evidence.** This plan is grounded in the attached `REBUILD_BLUEPRINT.md` (marked v1.0) and the user's reported current-checkout P0 audit (27 pages, 36 API handlers). It is not an independent scan of the live October Git tree or database. Counts and route behaviors must be captured as reproducible evidence from the current working tree before implementation. **No SQL or source changes were made to prepare this plan.**

---

# 1. Executive decision and scope

The main rebuild happens first. Portal-by-portal repair happens **after** the shared architecture is stable. The system will own **one staff identity authority and one staff login flow** for the four Payment staff roles. External SMS2, Registrar, and Student systems communicate with Payment using authenticated, versioned REST APIs rather than relying on Payment staff sessions or cross-system database writes.

## 1.1 Included

- Preserve the existing Payment UI and its established navigation/route behavior while removing SMS2 Core authentication dependencies incrementally.
- Create Payment-owned staff authentication, role/permission policy, passkey/WebAuthn, TOTP authenticator, lockout/rate limits, session timeout, recovery, CSRF and audit logs.
- Preserve `payment_db` as the authoritative financial store; maintain balances, posting/allocation rules, receipts, fees, ledger, reconciliation, and four identified financial triggers.
- Introduce independently secured staff browser, external service API, and PayMongo webhook entry paths, all using the same validated business services.
- Use compatibility wrappers and feature flags for staged traffic movement, verification, rollback, and final cleanup.
- After system stabilization, work through the four staff portals to fix functional defects, validation, performance, and usability without combining all portal changes into the auth migration.

## 1.2 Excluded unless separately approved

- A complete redesign/replacement of the Payment UI or framework.
- School-wide single sign-on. Centralization here means **within Payment staff**, not automatic login sharing among all SMS2 modules; use federated OIDC if school-wide SSO later becomes a requirement.
- Rewriting financial amounts or historical actor IDs, changing fee formulas, or altering posting algorithms merely to modernize authentication.
- Replacing SMS2/Registrar student identity authority with Payment staff accounts.
- Removing a page, trigger, compatibility wrapper, or shared component based only on its filename.

## 1.3 Known baseline — source-derived vs still unverified

| Item | Review baseline | Implementation consequence |
|---|---|---|
| Current routes | User reports **27 PHP pages / 36 API handlers**; 8 of 40 September inventory paths are stale | Regenerate route inventory from current checkout before editing |
| Authentication | SMS2 Core owns current staff login/session/grants; Payment owns finance DB | Trace whole guard/delegation chain before replacing Core |
| Permissions | Four named Payment roles; matrix not approved | Sign off exact capabilities, object scope, grants and superadmin restrictions |
| Historical IDs | 42 staff actor-reference columns in 28 tables | Validate legacy IDs; no silent reuse or financial-row rewrite |
| Student IDs | Payment `students.student_id` distinct from external `students.user_id` | Maintain explicit mapping and ownership |
| Financial schema | 49 tables and four financial triggers reported in dump | Schema-only staging baseline, compare trigger behavior/definers |
| Test suites | RBAC, allocation, reporting, PayMongo, cashier tests reportedly exist | Execute, save results, identify missing negative/replay cases |
| Git state | `codex/hostforge-image-optimization` with pre-existing modifications/untracked files | Preserve worktree; no force reset or destructive cleanup |

---

# 2. Governing rules and architecture boundaries

1. **No production changes during Phase 0.** Review and exports are read-only, except an isolated staging restore rehearsal that is explicitly authorized.
2. **Confidential data handling.** Never re-import the October full data dump as a migration; it contains `DROP TABLE IF EXISTS` and record inserts. Share sanitized extracts only. Secrets, password hashes, MFA seeds, WebAuthn private material, student PII, and payment credentials must not enter planning artifacts, Git, or issue trackers.
3. **Protect financial invariants.** Treat Payment financial tables, constraints, four triggers, existing idempotency mechanisms, ledger and void trail as controlled assets. A successful rebuild produces **zero unexplained balance changes or duplicate postings**.
4. **Explicit authority.** MIS Admin has technical/security powers but not automatic financial powers; the old Core `admin`→`superadmin` normalization must not silently grant Payment payment-posting/approval permissions.
5. **Identity provenance.** Preserve legacy staff actor identity; never confuse staff actor IDs with external student user IDs. Every actor display must resolve without guessing.
6. **Security path separation.** Staff pages use Payment sessions and CSRF; service APIs use scoped service/delegated identities; webhooks use validated provider signatures. None may trust an arbitrary browser-supplied role or student identifier.
7. **UI compatibility.** Preserve browser routes, HTTP methods, downloadable receipts, field names, CSS/JS behavior and workflows unless a change is reviewed. POST forms must not be redirected through a method-losing 301/302.
8. **Rollback before rollout.** Each phase must specify flags, backward-compatible schema expectations, test evidence and a rollback runbook. Never restore an old financial database snapshot over legitimately posted live payments.

**Suggested target request flow**

```text
Existing Payment PHP UI -> Payment bootstrap/session/CSRF/RBAC -> controller
                                                            -> business service
                                                            -> payment_db
SMS2 / Registrar / Student Portal -> HTTPS REST API v1 -> service auth + scopes
                                                            -> object authorization
                                                            -> same business service
PayMongo webhook -> raw-body signature verification -> event dedupe
                                                            -> atomic posting + outbox
```

---

# 3. PHASE 0 — Exact work plan (verification and sign-off)

**Goal:** Produce a reproducible, approved implementation contract. **Status:** source architecture review is complete as reported by user, but the gate is **not yet passed**. Do not confuse “audit reviewed” with “migration authorized.”

## P0-A. Repository and working-tree safety snapshot

**Actions**
1. Record active branch, commit SHA, remotes, runtime/PHP version, MariaDB version, build/deployment configuration, and `.gitignore`/secret-exposure risks.
2. Record modified, staged and untracked files and identify the authoritative deployed revision; archive a private copy or create a reviewed backup without overwriting the working tree.
3. Identify application entrypoint(s), web server rewrite rules, composer dependencies, config loaders, dotenv/secrets locations, and the actual Payment module root.
4. Mark environment boundaries: local/dev, isolated staging, production. Confirm staging uses test PayMongo credentials and sanitized/mock student information.
5. Identify feature flag or routing switch point and database backup/restore owner.

**Deliverables:** `SOURCE_BASELINE.md`, sanitized `GIT_WORKTREE_STATUS.txt`, dependency/entrypoint inventory, immutable source revision identifier.  
**Acceptance:** current source can be reproduced; no one needs to force-reset/rebase or overwrite uncommitted work to follow the plan.

## P0-B. Current route → handler → guard → service map

**Actions**
1. Enumerate actual PHP entrypoints from the **current checkout**; reconcile the reported 27 pages and 36 API handlers, checking whether includes, AJAX routes, cron/CLI jobs and webhook paths are excluded from those counts.
2. For every route, resolve aliases, redirects, wrappers, delegated endpoints and `retired` handlers; identify canonical execution target and HTTP methods.
3. Trace direct and indirect auth dependencies: bootstraps/includes, `requireAuth`-style guards, Core module checks, explicit grants, role ceilings, object/row-scope permissions, CSRF, service tokens, signature validation, and post-auth service calls.
4. Trace data dependencies and writes: Payment/ Core / Registrar DB reads, external HTTP calls, outbound webhooks, report exports, receipt downloads, file uploads, scheduled jobs.
5. Label route owner and migration wave: `AUTH`, `READ`, `API`, `MONEY_WRITE`, `WEBHOOK`, `COMPAT`, `RETIRED`. Identify pages not belonging in the standalone Payment product.
6. Compare route behavior against current UI links, forms and JavaScript requests; save a safe screenshot/DOM baseline for key pages.

**Required route ledger columns:** `route_id`, `file_path`, `HTTP_method`, `request_type`, `status`, `alias_target`, `controller_or_handler`, `bootstrap_chain`, `auth_type`, `permission_code`, `object_scope_rule`, `csrf_or_signature`, `DB_dependency`, `external_dependency`, `writes_money`, `test_case`, `target_wave`, `owner`, `evidence_ref`.  
**Deliverables:** `CURRENT_ROUTE_INVENTORY.csv`, `AUTH_DEPENDENCY_GRAPH.md`, `UI_BASELINE_INDEX.md`, stale-route reconciliation sheet.  
**Acceptance:** every reachable entrypoint has a resolved security path; zero unknown money-changing routes; “retired” and delegates handled explicitly; counts reconciled to the actual checkout.

## P0-C. Sign off RBAC, grants and separation of duties

**Actions**
1. Export the current permission codes and four Payment role bundles from source/config into a **proposed** matrix; document existing Core explicit grants separately.
2. For every permission, classify `read`, `create`, `approve`, `post`, `reverse`, `administer` and object/row restrictions (own shift, assigned queue, own student, approved report scope).
3. Decide whether Accounting Admin dashboard should require `dashboard.view` instead of its current `billing.bulk.approve` + `report.view`; do not silently change this coupling without approval.
4. Decide policy for `admin`/`superadmin`: if granted technical Payment support access, specify exactly what may be observed/configured. No implicit fee, cashier posting, waiver, approval, refund, or ledger adjustment grants.
5. Define dual control or maker-checker for sensitive operations; distinguish acting on behalf of a staff account from approval authority.
6. Record negative tests for every role attempting another role's route and direct API call; test object ownership independently of the navigation menu.

**Deliverables:** `RBAC_MATRIX_APPROVED.xlsx` or equivalent signed table, `PERMISSION_CATALOG.md`, superadmin/SoD decision record, authorization test cases.  
**Acceptance:** named school/process owner and technical owner approve exact permission codes, scopes, and dashboard decision. **No inferred approval.**

## P0-D. Verify legacy staff identity and historical actor references

**Actions**
1. Obtain a secure, sanitized Core staff mapping for **all historical referenced staff IDs**, not only active users; exclude credentials and full personal identities from shared evidence.
2. Include only source system, legacy ID, pseudonymous staff key, role(s), account state, proposed Payment ID, migration disposition, and conflict flag.
3. Detect collisions, duplicate/unmapped/orphan actor IDs, deleted/inactive users, null actor values, many-to-one person records, audit-only actors and system actors.
4. For all 42 actor columns across 28 tables, identify source/provenance and confirm how historical display labels will resolve after Core access is removed.
5. Decide one approved migration mode: **same-ID preservation** only with collision-free proof and reserved ID namespace; otherwise **immutable source-qualified resolver/provenance** with separate new Payment IDs for subsequent writes.
6. Verify no accidental mapping between Payment `students.student_id`, external `students.user_id` and new staff principal keys.
7. Decide secure password reset/hash migration feasibility, passkey RP ID + origin transition, and TOTP encrypted-secret portability/re-enrollment. Never assume MFA data can be copied between hosts.

**Deliverables:** private mapping evidence, `IDENTITY_MAPPING_DECISION.md`, actor-column resolution matrix, mismatch report, re-enrollment/recovery plan.  
**Acceptance:** 100% of observed non-null historical staff actor IDs accounted for or explicitly listed as unresolved blockers; **zero ambiguous actor attribution** before cutover.

## P0-E. Payment schema, triggers and backup verification

**Actions**
1. Produce a **schema-only** export from the authorized current database environment; do not use the October full dump as an executable migration.
2. Inventory tables, foreign keys, indexes, collations, charsets, timestamp semantics, views, stored procedures and all **four** finance-related triggers; capture exact trigger bodies/definers and SQL modes.
3. Compare exported schema with current Payment code expectations and legacy blueprint; record missing/drifted objects and existing idempotency/outbox features to reuse.
4. Verify MariaDB engine-version compatibility (October dump describes 11.8.8) and trigger `DEFINER` privileges in isolated staging.
5. Rehearse encrypted backup, controlled restore, read-only checksums/row counts and test-environment trigger behavior; document who can initiate recovery.
6. Confirm that new auth tables can be added without modifying payment allocations, receipt numbering, accounting triggers or financial data.

**Deliverables:** `SCHEMA_ONLY_BASELINE.sql` (confidential), `SCHEMA_DIFF.md`, `TRIGGER_COMPATIBILITY.md`, `BACKUP_RESTORE_RESULT.md`.  
**Acceptance:** all financial triggers reproduce expected posting/balance behavior in staging, restore rehearsal passed, schema migration hazards enumerated.

## P0-F. Security and financial regression baseline

**Actions**
1. Inventory automated tests, fixtures and runner commands; run them in staging at recorded source SHA and capture both passes and known failures.
2. Test four-role direct URL/API denial, object-level data access, expired sessions, CSRF, MFA enrollment/login/recovery, account lockout and permission-revocation behavior.
3. Test SOA/balances, discounts, billing-run approvals, allocation totals, walk-in cashier posting, receipt numbering/printing, void/refund accounting and existing reports.
4. Test PayMongo signature failure, duplicate and out-of-order webhook events, replay protection, mismatched idempotency payloads, OCR/receipt validation, malformed uploads, and Registrar/SMS2 outages.
5. Capture a baseline of currently known bugs **without fixing them yet**; classify `BLOCKER`, `HIGH`, `NORMAL`, `UI_ONLY`, and relate each to its owner/portal.

**Deliverables:** `TEST_BASELINE.md`, CI logs, masked/synthetic before-and-after financial fixtures, `KNOWN_ISSUES_BACKLOG.md`, screenshot baseline.  
**Acceptance:** tests are reproducible; every financial invariant has at least one passing/known-failure baseline and an owner; no silent regressions.

## P0-G. External integration contracts and outage expectations

**Actions**
1. Agree data ownership: Registrar masters student identity/enrollment, Payment masters billing/payment status, SMS2/Student Portal consumes authorized views. Define how cached `students` records are synchronized.
2. Inventory every Core/Registrar/Student HTTP and shared-DB dependency; eliminate same-host Registrar fallback in **target design**, not before its replacement exists.
3. Define API callers, authentication (service credential / delegated student identity), scopes, fields, HTTP status, versioning, pagination and masking.
4. For writes, define authorization, idempotency, transaction boundary, response correlation IDs and retry semantics; forbid a second system from posting directly into Payment finance tables.
5. Set contract-test responsibilities on both ends and test external outages, delayed responses, invalid credentials, and replay.

**Deliverables:** `API_CONTRACT_V1.md` (OpenAPI preferred), integration dependency matrix, API auth decision record, contract test plan.  
**Acceptance:** both producer and consumer owners approve contract responsibilities and failure behavior.

## P0-H. Sign-off packet and approval to implement

Create a single `PHASE0_EXIT_REPORT.md` linking the accepted inventories, RBAC sign-off, mapping decision, schema/trigger baseline, regression runs, integration contracts, staged migration/rollback design and residual risks.

**GO only if:** all seven prior tracks have evidence, there are no unknown privileged money-changing routes, identity mapping is unambiguous, security boundaries and API ownership are decided, financial baselines are reproducible, and staging recovery has been rehearsed.  
**NO-GO if:** unsigned role permissions; unresolved legacy actor collisions; trigger incompatibility; missing rollback/reconciliation method; unknown active routes; inability to produce trusted test baseline.

---

# 4. FULL REBUILD — Implementation phases after P0 approval

All phases use a separate feature branch/worktree or equivalent safe workflow with reviewable diffs; leave the existing `codex/hostforge-image-optimization` modifications untouched unless explicitly merged by the code owner. Avoid large one-shot rewrites.

## Phase 1 — Standalone foundation and dependency isolation

**Objective:** Make Payment independently bootstrap its UI/controller/service code while leaving financial behavior unchanged.

**Work packages**
- Create a clear module structure: `public`/routes, `app/Auth`, `app/Authorization`, `app/Controllers`, `app/Services`, `app/Repositories`, `app/Integrations`, `config`, `database/migrations`, `tests`, and preserved `assets/pages` or equivalent current layout.
- Introduce centralized environment configuration, database connection factory, dependency/container bootstrapping, request correlation and unified error handling.
- Isolate legacy SMS2 Core authentication/permission helpers behind interfaces/adapters so routes can be migrated individually; do not delete their implementation yet.
- Map source and database boundaries: Payment DB writes only from Payment services, Registrar access only through adapter, and SMS2 calls only through API clients.
- Add feature flags for old/new bootstrap, auth shadow validation and per-route cutover; design safe default to legacy behavior until ready.
- Exclude secrets/financial dump files from deploy root; implement CI checks for tests, formatting, known vulnerabilities and secret detection.

**Exit criteria:** read-only smoke pages render unchanged in staging; old behavior remains available via controlled adapter; logs and errors are sanitized; foundation introduces no financial database updates.

## Phase 2 — New staff identity tables and reversible migration rehearsal

**Objective:** Build Payment-owned identity tables without activating them as production login yet.

**Work packages**
- Forward-only, reviewed DDL for `staff_users`, `roles`, `permissions`, `role_permissions`, optional user grants, immutable `staff_identity_links`, security/session tables and scoped service identities. Avoid table-name collisions.
- Explicit schema versioning and configuration; seed only **approved** permission catalog. Do not use `ON DUPLICATE KEY UPDATE` to silently change role grants.
- Create importer/resolver with preflight uniqueness checks, source provenance, explicit inactive/deleted account states, mapping reports, and repeat-safe execution in staging.
- Decide credential transition: compatible hashes with secure pepper handling or password resets; encrypted TOTP transfer only if cryptographically feasible; passkey re-enrollment if actual RP domain/ID changes.
- Keep all financial actor fields untouched; enforce qualified resolution for new events if legacy numeric IDs cannot safely be reused.

**Exit criteria:** dry-run mapping reports zero ambiguous actor assignments; migrations succeed on staging twice under a defined repeatability policy; rollback of app reads is possible without reversing financial writes; historical actor display remains accurate.

## Phase 3 — Unified Payment staff authentication and server-side policy

**Objective:** One protected staff login for MIS Admin, Accounting Admin, Accounting Officer and Cashier.

**Work packages**
- Build staff login, logout, secure reset/recovery, password controls, MFA enrollment/challenge, passkey registration/sign-in and account status checks using Payment DB.
- Enforce session regeneration, HttpOnly/Secure/SameSite cookie configuration on HTTPS, server-side idle + absolute expiry, session revocation on role/password changes, and CSRF for browser state-changing actions.
- Implement canonical `authorize(action, resource)` with role ceiling + explicit grants + object scope + maker/checker; default deny. Keep superadmin technical scope narrow.
- Make credential endpoints, page guards and PHP AJAX requests use the same decisions; provide separate authentication middlewares for service tokens and signed webhooks.
- Run MFA/passkey acceptance tests on real staging hostname; RP ID/domain compatibility cannot be assumed.
- Add tamper-evident security audit events and safe staff session/device management.

**Exit criteria:** all four roles can log in through one Payment login; direct URL and API privilege escalation denied; MFA, recovery, throttling and logout revocation tests pass; old Core session cannot authenticate new Payment staff paths after cutover.

## Phase 4 — Migrate read-only UI routes while retaining their appearance

**Objective:** Replace legacy Core dependency behind existing staff screens, one route at a time.

**Work packages**
- Move dashboards, fee/billing display, transaction history, SOA, report views, bank/concern read screens and search/autocomplete endpoints behind Payment bootstrap/controller/services.
- Maintain existing markup/assets/UI paths, breadcrumbs, filters, DOM selectors, data table actions, accessibility and role-aware navigation.
- Use thin compatibility wrappers for legacy routes; adapt POST form endpoints explicitly (do not blindly redirect them).
- Make reads use approved scoped queries; compare per-student balances, history totals, report filters and performance on safe fixtures.
- Baseline screenshots at common viewport sizes; permit only reviewed bugfix differences.

**Exit criteria:** every migrated read page matches legacy layout/behavior and object-level access; report/ledger totals reconcile; routes have no unapproved Core auth dependency.

## Phase 5 — Versioned REST API and Registrar/SMS2 integration

**Objective:** Make inter-system communication authenticated, explicit and testable.

**Work packages**
- Publish versioned `/api/v1` contracts for student balance, statement, payment history, transaction status and only agreed mutation endpoints.
- Authorize based on scoped service/delegated identity and student ownership, not staff cookies or unverified `student_id` query strings. Implement schemas, allowlisted hosts, request limits, rate limits, error contracts and correlation IDs.
- Replace direct Registrar Core DB dependence and same-host fallback with a configured outbound client with timeouts, retries, safe caching and outage handling.
- Write consumer-provider contract tests for SMS2, Student Portal and Registrar; have consumers cut over independently with dual-read comparison where safe.
- Document API credential issuance, rotation, revocation, logging/masking and API contract changes.

**Exit criteria:** no inter-system direct finance-table writes; authenticated contract tests pass; 401/403/404/409/422/429 behaviors are validated; external outage cannot corrupt committed finances.

## Phase 6 — Migrate financial write workflows incrementally

**Objective:** Preserve every money-changing workflow while replacing its route/service boundary.

**Recommended migration order**
1. Fee setup/version changes, ensuring effective-dated historical prices remain immutable.
2. Billing drafts, assessment runs, maker/checker approval, scholarships and discounts.
3. Cashier collection, mixed fee/school-sale transactions, receipt issuance, receipt reprinting and own-shift constraints.
4. Bank statement import/reconciliation, OCR concern verification, and payment approval/denial actions.
5. Refunds, voids, reversals and adjustments with explicit approval separation and complete audit trails.
6. Checkout/payment creation paths and any remaining asynchronous write workflows.

**Controls on every wave:** reuse current posting/allocation services where correct; explicit DB transactions and locking; approved idempotency key semantics; preserve `payment_allocations`, billing triggers, existing receipt sequences, snapshot columns, historical actor provenance and outbox trails. No “fix while migrating” unless a critical correctness/security defect is separately tested and approved.

**Exit criteria per workflow:** same authorized result on approved test fixtures, no duplicate payments or negative/incorrect balances, debit/credit or allocated amounts reconcile, receipts and reversal audit match baseline, wrong-role/API requests denied, fallback/rollback rehearsed.

## Phase 7 — External provider events, OCR and operational reliability

**Objective:** Make asynchronous integrations reliable and observable without double posting.

**Work packages**
- Centralize PayMongo webhook raw-body signature checks, event-ID uniqueness, replay handling, durable event state, transactional posting and retry-safe processing.
- Reuse existing `paymongo_transactions.webhook_event_id`, cashier idempotency and `payment_audit_outbox` where appropriate; never build redundant ledgers without a schema comparison.
- Protect Google OCR receipt handling with file type/size/content verification, private object storage, dedupe and manual accounting review rules; OCR alone must not prove that funds settled.
- Define bounded queue/retry/backoff, dead-letter processing, external service health monitoring, stale events and reconciliation jobs.
- Define reconciliation dashboards and alert paths for signature failures, unprocessed events, duplicated references, queue lag and unmatched funds.

**Exit criteria:** repeated/out-of-order events never create a second allocation; failed delivery is observable/retryable; bank/OCR decisions are auditable and not accepted solely on text extraction.

## Phase 8 — System-wide validation, controlled cutover and cleanup

**Objective:** Deliver the standalone architecture with safe operational transition.

**Work packages**
- Run full regression, penetration-style negative tests, accessibility/screenshot checks, API contract tests, financial reconciliation and disaster recovery rehearsal.
- Approve cutover window and runbook: change freeze, backup and restore check, identity activation, credential reset/re-enrollment communications, versioned API switch, webhook routing and monitoring.
- Cut traffic over **incrementally**; protect in-flight callbacks, processed payments, and message/outbox offsets; monitor login failure, denied access, payment error, pending webhook and ledger-drift metrics.
- Revoke old Core staff sessions and credentials only after successful transition; preserve needed legacy identity resolver and business history.
- Remove obsolete SMS2-bundled modules/config only after current dependency traces, zero live references, tested route compatibility and team approval. Archive rather than destroy unverified legacy code.
- Document ownership, deployment instructions, backups, secrets rotation, incidents, support contacts and release notes.

**Exit criteria:** no unexplained financial drift, all four staff roles authorized correctly, all external consumers passing contracts, UI retained, rollback and recovery tested, legacy Core auth no longer necessary for staff login.

**Rollback rule after money posts:** Roll back application and integration routing via a controlled procedure while **retaining all already-committed financial transactions**; do not overwrite the live database with a pre-cutover snapshot that erases payments. Reconcile retries, in-flight callbacks and pending events before reopening writes.

---

# 5. Phase 9 — Portal-by-portal repair (separate later project waves)

Do not mix these enhancements into Phases 2–7 except urgent bugs that block safe migration. All portal repairs will use the now-centralized auth, approved permissions and shared Payment services.

| Wave | Portal | Review scope | Suggested acceptance |
|---|---|---|---|
| 9A | MIS Admin | Staff onboarding/status, MFA reset audit, sessions, access control, integration client credentials, technical audit and security dashboard | No financial bypass; account changes audited; recovery verified |
| 9B | Accounting Admin | Fee configuration, billing approvals, report/dashboard access, reconciliation oversight, payment channels, maker/checker | Permission matrix enforced; totals and approvals reconcile |
| 9C | Accounting Officer | Billing preparation, scholarships/discount applications, statement generation, bank imports, OCR/manual verification, ledger and queues | No unapproved posting; processing states consistent; audit complete |
| 9D | Cashier | Student lookup, walk-in collection, school sales, official receipts, printing, own-shift history, void/refund initiation | Accurate amounts/change, sequential receipts, idempotent payment, scoped views |

**Per-portal workflow:** capture issues → rank by impact → create reproducible test → reproduce on staging → fix only that functional scope → security regression → cross-portal integration check → approval → release. Student Portal and other SMS2 modules remain API consumers; their UI repairs are separate teams/projects unless scope is explicitly expanded.

---

# 6. Milestones and decision gates

| Gate | Dependency | Output required | Decision |
|---|---|---|---|
| G0 | Current code + stakeholder approvals | P0 exit packet, signed RBAC, safe actor mapping, schema/trigger baseline, passing/known-failure tests | Approve architecture coding? |
| G1 | G0 | Standalone bootstrap and legacy adapters; UI baseline intact | Approve identity migration? |
| G2 | G1 | Forward-only schema and identity resolver validated in staging | Switch staging authentication? |
| G3 | G2 | Four-role login, MFA, sessions, authorization tests pass | Migrate read screens? |
| G4 | G3 | Read-only UI parity, query scope, reports/balances reconciled | Activate external APIs? |
| G5 | G4 | API contract tests and outage handling signed by consumers | Migrate money writes? |
| G6 | G5 | Transaction/idempotency/regression pass for each write wave | Activate events and cutover? |
| G7 | G6 | Webhook/async idempotency, full reconciliation, production readiness | Authorize controlled cutover? |
| G8 | G7 | Stabilized production, monitoring, rollback/runbook evidence | Close rebuild; start portal fixes? |

**Order rule:** Dependencies determine readiness, not calendar deadlines. Parallelize read-only documentation and test preparation; do not parallelize live identity cutover with uncontrolled financial posting changes.

---

# 7. Work allocation and ownership (proposed)

| Workstream | Suggested responsible party | Required reviewer / sign-off |
|---|---|---|
| Git baseline, routing/architecture | Payment development team | Tech lead / integrator |
| Four-role permissions, superadmin powers | MIS lead + Accounting process owner | Both MIS and Accounting authorities |
| Legacy staff identity mapping | Core identity owner + Payment developer | MIS/security owner |
| Finance schema, triggers, ledger reconciliation | Database owner + Payment developer | Accounting lead |
| REST contracts and credentials | Payment + Registrar + SMS2 developers | Each system owner |
| Security, MFA/passkeys, sessions | Payment developers | Security/MIS reviewer |
| Cashier/payment workflows | Payment developers | Cashier supervisor + Accounting |
| Acceptance/regression evidence | QA / assigned team members | Technical and process owners |
| Production cutover and recovery | Release/deployment owner | MIS and financial owner |

Approval roles are placeholders until your team names actual owners; **an AI-generated matrix is not a signed approval**.

---

# 8. Risk register and required controls

| Risk | Severity | Preventive control | Stop signal |
|---|---|---|---|
| Wrong historical actor due to ID collision | Critical | Verified source-qualified mapping; immutable provenance | Any ambiguous actor ID |
| Unauthorized financial access (MIS/superadmin) | Critical | Server-side deny-by-default RBAC + maker/checker | Unapproved approve/post action succeeds |
| Double posting after retry/webhook | Critical | Atomic state machine + idempotency + event uniqueness | Duplicate allocation/receipt detected |
| Broken financial triggers / engine mismatch | Critical | Staging schema-only diff + trigger behavior tests | Balance divergence or failed migration |
| Loss of passkey/MFA access after domain move | High | Verify RP ID, credential portability, recovery/re-enrollment | Staff locked out without audited recovery |
| Missing active route due to stale inventory | High | Reachability map on current checkout | Unknown active privileged path |
| Student/staff ID confusion | High | Separate principal type and external identity mapping | Incorrect student record scope |
| Core/Registrar integration outage | High | Explicit API adapter, retries/circuit policy, ownership | Inconsistent committed finance state |
| Overwriting uncommitted development work | High | Worktree snapshot / reviewed merge | Source hash/status unexpectedly changed |
| Unsafe rollback erases new payments | Critical | Forward-compatible rollback and transaction reconciliation | Proposed DB snapshot overwrite post-payment |
| Personal/financial data exposed in tooling | High | Sanitization, access control, no secret dumps | Sensitive record in issue/artifact/Git |

---

# 9. Required deliverable folder structure

```text
payment-rebuild/
  00-baseline/
    SOURCE_BASELINE.md
    CURRENT_ROUTE_INVENTORY.csv
    AUTH_DEPENDENCY_GRAPH.md
    UI_BASELINE_INDEX.md
  01-decisions/
    RBAC_MATRIX_APPROVED.xlsx
    PERMISSION_CATALOG.md
    IDENTITY_MAPPING_DECISION.md
    API_CONTRACT_V1.md
    PHASE0_EXIT_REPORT.md
  02-db-and-security/          # confidential access-controlled location
    SCHEMA_DIFF.md
    TRIGGER_COMPATIBILITY.md
    BACKUP_RESTORE_RESULT.md
    STAFF_ID_MAPPING_PRIVATE.csv
  03-tests/
    TEST_BASELINE.md
    AUTH_NEGATIVE_TESTS.md
    FINANCIAL_RECONCILIATION.md
    INTEGRATION_CONTRACT_TESTS.md
  04-implementation/
    PHASE_RELEASE_NOTES.md
    CUTOVER_RUNBOOK.md
    ROLLBACK_RUNBOOK.md
  05-portal-backlog/
    KNOWN_ISSUES_BACKLOG.md
    MIS_ADMIN.md
    ACCOUNTING_ADMIN.md
    ACCOUNTING_OFFICER.md
    CASHIER.md
```

Keep credential exports, private staff mapping and schema/data dumps in protected storage, not a public repository or shared ZIP. The directory above is a **suggested logical structure**, not folders created inside your Git project.

---

# 10. First execution sprint — what the team should actually do next

**Task 1 (read-only):** Freeze the evidence for the current checkout without resetting modifications. Record branch, HEAD, changed/untracked files and deployment target.  
**Task 2 (read-only):** Produce the complete current route ledger and trace every guard, alias and financial write path. Correct the September 40-row inventory.  
**Task 3 (decision):** Review and sign the four-role permission matrix; explicitly resolve Accounting Admin dashboard access and superadmin technical-only rights.  
**Task 4 (confidential read-only):** Generate and validate sanitized Core staff-ID mapping; choose same-ID or immutable legacy resolver.  
**Task 5 (read-only + isolated staging):** Obtain schema-only baseline, verify four triggers, rehearse restore/recovery, capture current regression pass/fail evidence.  
**Task 6 (contract review):** Agree authentication and endpoint ownership with SMS2/Registrar integration owners.  
**Task 7 (approval):** Issue `PHASE0_EXIT_REPORT.md` listing evidence, risks, signatures and GO/NO-GO. Only after GO should a scoped Phase 1 implementation PR be opened.

**Definition of finished rebuild:** one Payment-owned staff login for four roles; existing UI retained; all security controls working; no unauthorized object access; no financial discrepancy or duplicate posts; authenticated REST contracts accepted by consumers; historical actors traceable; recovery/cutover runbooks tested; and old Core authentication no longer necessary for Payment staff access.

## Reference basis

- User-provided current-checkout P0 review in this conversation (reported verification; no independent access to live current tree).
- Attached `REBUILD_BLUEPRINT.md`, version 1.0, dated 27 October 2026.
- OWASP ASVS 5.0.0 (2025): https://asvs.owasp.org/
- OWASP API Security Top 10 (2023): https://api-security.owasp.org/editions/2023/en/0x11-t10/
- W3C WebAuthn specifications, including relying-party ID/origin constraints: https://www.w3.org/TR/webauthn/
