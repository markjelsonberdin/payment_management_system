> **2026-12-20 Execution Alignment (Phases 1–6 COMPLETE):** All Stage 0 prerequisites (`S0-1` baseline consolidation, `S0-2a..e`/`S0-8` `V-01` 100% closed, `S0-3` `V-10` 100% closed, `S0-4` Strangler Gateway `/api/v1` & `/internal/v1` + `V-07` closed, `S0-5` durable outbox worker `V-08`/`V-12` closed, `S0-6` service-owned settings split `V-09` closed, `S0-7` HMAC-SHA256 middleware wired) AND all 3 container-ready low-risk extraction packages (`services/notification/`, `services/ocr-worker/`, `services/fee-catalogue/`) are **COMPLETED & VERIFIED** on `full-fcking-rebuild-deadline-before-january` (35/35 MariaDB 11.8.8 + 8/8 MariaDB 10.4.32 suites PASS). See [`docs/roadmap/SMS2_PRE_JANUARY_ROADMAP.md`](../../roadmap/SMS2_PRE_JANUARY_ROADMAP.md) and [`docs/roadmap/SMS2_PRODUCTION_CUTOVER_RUNBOOK.md`](../../roadmap/SMS2_PRODUCTION_CUTOVER_RUNBOOK.md) for HostForge cutover activation once `Q-2`/`Q-6`/`Q-11`/`Q-12` are confirmed.

# M0: Extraction Plan (PROPOSED)

**Status.** Everything in this document is PROPOSED and needs owner approval. Only the points restated from ADR-001 are APPROVED:
- the target is microservices-first;
- no extraction is promised before 2026-11-30;
- the timing is decided after M0, from the HostForge answers;
- Billing and Payment/Ledger are never extracted first.

## Rules for every step

1. **No distributed transactions.** A money change commits in one database transaction owned by one service. Work that crosses services uses the outbox, idempotency keys, and compensating actions (ADR-001, "M0 findings").
2. **Contract first, process split second, data split last.**
   - First, the contract runs in-process: a PHP interface plus the owner's implementation, as FS-T4 to FS-T9 already do.
   - Next, the same contract gets an HTTP or event implementation, and the gateway routes to the new process. The service still uses the same database, but through its own restricted database user, if Q-3 allows.
   - Only after that does the service move to its own database.
3. **Strangler through the gateway.**
   - Every `/api/v1` path is owned by one service and never names a deployment.
   - At first, every route points to the current application.
   - Extracting a service changes only the route target. Consumers see no change.
4. **Rollback = route back.**
   - While a service still shares the database (step 2 of rule 2), rollback means pointing the route back to the in-process implementation. Data is not touched.
   - After the data split, each step needs its own documented data-return procedure, and it must never overwrite committed financial rows (master plan, rollback rule).
5. **Same tests for both implementations.** The contract test suite runs against the in-process and the extracted implementation. Extraction is accepted only if both pass.
6. **Readiness check** (CLAUDE.md §3) before any deployment: data ownership, API contract, failure handling, deployment process, operational owner, and migration and rollback.

## Owner answers, 2026-11-16

These are recorded in DEPLOYMENT_CONSTRAINTS.md. Placeholders are used for every host and name.

| Answer | Effect on this plan |
|---|---|
| Apps per subdirectory ("Root directory"); a second app is not yet confirmed | **Deployment model (PROPOSED):** each extracted service is a subdirectory app in this repository with its own `Dockerfile`, health check, and variables. An app is added only after Q-2 is confirmed. |
| Three MariaDB instances on `*.internal` hosts: general, Payment, and SMS2 | Database networking is private. **PROPOSED:** an extracted Payment service keeps its data on the **Payment DB instance** (`<payment-db-host>.internal`), in its own database or with its own limited user. Whether we can create either is still UNKNOWN (Q-3b). |
| Per-app variables with a secret flag | Least privilege per service is possible. For example, Notification gets only its own database user and SMTP secret, never PayMongo or Payment DB secrets. |
| Scheduler or worker: UNKNOWN. `/data` volume: UNKNOWN | **Notification and the OCR worker stay blocked by Q-6.** Uploaded evidence must not rely on local disk until Q-7 is answered; `main` already stores receipts in the Payment DB (`6d054609`). |
| PHP 8.2 on the dashboard vs `php:8.4` in the `Dockerfile` | Q-11 must be resolved before any new service image is built. |

## Stage 0: work that does not need HostForge answers (can run now)

| # | Item | Fixes | Notes |
|---|---|---|---|
| S0-1 | Decide the baseline branch (Q-1) and bring the 36 `main` commits into the rebuild line | V-00 | Must happen before any other boundary change |
| S0-2 | **Ledger posting contract**: `postPayment(command, idempotencyKey)` and `changePendingStatus(...)`. Gateway, Cashier, Evidence, and Student Portal stop writing `payments` directly. | V-01, V-03 | In-process first. Same transaction as today, so no money behaviour changes. Needs full payment regression. |
| S0-3 | **FS-T11 `PublishedFeeScheduleReader`** (Fee Catalogue and Policy), then FS-T13 switches Billing to it | V-10 | See "Where FS-T11 fits" below |
| S0-4 | **`/api/v1` external contracts per service** (task E-1). Start from the drafts in `evidence/P0G-*-API-V1-DRAFT-2026-10-30.openapi.yaml`. The other department's Student Portal consumes them as an **external** client (scope APPROVED 2026-11-16). | V-04 | Needs owner approval (G0-12) |
| S0-8 | **Freeze `modules/student-portal`** (APPROVED 2026-11-16): no new features. Its 4 writes to `payments` go through S0-2 (`changePendingStatus`). It is removed from this repository and deployment after the other department's portal uses `/api/v1`. | V-04 | The money risk closes with S0-2. The removal is a separate, later task. |
| S0-5 | One outbox per service (same table shape, owned per service) and one worker contract | V-08, V-12 | The worker itself waits for Q-6 |
| S0-6 | Settings split by owner (gateway, OCR, fee policy) | V-09 | Small migration with preflight and rollback |
| S0-7 | Service identity: scoped service tokens and delegated student identity at the gateway | V-06 | Identity and Access capability; it is a precondition for every extraction |

## Candidate evaluation

Coupling numbers are from this M0 scan (ACTUAL).
- **Cross writes in:** other contexts writing this service's tables.
- **Reads in:** other contexts reading this service's tables.
- **FK in/out:** foreign keys to or from tables of other owners.

| Candidate | Financial risk | Cross writes in | Reads in | FK in/out | Data ownership | Rollback | Assessment |
|---|---|---|---|---|---|---|---|
| **Notification** | Low (moves no money) | 2 (`FeeBillingWorkflow.php:185`; Core `notifications.php:980`) | 1 (Core) | 0 / 0 | Clear: `payment_notifications` | Easy (route back) | **Best first candidate.** Q-5 is answered (yes). It still waits for Q-2 (second app confirmed) and Q-6 (worker). |
| **Evidence and OCR**: OCR part (provider call plus `ocr_*`, 5 tables) | Low (OCR never approves money, CLAUDE.md §4) | 0 | 0 | 0 | Clear | Easy | **Good second candidate** as an async OCR worker. OCR is currently paused by the owner, so the value is low until OCR is turned back on. |
| Evidence and OCR: concerns and bank reconciliation | **Medium-High**: concern approval posts payments (`PaymentConcernService.php:173,185`) | 0 | 12 | 0 / 3 (to `payments`, `students`) | Clear | Medium | Only after S0-2 (Ledger posting contract) |
| **Fee Catalogue and Policy** | Medium (prices feed billing) | **0** (nobody else writes its tables) | 58 (Billing 20, Reporting 14, Cashier 9, Ledger 8, Gateway 3, Student Portal 3, IAM 1) | 8 in / 0 out | **Clearest** of all; newest code with outbox, idempotency, and contracts | Medium | **Good third candidate** after S0-3, a school-sales read API for the cashier, and contract checks replacing the 8 incoming FKs. It also calls back into Billing and Ledger (`TermActivityReader`, `TermCloseBlockerReader`); those become read APIs. |
| Audit and Operations (event sink) | Low | 5 (shared outbox, V-08) | 3 | 0 | Shared outbox today | Easy | Can follow Notification once S0-5 exists |
| Identity and Access | High (security) | n/a (data is in Core) | n/a | n/a | Split with Core | Hard | Capability (S0-7) first; extraction later with master-plan phases 2 and 3 |
| Payment Gateway | High | 6 (shared settings table, V-09) | 7 | 1 out (`paymongo_transactions → payments`) | Clear | Medium | After S0-2. Webhook intake moves; Ledger posting is called with the PayMongo event id as the idempotency key. |
| Reporting and Analytics | Low (read-only) | 0 | 0 | 0 | No own tables | Easy | Late: needs read models or events from every source (V-13) |
| Collections and Cashier (+ Receipt) | High | 0 | 15 (17 before the Receipt merge) | 5 out | Clear after the Receipt merge | Hard | After the Ledger posting contract is proven remotely |
| Billing and Assessment, Payment and Ledger | **Highest** | — | — | Trigger and direct writes between them (V-02) | Fused today | Hardest | **Last** (ADR-001). They stay co-deployed until the balance is an event-fed projection with reconciliation. |

## Proposed order

The timing of each step waits for M0 approval and the HostForge answers.

1. **Notification**
   - **Preconditions:** Q-2 (second app confirmed) and Q-6 (worker). Q-5 is already answered: per-app secrets exist. Billing publishes `billing.notification_requested` events through its outbox instead of letting the dispatcher update `billing_notification_outbox`. Core reads notifications through an API (V-07).
   - **Approach:** add a gateway route `/api/v1/notifications/*`. The worker consumes the Billing outbox. Email goes through a Notification-owned SMTP adapter, not Core `mail.php`.
   - **Rollback:** route back. The in-process `PaymentNotificationService` stays until two clean release cycles pass.
   - **Tests:** event replay never sends twice (idempotency key = event id); SMTP outage → retry, then dead-letter; no Payment DB access from the service user (grant test); notification counts reconcile with Billing events.
2. **OCR worker** (part of Evidence and OCR)
   - **Preconditions:** Q-6 (worker). OCR turned back on by the owner. Uploaded evidence stored where both processes can read it: the DB (`payment_receipt_files`, on `main`) or a volume (Q-7).
   - **Approach:** the concern service publishes `evidence.ocr_requested`. The worker calls Vision and writes `ocr_*`, then publishes `evidence.ocr_completed`. Approval stays human, in the concern service.
   - **Rollback:** route back to the in-process `ReceiptOcrProcessor`.
   - **Tests:** quota guard; duplicate image → cached result; Vision timeout → retry or failed state; an OCR result never changes `payments`.
3. **Fee Catalogue and Policy**
   - **Preconditions:**
     - S0-3: Billing reads only through `PublishedFeeScheduleReader`.
     - The cashier reads school-sale items and prices through a catalogue read API.
     - Reporting and Ledger read fee names through a read API or snapshots.
     - The 8 incoming FKs are replaced by id plus contract check (migration with preflight and rollback).
     - `TermActivityReader` and `TermCloseBlockerReader` are exposed by Billing and Ledger as internal read APIs.
   - **Approach:** gateway route `/api/v1/fee-catalogue/*`. Billing uses an HTTP client that implements the same interface.
   - **Rollback:** route back. Data split only after a release on a shared DB with a restricted user.
   - **Tests:** FS-T4 to FS-T11 suites run against both implementations; Billing snapshot unchanged when the Fee service is down (assessment fails closed and creates no billing); lock order and concurrency suites.
4. Audit and Operations sink
5. Payment Gateway, after S0-2 is proven
6. Reporting
7. Collections and Cashier (+ Receipt)
8. Billing and Payment/Ledger, last. They may stay one deployable financial core if splitting them never meets its preconditions.

## How `/api/v1` stays stable while services split

- **One owner per path.** Each path belongs to one service (draft examples):
  - `GET /v1/students/{studentRef}/billing`: Billing.
  - `GET /v1/students/{studentRef}/payments` and `/payments/{paymentRef}`: Ledger.
  - Payment status commands: Ledger.
  - Fee schedule reads: Fee Catalogue.
- **Gateway mapping.** The gateway keeps a route table from path prefix to service. Today every prefix points to the current application.
- **Contracts are about resources, not deployments.** No path, field, or error code may name a module, file, or server.
- **One versioning rule.** Additive changes stay in `v1`. Breaking changes need `v2` with a sunset period.
- **Contract tests stay with the owner.** Consumer tests (Student Portal, Registrar, Core) run against the gateway, so the route target can change without changing the tests.
- **Internal calls use the same pattern.** They are not public, and they need a service token. Internal paths start with `/internal/v1/` and pass the same correlation id.

## Where FS-T11 fits

- **The contract.** `PublishedFeeScheduleReader` is the **Fee Catalogue and Policy** read contract that Billing consumes (FS-T1 section 9, FS-06).
  - It returns, for one term, only **Active** group versions with their lines and scopes.
  - Snapshot fields come from activation (OD-9).
  - Amounts are DECIMAL strings plus integer centavos, never float.
  - Draft, Superseded, and Archived versions are never returned.
- **In-process now (Stage 0, S0-3).** A PHP interface plus a database implementation inside the Fee module. It runs one consistent read-only transaction.
- **After extraction.** An HTTP client implements **the same interface** and calls `GET /internal/v1/terms/{termId}/published-fee-schedule`. Billing code does not change. The response shape is the same in both forms, so the contract tests run against both.
- **Failure rule.** If the reader is unavailable, assessment fails closed: no billing is created, and nothing is retried silently. Already billed students keep their snapshots (FS-02 rule 6).
