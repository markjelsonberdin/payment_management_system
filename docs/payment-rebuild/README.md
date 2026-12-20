# Payment Rebuild Documentation Index

## Current Authoritative Guide (Updated 2026-12-20)
The authoritative documentation index is [`docs/README.md`](../README.md), and the active rebuild blueprint is [`docs/SMS2_REBUILD_MASTER_VISION.md`](../SMS2_REBUILD_MASTER_VISION.md). The four locked business-rule specifications are:
- [`docs/sms2-billing-process.md`](../sms2-billing-process.md)
- [`docs/sms2-fee-setup-specification.md`](../sms2-fee-setup-specification.md)
- [`docs/school-sales-business-rules.md`](../school-sales-business-rules.md)
- [`docs/sms2-payment-concern-specification.md`](../sms2-payment-concern-specification.md)

The earlier October 2026 `MASTER_REBUILD_PLAN.md`, `00-baseline/REBUILD_BLUEPRINT.md`, `01-decisions/PERMISSION_CATALOG.md`, and `01-decisions/RBAC_MATRIX_DRAFT.md` were deleted as superseded 4-role drafts. Technical evidence, test reports (`03-tests/`), architecture specs (`05-architecture/`), and historical Phase 0 records remain below for reference.

## Phase 0 status
- P0-A source baseline: complete as a local snapshot.
- P0-B route/auth dependency audit: documented.
- P0-C source RBAC review: documented; owner sign-off pending.
- P0-D staff identity mapping design: documented; sanitized mapping evidence and approval pending.
- P0-E financial schema/trigger source audit: documented; deployed schema comparison and staging restore pending.
- P0-F runtime/integration verification: pending.
- P0-G regression baseline: pending.
- G0 implementation approval: **NOT APPROVED**.

P0-E evidence is in `FINANCIAL_SCHEMA_BASELINE.md`, `00-baseline/TABLE_CONSTRAINT_INVENTORY.csv`, `FINANCIAL_TRIGGER_AUDIT.md`, `FINANCIAL_INVARIANT_MATRIX.csv`, `SCHEMA_COMPATIBILITY_REPORT.md`, `STAGING_RESTORE_TEST_PLAN.md`, `DATABASE_MIGRATION_RISK_REGISTER.md`, and `P0_E_APPROVAL_CHECKLIST.md`.

Never use a full database dump as documentation or staging input. The route inventory is a dated snapshot; use current source scans for implementation. Do not treat claims in visual references as verified production facts.

## P0-F runtime and REST API integration
- P0-F source review: documented; actual local runtime verification pending.
- HostForge/staging reachability, deployed PHP/extensions, job schedule, webhook readiness, and remote API contracts are not verified.
- See RUNTIME_ENVIRONMENT_BASELINE.md, ROUTE_RUNTIME_VERIFICATION_MATRIX.csv, API_INTEGRATION_CONTRACT_MATRIX.csv, EXTERNAL_DEPENDENCY_REPORT.md, BACKGROUND_JOB_AND_WEBHOOK_INVENTORY.csv, SESSION_AND_AUTH_BOUNDARY_REPORT.md, P0_F_RUNTIME_RISKS.md, and P0_F_APPROVAL_CHECKLIST.md.


## P0-G regression baseline and staging readiness
- P0-G safe local subset rerun: 4 isolated tests PASS. Historical counts are separately labeled; see REGRESSION_BASELINE_REPORT.md.
- Staging readiness, schema restore, browser UAT, MariaDB integration and HostForge runtime remain pending.
- See TEST_COVERAGE_MATRIX.csv, STAGING_ENVIRONMENT_REQUIREMENTS.md, STAGING_TEST_EXECUTION_PLAN.md, SECURITY_REGRESSION_CHECKLIST.md, FINANCIAL_REGRESSION_CHECKLIST.md, P0_G_RISK_REGISTER.md, and P0_G_APPROVAL_CHECKLIST.md.
- G0 remains **NOT APPROVED**.


## P0-H final G0 assessment
- Formal recommendation: **NO-GO; G0 NOT APPROVED; Phase 1 not authorized.**
- Consolidated package: G0_READINESS_ASSESSMENT.md, PHASE_0_EVIDENCE_REGISTER.csv, G0_BLOCKER_REGISTER.csv, G0_APPROVAL_MATRIX.csv, G0_BLOCKER_RESOLUTION_PLAN.md, PHASE_1_HANDOFF_CHECKLIST.md, and PHASE_0_FINAL_REPORT.md.
- P0-H is a documentation consolidation only; it does not authorize runtime probes, database access, code changes, migration, or production cutover.


## BR-01 RBAC & Security Approval
- Owner review package and decision register prepared; G0-01 through G0-04 remain open and pending.
- No MIS, Accounting, Security approval or deployed effective-grant evidence was supplied; source ceilings are not deployed grants.
- See BR01_OWNER_REVIEW_PACKAGE.md, BR01_EVIDENCE_AND_STATUS.md, and RBAC_APPROVAL_DECISION_REGISTER.csv.
- G0 remains **NO-GO**.


## BR-02 staff identity evidence
- BR-02 remains OPEN; G0-05, G0-06, and G0-07 remain blocked/pending.
- No approved sanitized extract or authoritative deployed Core identity DDL was supplied; collision and lifecycle results are PENDING, not zero.
- See BR02_IDENTITY_VALIDATION_RESULTS.md and BR02_OWNER_ACTIONS.md; existing P0-D specs were refined, not duplicated.
- G0 remains **NO-GO**.


## BR-03 deployed schema parity and staging
- BR-03 remains OPEN; G0-08/09/10/15/16 are linked and remain pending/blocked.
- Reused P0-E source inventory; no production extraction or staging restore/test performed.
- See the four BR03_* result and owner-action documents. Deployed parity is PENDING; staging tests are NOT RUN.
- G0 remains **NO-GO**.


## BR-04 runtime and REST API verification
- BR-04 remains OPEN; G0-10 through G0-15 have runtime/staging dependencies still pending.
- Local CLI PHP and Apache binary versions were observed. The .env has live provider configuration and the DB is not proven test-isolated; therefore no application HTTP requests were made.
- All 83 routes remain PENDING runtime verification; see BR04_* evidence documents.
- G0 remains **NO-GO**.


## Safe test environment / BR-05 enablement
- Readiness is **BLOCKED**: container runtime and owner authorization unavailable; current Payment .env contains live provider configuration and the local DB is not proven disposable.
- No application routes or financial/provider tests were run. See SAFE_TEST_ENVIRONMENT_PLAN.md, TEST_ISOLATION_CHECKLIST.md, TEST_ENVIRONMENT_READINESS_RESULTS.md, and BR04_BR05_TEST_ENABLEMENT_STATUS.md.
- G0 remains **NO-GO**.


## G0 ownership and sandbox strategy (2026-10-27)
- Payment owns its application architecture/source, Payment schema and trigger evidence, sandbox, mocks, Payment-side provider clients, HostForge deployment/runtime evidence, QA execution, release preparation and technical G0 recommendation.
- External owners are required only for matters in their authority: Core identity data/DDL/effective Core grants, Registrar/Student Portal service contracts/data, and Accounting financial policy or financial acceptance. The blocker and approval matrices identify the precise boundary; no generic external DBA/Release approval is assumed where Payment controls the environment.
- Sandbox development and production cutover are separate gates. A sandbox pass authorizes only listed tests in an isolated disposable environment; it does not authorize Phase 1, application architecture changes, HostForge deployment changes, production access or cutover.
- Recommended path is a dedicated local VM (Hyper-V if enabled; otherwise VirtualBox or approved equivalent), fresh MariaDB, synthetic records, isolated sessions/storage, mocks, and default-deny egress. Current readiness remains BLOCKED: no VM or manager was detected in the inspected workspace and the existing application config is unsafe for test requests. No application probes were run.
- See `SAFE_TEST_ENVIRONMENT_PLAN.md`, `TEST_ISOLATION_CHECKLIST.md`, `TEST_ENVIRONMENT_READINESS_RESULTS.md`, `BR04_BR05_TEST_ENABLEMENT_STATUS.md`, `G0_BLOCKER_REGISTER.csv`, `G0_APPROVAL_MATRIX.csv`, and `G0_BLOCKER_RESOLUTION_PLAN.md`. G0 remains **NO-GO**; Phase 1 remains **NOT AUTHORIZED**.
