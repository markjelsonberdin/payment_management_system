# G0 Readiness Assessment — Payment Rebuild Phase 0

**Assessment date:** 2026-10-27  
**Recommendation: NO-GO. G0 is NOT APPROVED. Phase 1 is not authorized.**

## Executive assessment

P0-A through P0-G produced a useful source-based baseline and a limited local regression sample. They did not establish deployed runtime behavior, authoritative deployed schemas, identity collision safety, owner-approved permissions, or staging rollback readiness. The decision rule for this assessment is that any missing mandatory evidence or pending Security/Identity approval is NO-GO.

## Evidence consistency review

| Area | Reconciled evidence | Level | Remaining issue |
|---|---|---|---|
| Source baseline | Checkout branch/HEAD, dirty paths, local PHP CLI and source counts recorded in `00-baseline/SOURCE_BASELINE.md` | Source documented | Deployment SHA/runtime not available; rerun baseline if source changes |
| Routes/auth | 83 combined route/auth entries; 83 copied to runtime matrix | Source documented | All runtime entries remain PENDING; route reachability/verb behavior not tested |
| RBAC | 55 source-derived role-permission assignments | Source documented; local tests verified selected role rules | MIS/Accounting and Security approvals plus deployed effective grants missing |
| Identity | 42 actor fields across 28 tables and provisional source-qualified design | Source documented | No approved sanitized mapping extract, collision analysis, authoritative Core identity DDL, or sign-off |
| Payment schema | 49 table names reconcile to 44 local DDL + five migration candidates | Source documented | Exact deployed schema and migration state not compared |
| Triggers | Four financial trigger bodies documented from source | Source documented | Deployed bodies/order/definer privileges and target-version tests pending |
| API contracts | Core/Registrar/PayMongo/Vision/outbox source contracts inventoried | Source documented | Contract approval, remote test/mocks and runtime auth/timeout/retry evidence pending |
| Regression | 53 test/preflight files inventoried; four isolated tests rerun PASS (231+24+24+5) | Local test verified for those exact suites only | Full financial/security suite and staging tests pending; session warning resolved only for test process |
| Staging/rollback | Synthetic staging requirements and procedure documented | Source documented | No staging provisioning, schema restore, synthetic workflow, or rollback rehearsal |

No evidence is labeled staging-verified or production-verified. No owner approval is recorded.

## G0 acceptance criteria

G0 may be considered for GO only when all of the following are evidenced and signed by the responsible owners:

1. Current source/deployment baseline is pinned; route map reconciles to actual deployed entry points and critical auth/method behavior is tested.
2. MIS/Core Identity, Accounting, and Security approve the four-role RBAC matrix, superadmin boundary, object/shift scopes, maker-checker rules, and deployed effective grants; tests prove deny-by-default and no privilege escalation.
3. Authoritative Core identity DDL and approved sanitized mapping evidence establish ID namespaces, uniqueness/collision/orphan/reassignment results; every exception is adjudicated. Historical actor columns and financial records remain unchanged unless separately approved.
4. DBA supplies exact deployed Payment schema metadata; all 49 tables, constraints/indexes/migrations and four triggers reconcile to an approved baseline. Trigger definers/privileges and MariaDB compatibility are proven in staging.
5. Approved isolated staging restore using schema-only DDL and synthetic data succeeds on target-compatible versions; isolation, backup, and rollback are demonstrated.
6. API owners approve contracts for Core, Registrar, PayMongo webhooks, OCR, audit/outbox and notification services; staging/mocked checks cover authentication, authorization, timeout, retry, idempotency, errors, and ownership.
7. Full required security and financial regressions pass with synthetic fixtures and before/after control totals; no duplicate posting, unauthorized access, unexplained balance variance, or unintended mutation.
8. Host/runtime and scheduler/webhook configuration are verified only in authorized environments; all required runtime routes/roles pass.
9. MIS, Accounting, Security, DBA, QA, Development, and Release/Deployment owners sign their approval scopes. A separate authorized decision authority records G0 GO and Phase 1 scope/rollback boundaries.

## Decision

Current evidence fails criteria 1–9 in material ways. This is a readiness assessment, not an authorization to implement, migrate, or probe production. Continue with the ordered blocker plan and reassess only after evidence is attached.
