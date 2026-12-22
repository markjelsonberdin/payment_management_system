# ADR-001: Microservices-First Target, Hybrid Migration Path

| Field | Value |
|---|---|
| Status | **APPROVED** |
| Decided by | Owner (Jay), 2026-11-16 |
| Supersedes | The "modular monolith first" wording (withdrawn 2026-11-14) and the P2 "after integration" order in `ROADMAP_CHECKLIST_2026-11.md` |
| Applies to | `CLAUDE.md` section 3 (Architecture Rules) |

## Context

The Payment system is moving from a module inside the SMS2 PHP application to independently deployable services. Integration with Registrar, SMS2/Core, and Student Portal is planned right after 2026-11-30. The owner asked to put the microservice shift first, so the system is more stable when integration starts.

Three options were considered on 2026-11-16:

1. Payment as one independent service; internal modules are not planned as services.
2. **Hybrid:** Payment is one independent service now; inside it, the modules are future services with their own tables, talking only through APIs or events; extraction happens one service at a time.
3. Split Payment into many services before integration.

Option 3 was rejected for now. Billing, allocation, and receipts commit in one database transaction today. Splitting them before the contracts, workers, and deployment are ready would need distributed transactions, and that brings double-posting and balance risk. The deadline and the current hosting state (HostForge) also do not support it.

## Decision

**Option 2 (Hybrid)**, with these conditions:

1. **Target = microservices-first**, per the Project instructions §3.
2. **Payment is already one independent service** toward SMS2, Registrar, and Student Portal. It talks to them through REST only.
3. **Inside Payment, the modules are future services.** Each has its own tables and talks to the others only through APIs or events.
4. **A temporary modular build is a controlled migration step only, never the target.**
5. **No extraction is promised before 2026-11-30.** The timing of the first extraction is decided after M0, based on the HostForge deployment answers.
6. **Never Billing or Payment/Ledger first.** The first extraction must be a lower-risk service.

## Consequences

- New code must already respect service ownership:
  - no shared tables across future services;
  - no cross-service database writes;
  - one context calls another only through that context's contract (PHP interface now, versioned REST or event later). FS-T11's `PublishedFeeScheduleReader` follows this rule.
- The existing contracts already fit this rule. Examples: `TermActivityReader`, `TermCloseBlockerReader`, `TermDraftArchiver`, and `FeeApplicabilityScopeProvider`. Each must get a versioned API or event form before its service is extracted.
- Before any service is deployed on its own, it must pass the readiness check in `CLAUDE.md` section 3: data ownership, API contracts, failure handling, deployment process, operational ownership, and migration/rollback strategy.
- The audit outbox (`payment_audit_outbox`) is the starting point for events between services. It needs a durable worker that does not depend on a browser request.
- `ROADMAP_CHECKLIST_2026-11.md` section P2 is no longer "after integration". The boundary work runs now. Only the extraction timing waits for M0.

## Open items

- M0 task scope and HostForge deployment answers. These decide when the first extraction happens.
- Which service is extracted first. Candidates named so far: Notifications or OCR. Billing and Payment/Ledger are excluded.

---

## M0 findings (PROPOSED), 2026-11-16

This section adds to the decision above; it does not change it. Everything here is PROPOSED until the owner approves it. The evidence is in `docs/payment-rebuild/05-architecture/`:
- `SERVICE_INVENTORY.md`
- `DATA_OWNERSHIP_MATRIX.csv`
- `BOUNDARY_VIOLATIONS.md`
- `DEPLOYMENT_CONSTRAINTS.md`
- `EXTRACTION_PLAN.md`

### What M0 found (ACTUAL)

- **Baseline.** `origin/main` (`80dcc2b1`) has 36 commits that are not in the rebuild branch (`87ba39a`). The extraction baseline must be decided first (V-00, Q-1).
- **Payment and Student Portal are still in-process.** The ADR states that Payment talks to Student Portal through REST only; that is the TARGET. ACTUAL: Student Portal is in the same codebase and deployment. It writes `payments` (4 places), reads Billing and Ledger tables, and loads Payment classes (V-04). Core also opens the Payment database directly (V-07).
- **No single posting path.** Payment posting is not owned by the Ledger: Gateway, Cashier, Evidence, and Student Portal write `payments` directly (V-01).
- **Billing and Ledger are fused in the database.** A trigger on `payment_allocations` updates `billing_items`, and the allocation service updates `billing` in the same transaction (V-02). This confirms "never Billing or Payment/Ledger first".
- **Coupling.** 27 foreign keys and 391 SQL references cross the proposed service owners.
- **Clean candidates.**
  - Notification has no crossing foreign key.
  - Fee Catalogue and Policy is written by no other context.

### Owner answers and scope decision, 2026-11-16

**Scope (APPROVED by the owner, 2026-11-16).**
- **What the repository holds.** The Payment repository holds the landing page, login (staff identity and access), and the Payment Management System.
- **Student Portal.** Student Portal belongs to another department. It is an **external consumer** of Payment `/api/v1`.
- **`modules/student-portal` is FROZEN.** It gets no new features and keeps running until the other department's portal uses the Payment API. It is then removed from this repository and its deployment.
- **Its writes.** The module's direct writes to `payments` (V-01, V-04) move behind the Payment service layer: the Ledger contract `changePendingStatus`, EXTRACTION_PLAN.md S0-2 and S0-8.

**HostForge (ACTUAL, verified by the owner from the dashboard).** Real host and database names are not recorded; the placeholders below stand in for them.

| Item | Answer |
|---|---|
| Build | Dockerfile, PHP 8.2, port 8000, health `/health.php`, auto-deploy on push, restart "always" |
| Q-2 (several apps) | The "Root directory" setting supports monorepo apps per subdirectory, so **likely yes**. Adding a second app is not yet confirmed. |
| Q-3 (database servers) | **Several:** three MariaDB instances (general, Payment, SMS2) at `<general-db-host>.internal`, `<payment-db-host>.internal`, and `<sms2-db-host>.internal` |
| Q-4 (internal networking) | **Yes for databases.** App-to-app networking is UNKNOWN. |
| Q-5 (per-app secrets) | **Yes.** Environment variables per app, with a secret flag and environment tags. |
| Q-6 (scheduler or worker) | UNKNOWN |
| Q-7 (`/data` persistent volume) | UNKNOWN |

**Effects (PROPOSED).**
- Each extracted service would be a subdirectory app, with its data on the Payment DB instance and its own limited user (if Q-3b allows).
- Notification and the OCR worker still wait for Q-2 (confirmation) and Q-6.
- New open questions:
  - Q-11: PHP 8.2 on the dashboard vs `php:8.4` in the `Dockerfile`.
  - Q-12: which instance holds which database.
  - Q-13: what happens to code outside the approved scope, such as the research features and `modules/user-management`.
- **Q-1 (baseline branch) is still open. Nothing is merged.**

### Financial-invariant protections (PROPOSED rules for every split)

1. **No distributed transactions.** Every money change (posting, allocation, balance, receipt number, reversal) commits in **one** database transaction of **one** owning service. No two-phase commit, no XA, and no cross-database transaction.
2. **Transactional outbox.** A service that must tell another service about a change writes an outbox row in the same transaction as the change. A worker delivers it at least once.
3. **Idempotency at every boundary.** Every command between services carries an idempotency key, for example the PayMongo event id, the cashier transaction id, or a UUID correlation id. The receiver stores it under a unique key and returns the first result on replay. Event consumers de-duplicate on event id.
4. **Compensating actions, append-only.** A failure after a partial step is corrected by a new record, never by editing history. Examples: a reserved OR number that is never posted gets a void record; a gateway payment that the Ledger refuses stays in a "needs review" state with an alert. This follows CLAUDE.md §7 ("preserve immutable financial history").
5. **Fail closed.** When a dependency is down, a money-changing request stops with a clear error and creates nothing. Examples: no billing without the published fee schedule; no posting without the Ledger. Already committed records are never rolled back by a routing rollback.
6. **Reconciliation jobs.** Each boundary that replaces a foreign key or a trigger gets a scheduled check that counts and sums both sides. A mismatch raises an alert. It is never auto-fixed.
7. **Billing and Ledger stay co-deployed** until the balance in `billing_items` and `billing` is an event-fed projection with reconciliation and has passed the full financial regression. They may stay one financial core if that never holds.

### Impact on the 2026-11-30 checklist (`ROADMAP_CHECKLIST_2026-11.md`)

| P0 item | Change |
|---|---|
| A. Owner decisions | **Added:** Q-1 (baseline branch) and Q-2 to Q-10 (HostForge answers in DEPLOYMENT_CONSTRAINTS.md). The other decisions are unchanged. |
| B. FS-T11 | **Unchanged in scope.** It is now written explicitly as the Fee Catalogue contract with an in-process and a future HTTP implementation (EXTRACTION_PLAN.md, "Where FS-T11 fits"). |
| B. Float fix, concurrency flake, 11.8 test | Unchanged |
| C. FS-T12 to FS-T15 (billing) | Unchanged in scope. FS-T13 must read prices only through `PublishedFeeScheduleReader` (V-10). |
| D. Money regression | **Added:** S0-2, the Ledger posting contract in-process (V-01, V-03), with the full payment regression. It is the largest new item; if time is short, it moves to December before any Gateway or Cashier extraction. |
| E. `/api/v1` contracts | **Changed:** written per owning service with a gateway route table (EXTRACTION_PLAN.md). Student Portal endpoints are included (V-04). |
| F. Security and operations | **Added:** service tokens and delegated student identity (S0-7). The HostForge read-only checks now include Q-2 to Q-10. |
| P2 (old) microservice list | Replaced by `EXTRACTION_PLAN.md`. No extraction before 2026-11-30 (unchanged, APPROVED). |
