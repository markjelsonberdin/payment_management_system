# SPEC-A1 — Architecture and Service Boundaries

| Field | Value |
|---|---|
| Spec ID | SPEC-A1 |
| Status | **APPROVED** by the project owner on 2026-11-24 (revision 3; revision 4 records the owner's split of S0-2b, 2026-11-24). A1-1 to A1-7 answered by the owner (2026-11-24). A1-4a (which outside scheduler in production) is deferred to go-live (SPEC-A4), not needed for coding |
| Layer | L4 Architecture (SDD-00 §3) |
| Revision | 4 — 2026-11-24 |
| Task | SDD-T13 (documentation only; no code, schema, branch, or database changed) |
| Governance | G0: NO-GO, P1: UNAUTHORIZED. Unchanged |
| Sources read | GitHub remote, read-only, 2026-11-24 (full clone): `rebuild/future-payment-system` @ `c8168cb` (contains `main` `80dcc2b`, `merge/baseline-80dcc2b` `eae4c39`, `ledger/s0-2a-posting-contract` `919a714`, `merge/fs-t12-into-rebuild` `016daa8`): `CLAUDE.md` §3; `01-decisions/ADR-001_MICROSERVICES_FIRST_HYBRID.md`; `05-architecture/SERVICE_INVENTORY.md`, `DATA_OWNERSHIP_MATRIX.csv`, `BOUNDARY_VIOLATIONS.md`, `DEPLOYMENT_CONSTRAINTS.md`, `EXTRACTION_PLAN.md`; `PROGRESS.md`; `03-tests/S0-2a_LEDGER_POSTING_CONTRACT_REPORT.md`; `modules/payment/includes/ledger/PaymentLedgerPosting.php`. `arch/logical-system-architecture` @ `32dd88a` (**not merged** into the rebuild line): `LOGICAL_SYSTEM_ARCHITECTURE.md`, `API_CONTRACT_CATALOGUE.md`, `SECURITY_ARCHITECTURE.md`, `DATA_OWNERSHIP_TARGET.csv`. SDD-00 rev 2 (C-2); SPEC-00 rev 5; SPEC-02 rev 3; SPEC-20, 21, 30, 31, 40, 41, 42 (all APPROVED) |

---

## 1. Purpose and scope

SPEC-A1 is the single approvable statement of **which service owns what, how the services talk, and how the system is deployed**, so that coding can start without building in the wrong place.

It does **not** redo the earlier architecture work. M0 (2026-11-16) and the logical architecture (2026-11-17) already did the analysis; most of it is still PROPOSED. This spec collects it, adds what the approved specs (SPEC-20 to SPEC-42) now require, and asks the owner to approve it in one place.

**Out of scope:** per-service data models (SPEC-A2), security controls (SPEC-A3), HostForge deployment details (SPEC-A4), migration and cutover (SPEC-A5), test strategy (SPEC-A6), external API paths (SPEC-90).

## 2. Rules that already bind this spec (APPROVED)

| ID | Rule | Source |
|---|---|---|
| A-1 | **Target is microservices-first.** A modular build inside one application is allowed only as a controlled migration step, never as the target | Project instructions §3; ADR-001 (APPROVED 2026-11-16) |
| A-2 | **Hybrid path:** Payment is one independent service toward Core, Registrar, and Student Portal (REST only). Inside it, the modules are future services: each owns its tables and talks to the others only through contracts (PHP interface now, REST or events later) | ADR-001 decision 2–3 |
| A-3 | **Billing and Payment/Ledger are never extracted first** | ADR-001 decision 6 |
| A-4 | **Receipt is merged into Collections & Cashier.** Target: **10 business services + 1 edge gateway** | SDD-00 C-2 (APPROVED 2026-11-19) |
| A-5 | Repository scope: landing page, staff login (Identity & Access), and the Payment Management System. **Student Portal is external** (another department) and consumes `/api/v1`; `modules/student-portal` is FROZEN | ADR-001 scope (APPROVED 2026-11-16) |
| A-6 | Gap decisions: Student Portal external (G-1); Departmental Fees price list in Fee Catalogue (G-2); adjustments in Billing, Student Credit Ledger in Payment & Ledger (G-3); Billing owns the Enrollment adapter (G-4) | Logical architecture §8 (APPROVED 2026-11-17) |
| A-7 | Every posted payment goes through one Ledger contract, `postPayment` | SPEC-30 §5 (APPROVED); S0-2a (built) |
| A-8 | Money is integer centavos or exact DECIMAL; no float | Project invariant 1 |

## 3. The services (TARGET; A1-1)

```mermaid
flowchart TB
    subgraph EXT["External systems"]
        SP["Student Portal<br/>(other department)"]
        CORE["SMS2 / Core"]
        REG["Registrar / Enrollment"]
        PM["PayMongo"]
        GV["Google Cloud Vision"]
        AUB["AUB (emailed file)"]
        SMTP["Email (SMTP)"]
    end
    GW["API Gateway (edge)<br/>/api/v1 · /internal/v1"]
    subgraph PMS["Payment Management System"]
        IAM["1 Identity & Access"]
        FEE["2 Fee Catalogue & Policy"]
        subgraph FC["Financial Core (co-deployed)"]
            BILL["3 Billing & Assessment"]
            LED["6 Payment & Ledger"]
        end
        CASH["4 Collections & Cashier<br/>(+ Receipts)"]
        PGW["5 Payment Gateway"]
        EVD["7 Evidence & OCR<br/>(+ AUB reconciliation)"]
        NTF["8 Notification"]
        RPT["9 Reporting & Analytics"]
        AUD["10 Audit & Operations"]
    end
    SP --> GW
    REG --> GW
    GW --> BILL
    GW --> LED
    GW --> PGW
    GW --> EVD
    FEE -- "published fee schedule" --> BILL
    CASH -- "postPayment(CASHIER)" --> LED
    PGW -- "postPayment(GATEWAY)" --> LED
    EVD -- "postPayment(CONCERN)" --> LED
    LED -- "payment.posted" --> CASH
    LED -- "payment.posted" --> NTF
    LED -- "payment.posted" --> BILL
    PGW <--> PM
    EVD <--> GV
    AUB -.-> EVD
    NTF --> SMTP
    CORE <--> IAM
```

| # | Service | Owns (TARGET) | Approved specs it implements | ACTUAL today |
|---|---|---|---|---|
| 1 | Identity & Access | Staff login, MFA, roles and permissions, service tokens, delegated student identity | SPEC-02 (RBAC, SoD); SPEC-80 later | Permission management in Payment; login and session in Core (V-06) |
| 2 | Fee Catalogue & Policy | Academic Year and Term, Fee Catalogue, Fee Schedule Versions, school-item price list, payment fee policy, departmental fee prices | J5, FS-01 to FS-09; SPEC-10, SPEC-11, SPEC-12 (planned) | Exists; newest code, with contracts and an outbox |
| 3 | Billing & Assessment | Assessments, billing items, bulk billing, adjustments, SOA, Enrollment adapter | SPEC-20, SPEC-21 (adjustments) | Exists |
| 4 | Collections & Cashier (+ Receipts) | Walk-in collection, Close my day, school-item sales, **one receipt series** for every channel | SPEC-31 | Exists; writes `payments` directly (V-01) |
| 5 | Payment Gateway | QR Ph intents, PayMongo calls and webhooks, active-QR holds, "Check with PayMongo" | SPEC-40 | Exists; webhook already posts through the Ledger (S0-2a) |
| 6 | Payment & Ledger | Posted payments, allocations, reversals, refunds, Student Credit Ledger, "Needs attention" | SPEC-30, SPEC-21 (credit, refunds) | `postPayment` built for GATEWAY (S0-2a); CASHIER and CONCERN refused until S0-2b and S0-2c |
| 7 | Evidence & OCR | Payment concerns, evidence files, OCR, **AUB file import and matching** | SPEC-41, SPEC-42 | Exists; concern approval writes `payments` directly (V-01); matching never called (G-42.1) |
| 8 | Notification | Email and in-app notices, delivery records and retries | SPEC-50 (planned) | Partial; email through Core `mail.php` |
| 9 | Reporting & Analytics | Read models, dashboards, exports | SPEC-60 (planned) | Direct queries into other services' tables (V-13) |
| 10 | Audit & Operations | Audit events from every service, jobs, alerts | SPEC-70 (planned) | One shared outbox (V-08) |
| — | API Gateway (edge, not a business service) | `/api/v1` routing for external systems, `/internal/v1` routing between extracted services, one owner per path | SPEC-90 (planned) | `/api/v1` exists only as drafts outside the repository |

**Financial Core (A1-2).** Billing & Assessment and Payment & Ledger stay **co-deployed in one database transaction**. Today a trigger on `payment_allocations` updates `billing_items`, and allocation updates `billing` directly (V-02). They split only when the balance becomes an event-fed projection with reconciliation and passes the full financial regression; they may stay one financial core if that never holds (ADR-001 M0 rule 7).

## 4. How services talk (TARGET)

| Rule | Detail |
|---|---|
| C-1 Contract first | A service calls another only through that service's contract. Today the contract is a **PHP interface with an in-process implementation** (for example `PaymentLedgerPosting`, `PublishedFeeScheduleReader`). After extraction, an HTTP client implements the **same interface**; callers do not change |
| C-2 One owner per table | Only the owning service writes its tables. New code never writes, and never joins on, another service's tables |
| C-3 One owner per money change | Every money change (posting, allocation, receipt number, reversal, refund) commits in **one transaction of one service**. No distributed transactions, no two-phase commit |
| C-4 Events through an outbox | A service that must tell others about a change writes an outbox row in the **same transaction**. A worker delivers it at least once; consumers de-duplicate on the event id |
| C-5 Idempotency at every boundary | Every command carries a key: PayMongo reference, cashier transaction id, `concern:{id}`. A replay returns the first result |
| C-6 Fail closed | When a dependency is down, a money-changing request stops with a clear error and creates nothing |
| C-7 Reconcile, never auto-fix | Each place where a foreign key or trigger is replaced by a contract gets a scheduled count-and-sum check; a mismatch raises an alert |
| C-8 After extraction | Internal calls use `/internal/v1/...` with a service token and the same correlation id; external calls use `/api/v1/...` through the gateway |

### 4.1 Contracts the approved specs need

| Contract | Provider → consumers | Spec | State |
|---|---|---|---|
| `postPayment(GATEWAY)` | Ledger ← Gateway | SPEC-40, SPEC-30 | **ACTUAL** (S0-2a) |
| `postPayment(CASHIER)` | Ledger ← Collections | SPEC-31 | TARGET (S0-2b) |
| `postPayment(CONCERN)` | Ledger ← Evidence | SPEC-41 §7.1 | TARGET (S0-2c) |
| **Fee selection on `postPayment`** (`SELECTED_ITEMS`: Fee Group or specific fees) | Ledger | SPEC-30 LD-3, SPEC-41 E-4 | **Gap G-A1.1**: `PostPaymentCommand` has no selection today; allocation is general |
| `changePendingStatus` | Ledger ← Gateway (set-up), Student Portal (frozen) | SPEC-40 | Built; callers move in S0-2d, S0-2e |
| `payment.posted` event | Ledger → Collections (digital receipt), Notification, Billing (payment step), Reporting | SPEC-31 K-13, SPEC-40, SPEC-41 | TARGET (S0-5, Ledger outbox) |
| Student outstanding items (read) | Billing → Collections, Gateway, Evidence | SPEC-20, SPEC-40, SPEC-41 | TARGET |
| Active-QR holds (read) | Gateway → Collections | SPEC-40 DP-3 (fees in an active QR are locked at the Cashier) | TARGET |
| Cancel intent at PayMongo; "Check with PayMongo" | Gateway (called from the Ledger detail screen) | SPEC-40 DP-2, PG-8 | TARGET |
| Published fee schedule (read) | Fee Catalogue → Billing | FS-T11 | ACTUAL (`PublishedFeeScheduleReader`) |
| Term close blockers | Ledger and Evidence (open AUB rows) → Fee Catalogue | J5.25, SPEC-42 §7 | Ledger ACTUAL (`PaymentTermCloseBlockerReader`, reads AUB rows directly, G-42.7); Evidence API TARGET |
| Adjustment → credit | Billing → Ledger (Student Credit Ledger) | SPEC-21 | TARGET |
| Notification requests | Every service → Notification (events) | SPEC-50 | TARGET |
| Audit events | Every service → Audit & Operations (its own outbox) | SPEC-70 | Shared outbox today (V-08) |

## 5. Background jobs (A1-4)

Several approved rules need work that runs **without a browser request**:

| Job | Spec | How often |
|---|---|---|
| Expire QR attempts; automatic "check with PayMongo" for missing webhooks | SPEC-40 PG-6 | Every 15 minutes |
| OCR after a concern is submitted | SPEC-41 OC-2 | Soon after each submission |
| Outbox delivery (`payment.posted`, notifications, audit) | C-4 | Every minute or so |
| Email sending with retries | SPEC-50 | With the outbox |
| Evidence retention deletion | SPEC-41 RT-5 | Daily |
| Reconciliation count-and-sum checks | C-7 | Daily |

**ACTUAL:** no scheduler or worker exists in the repository. Only a CLI script exists (`dispatch-managed-billing-notifications.php`). **Q-6 answered by the owner (2026-11-24): HostForge has no scheduler or worker.** This is a dependency of three approved specs.

**How jobs run (A1-4 APPROVED: option B):**

| ID | Rule |
|---|---|
| J-1 | **One job runner**, two triggers. **Production:** a protected endpoint `POST /internal/v1/jobs/run` that an **outside scheduler** calls every few minutes. **Local (XAMPP):** **Windows Task Scheduler** runs the same runner through the PHP CLI |
| J-2 | The endpoint accepts only HTTPS `POST` with a **secret token in a header** (never in the URL), compared in constant time. The token is a per-app secret on HostForge; it is never logged. Wrong or missing token → 404 with no detail. Rate-limited |
| J-3 | **Each job is safe to run twice:** a lease (lock row with an expiry) per job name, so two overlapping calls never do the same work, and the work itself is idempotent (C-5) |
| J-4 | **Each run is bounded:** a small batch and a time budget (for example about 20 seconds), then it stops and leaves the rest for the next call. It returns counts only, no student data |
| J-5 | **Correctness never depends on the job running on time.** A late or missed run only delays cleanup, emails, or suggestions. Examples: a QR attempt is expired by its own `expires_at` time when anything reads it, not by the job (SPEC-40); the Officer's "Check with PayMongo" button still works when the job is late (PG-8) |
| J-6 | **Missed runs are visible:** each job records its last successful run; MIS Admin's operations page shows a warning pop-up when a job has not run for 30 minutes (SPEC-70) |

**Choosing the outside scheduler (A1-4a, deferred to go-live, SPEC-A4).** Candidates: GitHub Actions scheduled workflows, or an outside cron service. Facts that matter, found 2026-11-24: GitHub's shortest schedule is every 5 minutes, runs can be delayed under load or even dropped, and scheduled workflows run only on the repository's **default branch** (here `main`, the production line). J-5 and J-6 make the design safe with any of them. No production scheduler is set up before G0 and P1 allow it.

## 6. Deployment shape (A1-3)

| Stage | What runs | When |
|---|---|---|
| **Now (Hybrid, A1-3 APPROVED)** | One Payment application (the current Docker image on HostForge, PHP, one Payment database on the Payment DB instance). All 10 services run **in-process**, separated by folders, contracts, and table ownership | ACTUAL shape; boundaries enforced by C-1 to C-7 |
| **First extraction** | One low-risk service as its own HostForge app (a subdirectory app with its own Dockerfile, health check, and secrets): **Notification** first, then the **OCR worker** | Only after Q-2 (second app confirmed), Q-6 (worker) and the readiness check in `CLAUDE.md` §3 |
| **Later** | Fee Catalogue, Audit, Gateway, Reporting, Collections; the Financial Core last or never | EXTRACTION_PLAN.md order |

Each extraction follows **contract first, process split second, data split last**, and rollback means pointing the gateway route back to the in-process implementation (EXTRACTION_PLAN.md rules 2–4).

**Open HostForge questions that block extraction (not coding):** Q-2 second app, Q-3b own database or limited user, Q-4b app-to-app networking, Q-6 worker, Q-7 persistent volume, Q-8 MariaDB version, Q-11 PHP 8.2 vs 8.4, Q-12 which instance holds which database.

## 7. Where new code goes (A1-5)

**ACTUAL:** plain PHP 8 with `require_once` (no namespaces, no autoloader, no framework). `modules/payment/includes/` holds 83 PHP files, mostly flat, with four service folders already: `ledger/`, `ocr/`, `paymongo/`, `bank_recon/`.

**Convention for new and changed code (A1-5 APPROVED 2026-11-24):**

| Rule | Detail |
|---|---|
| F-1 | New classes go in **one folder per owning service** under `modules/payment/includes/<service>/`: `iam/`, `fee/`, `billing/`, `cashier/`, `gateway/` (today `paymongo/`), `ledger/`, `evidence/` (today `ocr/` and `bank_recon/`), `notification/`, `reporting/`, `audit/` |
| F-2 | Each service folder has one `*Contracts.php` file: the interfaces and command/result classes other services may use. Other services `require_once` **only** that file, never the implementation |
| F-3 | Existing files are **not moved just for tidiness**. A file moves into its service folder only when a task already changes it, with every `require_once` path updated in the same commit and the full regression run |
| F-4 | Pages and API endpoints stay where they are (`pages/<role>/`, `api/<role>/`); they call service classes and hold no SQL for another service's tables |
| F-5 | No framework, no autoloader, and no new dependency is introduced by this spec (`CLAUDE.md` §3: no unnecessary frameworks) |
| F-6 | Each task names its owning service and the spec IDs it implements (SDD-00 rule 1) |

## 8. Gaps (ACTUAL vs TARGET)

| Gap | Rule | Fix | Task |
|---|---|---|---|
| G-A1.1 `PostPaymentCommand` has no fee selection | SPEC-30 LD-3 | Add `SELECTED_ITEMS` to the contract | S0-2b adds `AllocationSelection` with today's Cashier modes; S0-2b2 adds Fee Group, several fees and the stored selection |
| G-A1.2 13 of 18 `payments` writers still bypass the Ledger (Cashier, concerns, QR set-up, Student Portal) | A-7, V-01 | Move each onto `postPayment` / `changePendingStatus` | S0-2b, S0-2c, S0-2d, S0-2e |
| G-A1.3 No Ledger outbox; no `payment.posted` event | C-4 | One outbox per service | S0-5 |
| G-A1.4 No worker or scheduler (HostForge has none, Q-6) | §5 | Job runner + protected endpoint + Windows Task Scheduler locally (J-1 to J-6) | With the first job that needs it (S0-5 outbox) |
| G-A1.5 One settings table shared by Gateway, OCR, and Fee Policy | C-2, V-09 | Split by owner | S0-6 |
| G-A1.6 Staff login and session live in Core | A-5, V-06 | Service tokens and delegated student identity | S0-7 |
| G-A1.7 The logical architecture docs are only on `arch/logical-system-architecture` (`32dd88a`), not on the rebuild line | Traceability | A1-6 APPROVED: bring them in, docs only, keeping the SDD work separate | Separate docs-only task |
| G-A1.8 Project instructions §3 still list a separate Receipt Service | A-4 | Owner updates the Project instructions | Owner |

## 9. Coding order (A1-7 APPROVED 2026-11-24; the P0–P9 register stays authoritative for task IDs)

1. **S0-2b** — Cashier posts through `postPayment(CASHIER)` with no change in business behaviour, except no float on the walk-in path. The contract gets `AllocationSelection` carrying today's Cashier modes (G-A1.1, first part). Key = receipt number (owner S2B-1 A, S2B-2, S2B-3 A, 2026-11-24).
   - **S0-2b2** (right after S0-2b) — full `SELECTED_ITEMS` (SPEC-30 §7.1.1, LD-3): Fee Group from the billing snapshot, several fees, the selection stored with the payment (migration; also fixes the Cashier `allocation_context` default), the ₱1,000 enrollment minimum (AC-30.09), and the new Cashier screen after its Figma frame.
2. **S0-2c** — Concern approval posts through `postPayment(CONCERN)`. Implements the posting part of SPEC-41 §7.1 (Verify itself stays BLOCKED until the SPEC-42 import exists).
3. **S0-2d** — QR set-up through the Ledger contract; PayMongo intent cancel (SPEC-40 DP-2).
4. **S0-5** — Ledger outbox and `payment.posted`; digital receipts consume it (SPEC-31 K-13).
5. **FS-T13 to FS-T15** — Billing on the published fee schedule (already in the register).
6. Then SPEC-42 import, SPEC-41 concern flow, SPEC-40 QR flow, each after its Figma frame for the UI parts.

Every coding task is local only, on the rebuild line, with tests that cite the spec's AC IDs. No production, live PayMongo, or real student data (G0, P1).

## 10. Decisions

| ID | Question | Answer |
|---|---|---|
| A1-1 | The service map in §3 (10 services + gateway, Receipt inside Collections & Cashier, AUB reconciliation inside Evidence & OCR) | **APPROVED 2026-11-24** |
| A1-2 | Financial Core: Billing and Ledger stay co-deployed, possibly forever | **APPROVED 2026-11-24** |
| A1-3 | For the capstone, run everything in-process (Hybrid); no separate deployment until the HostForge answers exist | **APPROVED 2026-11-24: A.** Notification stays the first extraction candidate |
| A1-4 | How background jobs run | **APPROVED 2026-11-24: B.** HostForge has no scheduler (owner). A protected job endpoint called by an outside scheduler; Windows Task Scheduler locally (J-1 to J-6) |
| A1-4a | Which outside scheduler in production | **Deferred to go-live (SPEC-A4).** GitHub Actions or an outside cron service; J-5 and J-6 keep either safe |
| A1-5 | Code-location convention F-1 to F-6 | **APPROVED 2026-11-24** |
| A1-6 | Bring the logical architecture docs into the rebuild line | **APPROVED 2026-11-24:** a separate docs-only task, so the SDD rebuild work stays separate from earlier work |
| A1-7 | Coding order in §9 | **APPROVED 2026-11-24.** First coding task: **S0-2b** |

## 11. Acceptance criteria

| ID | Criterion |
|---|---|
| AC-A1.01 | **Given** any new code, **then** it writes only tables its owning service owns (C-2); a review or grep shows no SQL on another service's tables |
| AC-A1.02 | **Given** any money change, **then** it commits in one transaction of one service; no code path opens a second database transaction for the same change (C-3) |
| AC-A1.03 | **Given** a call to another service, **then** it goes through that service's `*Contracts.php` interface (C-1, F-2) |
| AC-A1.04 | **Given** a cross-service command replayed with the same key, **then** the first result is returned and nothing is created twice (C-5) |
| AC-A1.05 | **Given** a dependency is unavailable, **then** a money-changing request fails with a clear pop-up message and creates nothing (C-6) |
| AC-A1.06 | **Given** any background job run twice at the same time, **then** the work is done once (J-3) |
| AC-A1.07 | **Given** a coding task, **then** its report names the owning service and the spec AC IDs it covers (F-6) |
| AC-A1.08 | **Given** a call to the job endpoint without the correct token, or with the token in the URL, **then** it returns 404 and runs nothing; the token never appears in a log (J-2) |
| AC-A1.09 | **Given** the job runner did not run for an hour, **then** no payment, QR status, or balance is wrong; only cleanup and emails are late, and MIS Admin sees the warning (J-5, J-6) |

## 12. Traceability

| This spec | Links to |
|---|---|
| A-1 to A-3 | Project instructions §3; ADR-001; `CLAUDE.md` §3 |
| §3 | SERVICE_INVENTORY.md; LOGICAL_SYSTEM_ARCHITECTURE.md §3–4; SDD-00 C-2 |
| §4 | EXTRACTION_PLAN.md rules 1–6; ADR-001 M0 rules 1–7; LOGICAL_SYSTEM_ARCHITECTURE.md §6 |
| §5 | DEPLOYMENT_CONSTRAINTS.md Q-6; SPEC-40 PG-6; SPEC-41 OC-2, RT-5 |
| §8, §9 | BOUNDARY_VIOLATIONS.md V-01 to V-14; S0-2a report §6; PROGRESS.md 2026-11-17 |

## 13. Revision history

| Rev | Date | Change |
|---|---|---|
| 1 | 2026-11-24 | First DRAFT (SDD-T13). Sources read from the remote (full clone); no code, schema, or branch changed |
| 2 | 2026-11-24 | Owner answers A1-1 to A1-7. Q-6: HostForge has no scheduler. Job rules J-1 to J-6 (protected endpoint + outside scheduler, Windows Task Scheduler locally); A1-4a deferred to go-live; AC-A1.08, AC-A1.09. READY FOR APPROVAL |
| 3 | 2026-11-24 | **APPROVED** by the owner. A1-4a (production scheduler) stays deferred to go-live |
| 4 | 2026-11-24 | Owner split S0-2b into S0-2b (Ledger move, behaviour kept) and S0-2b2 (full fee selection); §8 G-A1.1 and §9 updated |
