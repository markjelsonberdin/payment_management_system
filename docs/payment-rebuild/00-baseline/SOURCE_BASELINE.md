# Current Source Baseline — Phase 0 Working Record

> **Baseline changed (owner-approved 2026-11-16, Q-1 Option A).**
> - **New baseline: `80dcc2b`** (`origin/main`), the commit that HostForge deployment #172 runs in production (owner-verified in HostForge). It replaces `4447a59a28499a51e01409dd404366d8e5df18ae`.
> - **Gap:** `main` has 36 commits after `4447a59`.
> - **How the rebuild line catches up:** by **merge only**: no rebase, no force-push, nothing pushed to `main`.
> - **Analysis and planned merge:** `MAIN_RECONCILIATION.md`.
>
> The record below is the Phase 0 capture at `4447a59`, kept for history.

**Captured:** 2026-10-27 (local read-only inspection)  
**Repository:** `C:\xampp\htdocs\SMS2_system`  
**Branch:** `codex/hostforge-image-optimization`  
**HEAD:** `4447a59a28499a51e01409dd404366d8e5df18ae`  
**Local PHP CLI:** 8.2.12 (64-bit, ZTS)  
**MariaDB/MySQL CLI:** not installed/on PATH  
**Deployment SHA / deployed PHP and DB versions:** not independently available from this checkout; pending owner-provided deployment evidence.

## Worktree preservation record

The checkout was already dirty before this Phase 0 pass. Existing modified/untracked paths were preserved; no reset, clean, checkout, commit, push, migration, or SQL execution was performed.

- Modified: `.gitignore`, `assets/js/password-strength.js`.
- Untracked QA artifacts: `docs/qa/apply-payment-history-cashier-uat-schema-patch.php`, `docs/qa/payment_history_cashier_uat_schema_patch.sql`, `docs/qa/seed-cashier-sale-fixture.php`, `docs/qa/seed-payment-history-fixtures.php`, `docs/qa/sms2_core_test_schema.proposed.sql`, `docs/qa/sms2_core_uat_roles_seed.proposed.sql`.
- The requested `docs/payment-rebuild/` archive was created separately and retained.

## Current Payment source counts

- 259 files under `modules/payment/`.
- 27 PHP page files under `modules/payment/pages/`.
- 36 PHP handler files under `modules/payment/api/`.
- `composer.json` requires PHP >=8.1 and PDO/MySQL plus Google Cloud Vision; local CLI is PHP 8.2.12.

Counts describe the current local checkout, not a deployed build. Current route details are in [`CURRENT_ROUTE_INVENTORY.csv`](CURRENT_ROUTE_INVENTORY.csv); its auth/method columns are static-source hints and still require route-by-route review and runtime tests.

## Route-to-auth dependency audit update

- Reviewed all 63 rows in `CURRENT_ROUTE_INVENTORY.csv` and all 20 rows in `CORE_AND_STUDENT_DEPENDENCY_ROUTES.csv`; every listed source path exists in this checkout.
- Added [`ROUTE_AUTH_DEPENDENCY_MATRIX.csv`](ROUTE_AUTH_DEPENDENCY_MATRIX.csv) with 83 combined rows. It records classification, source-level bootstrap/auth/RBAC/method/CSRF/signature hints, known delegation/object-scope notes, evidence path, and remaining checks.
- Added [`../CORE_AUTH_DEPENDENCY_REPORT.md`](../CORE_AUTH_DEPENDENCY_REPORT.md), [`../AUTH_MIGRATION_RISKS.md`](../AUTH_MIGRATION_RISKS.md), and [`../TEST_WARNING_INVESTIGATION.md`](../TEST_WARNING_INVESTIGATION.md).
- Static review confirms Payment staff auth is coupled to SMS2 Core sessions and Core-backed permission checks; student APIs also depend on Core identity/module access. PayMongo webhook auth is provider-signature based and must remain distinct from browser session/CSRF controls.
- RBAC test's session-path warning was reproduced only with the sandbox default path and disappeared with a process-only isolated writable path; application session security was not weakened or edited.
- The matrix is an audit artifact, not proof of route reachability or complete dynamic behavior. Exact action-by-action authorization, JS callers, service internals, deployed route rules, actor mapping, and normal XAMPP/HostForge runtime checks remain open.

**Gate:** G0 remains **NOT approved**. No application source or database was modified/accessed for this update.

## P0-C — RBAC verification and approval preparation

- Inspected the four source-defined Payment role bundles, canonical permission/alias logic, implemented-capability gate, explicit-grant exceptions, Core permission lookup, permission matrix service, and permission-management ceiling.
- Added [`VERIFIED_PERMISSION_MATRIX.csv`](VERIFIED_PERMISSION_MATRIX.csv) with 55 role-permission assignments. Routes and method details are matched from source literals and current inventory hints; direct method/action/runtime coverage remains subject to route tests.
- Added [`../RBAC_PERMISSION_ANALYSIS.md`](../RBAC_PERMISSION_ANALYSIS.md), [`../SUPERADMIN_ACCESS_POLICY_DRAFT.md`](../SUPERADMIN_ACCESS_POLICY_DRAFT.md), and [`../RBAC_APPROVAL_CHECKLIST.md`](../RBAC_APPROVAL_CHECKLIST.md).
- Identified `billing.bulk.approve` as an unnecessary Accounting Admin dashboard prerequisite in the current source: dashboard is report-only and no distinct active approval route was located. Recommendation is pending Accounting/MIS decision; code was not changed.
- Core `role_permissions` rows were not queried; effective role grants/revocations and duplicate rows in the deployed DB remain unknown.

G0 remains **NOT APPROVED**; no application, database, or production configuration change was made.

## P0-D — Historical staff identity mapping

- Reviewed the 42 actor/reference fields across 28 tables in the supplied static inventory against local Payment schema fragments, migrations, and writer/reader code; documented each in [`ACTOR_IDENTITY_REFERENCE_MATRIX.csv`](ACTOR_IDENTITY_REFERENCE_MATRIX.csv).
- Confirmed current auth uses Core numeric `users.id`/session `user_id` and role keys; no separate Payment staff identity registry was found in inspected source. Authoritative current Core DDL and deployed type/reuse semantics are still unavailable.
- Confirmed the Payment student key is `students.student_id`; `students.user_id` is an external Core/Registrar user reference. These are not interchangeable or staff IDs.
- Added [`../STAFF_ID_MAPPING_SPEC.md`](../STAFF_ID_MAPPING_SPEC.md), [`../ID_COLLISION_ANALYSIS.md`](../ID_COLLISION_ANALYSIS.md), [`../LEGACY_ACTOR_RESOLUTION_DESIGN.md`](../LEGACY_ACTOR_RESOLUTION_DESIGN.md), [`../IDENTITY_MIGRATION_DECISION.md`](../IDENTITY_MIGRATION_DECISION.md), and [`../P0_D_APPROVAL_CHECKLIST.md`](../P0_D_APPROVAL_CHECKLIST.md).
- No authorized sanitized identity extract was available. All duplicate, numeric collision, orphan, deleted/disabled, reassignment and one-to-one mapping results remain **PENDING**; no user or student records were accessed.
- Provisional recommendation: future Payment-owned staff principal namespace plus a source-qualified read-only legacy actor resolver. Same-ID preservation is not justified by current evidence. Historical financial actor fields remain unchanged.

G0 remains **NOT APPROVED**. No code, database, account, or production configuration change was made.

## Known source integrity and deployment gaps

- Root `.htaccess` denies web access to docs, tests, scratch/private paths and sensitive extensions; no rewrite-based Payment router was found in the inspected root/module `.htaccess` files.
- No MariaDB client was available, and no database connection was attempted. The actual deployed schema, server version, and trigger DEFINER privileges remain unverified.
- No deployed source SHA or HostForge stage timeline was available from local files during this pass.
- This baseline does not authorize implementation or deployment. G0 still needs approvals and private/staging evidence listed in the Master Plan.

## P0-F — runtime and integration source audit
- Added runtime/integration artifacts under the rebuild archive. Findings are source verified only; no local XAMPP request, HostForge probe, remote provider call, database access, or financial action was performed.
- Current route/auth matrix contains 83 entries and is carried into ROUTE_RUNTIME_VERIFICATION_MATRIX.csv with every runtime status explicitly pending.
- P0-F host-specific checks and owner approvals remain pending. G0 remains NOT APPROVED.


## P0-G — regression baseline and staging readiness
- Existing test inventory documented in ../TEST_COVERAGE_MATRIX.csv; safe isolated subset rerun on local PHP 8.2.12. Results and the session warning investigation are in ../REGRESSION_BASELINE_REPORT.md.
- Four current-task tests passed (231 + 24 + 24 + 5 checks/assertions). No database service, external provider, live data, staging, or production was used.
- Staging readiness is not established; P0-G approvals and G0 remain pending/not approved.


## P0-H — final G0 readiness assessment
- Reviewed and reconciled the Phase 0 evidence package; evidence levels distinguish source documentation, local test verification, staging, production, and owner approval.
- P0-H recommendation is NO-GO: identity/RBAC approvals, authoritative DDL, deployed schema/triggers, staging/runtime checks, full regression, and rollback evidence remain open.
- See ../G0_READINESS_ASSESSMENT.md, ../PHASE_0_EVIDENCE_REGISTER.csv, ../G0_BLOCKER_REGISTER.csv, ../G0_APPROVAL_MATRIX.csv, ../G0_BLOCKER_RESOLUTION_PLAN.md, ../PHASE_1_HANDOFF_CHECKLIST.md, and ../PHASE_0_FINAL_REPORT.md.
- G0 remains NOT APPROVED; Phase 1 is not authorized.


## BR-02 — staff identity evidence and collision verification
- Existing P0-D design reused and refined. The only Core DDL candidate located is a proposed QA test schema, not authoritative deployed Core identity DDL.
- No identity rows or approved sanitized extract were accessed; all collision/duplicate/orphan/reassignment/lifecycle results remain PENDING.
- G0-05, G0-06, and G0-07 are explicitly linked to BR-02 and remain open. See ../BR02_IDENTITY_VALIDATION_RESULTS.md and ../BR02_OWNER_ACTIONS.md.


## BR-03 — deployed financial schema parity and staging
- Source-derived schema/trigger inventory reused. No authoritative deployed schema export, metadata, or staging authorization was available; parity remains PENDING and restore/tests NOT RUN.
- G0-08/09/10/15/16 are linked to BR-03 in the blocker register; no code/database/config changes were made.


## BR-04 — runtime and REST API verification
- Local PHP CLI 8.2.12 and Apache binary 2.4.58 observed. Payment .env is present with live provider config; loopback DB target is not proven disposable. No HTTP request, DB connection, or external call was made.
- All 83 route/runtime entries remain pending. HostForge deployment and scheduler/webhook evidence unavailable.
- See ../BR04_RUNTIME_VERIFICATION_RESULTS.md and other BR04 documents; G0 remains NO-GO.


## BR-05 — safe test environment isolation
- Docker/Podman/nerdctl unavailable; current local Payment environment cannot be proven isolated. No environment provisioning or app tests performed.
- Evidence and exact owner actions are in ../BR04_BR05_TEST_ENABLEMENT_STATUS.md; G0-10/11/13/14/15/16 linked to BR-05.

