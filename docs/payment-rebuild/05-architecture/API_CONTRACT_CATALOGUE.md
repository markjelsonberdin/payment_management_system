# API Contract Catalogue and Gateway Route Table (PROPOSED)

| Field | Value |
|---|---|
| Date | 2026-11-17 |
| Branch | `arch/logical-system-architecture` (PR #24), base `rebuild/future-payment-system` (`38b91bd`) |
| Checklist item | P0 section E: "Write `/api/v1` contracts per owning service, with a gateway route table" |
| Status | **PROPOSED.** Decisions A-1 to A-6 (section 7) were **APPROVED by the owner on 2026-11-17** as recommended. The list itself becomes the G0-12 contract list only after the reconciliation in A-5. No endpoint in this document exists yet unless marked ACTUAL. |
| Inputs | `LOGICAL_SYSTEM_ARCHITECTURE.md` (service owners and contracts), `DATA_OWNERSHIP_MATRIX.md`, `EXTRACTION_PLAN.md` ("How `/api/v1` stays stable"), `API_INTEGRATION_CONTRACT_MATRIX.csv` (external providers, ACTUAL), the current API files under `modules/payment/api/` and `modules/student-portal/api/` |
| Not seen | The drafts `evidence/P0G-PAYMENT-API-V1-DRAFT-2026-10-30.openapi.yaml` and `P0G-REGISTRAR-API-V1-DRAFT-2026-10-30.openapi.yaml` are outside the repository. Reconcile them with this list before G0-12. |
| Changes made | Documentation only. |

**Labels.** **ACTUAL**: exists in `38b91bd`. **PROPOSED**: this document's recommendation.

## 1. Conventions for every endpoint

These conventions follow what the newest Payment APIs already do (ACTUAL in `api/accounting/academic-terms.php`, `fee-catalog.php`, `fee-schedule.php`).

| Topic | Rule |
|---|---|
| Base paths | `/api/v1/...` is the external API (Student Portal, Registrar, Enrollment, Core, PayMongo webhook). `/internal/v1/...` is service-to-service only and is never exposed publicly. |
| Path names | Resources, not files or modules. No path, field or error code names a deployment, file or server (EXTRACTION_PLAN.md). |
| Success body | `{"ok": true, "data": {...}, "meta": {...}}`. `meta` holds pagination. |
| Error body | `{"ok": false, "error": "ERROR_CODE", "message": "safe text", "correlation_id": "uuid"}`. No stack traces, SQL, paths or provider secrets. |
| Correlation | Header `X-Correlation-Id` (UUID v4) is required on every call. The gateway creates one if a consumer omits it. It is returned in the response and logged. (ACTUAL in the newest APIs.) |
| Idempotency | Header `Idempotency-Key` is **required** on every `POST` that creates or changes money or state. Same key and same request → the first result is returned. Same key and a different request → `409 IDEMPOTENCY_CONFLICT`. Keys are stored by the owning service under a unique key (ADR-001, rule 3). |
| Money | Amounts are DECIMAL strings with two decimals **and** integer centavos, for example `"amount": "1350.00", "amount_centavos": 135000`. Never floats (FS-T11 rule, ACTUAL). Currency is `PHP`. |
| Time | ISO 8601 with offset, Asia/Manila, for example `2026-11-17T15:30:00+08:00`. Term dates are plain dates. |
| Pagination | Cursor based: `?limit=50&cursor=...`; `meta.next_cursor`. Maximum `limit` is 100. |
| Status codes | `200`, `201` created, `400` malformed, `401` not authenticated, `403` not allowed, `404` not found or not yours, `409` conflict (idempotency, state, concurrency), `422` business rule failed, `429` rate limit, `503` a dependency is down (fail closed). |
| Versioning | Additive changes stay in `v1`. Breaking changes need `v2` with a sunset period (EXTRACTION_PLAN.md). |

### Authentication and authorization (PROPOSED, depends on S0-7)

| Caller | Credential | Rule |
|---|---|---|
| Student Portal acting for a student | **Delegated student token**, bound to one student | The student is taken from the token, never from a path or body field. Student endpoints use `/me/`. A request for another student's data returns `404`. |
| Other systems (Registrar, Enrollment, Core) | **Service token** with scopes, one per consumer | Deny by default. Each endpoint lists its scope. |
| Payment services calling each other (`/internal/v1`) | **Service token** per Payment service | Each service gets only the scopes it needs. Internal is not trusted by default. |
| PayMongo | No token. **Signature on the raw body** (`PayMongo-Signature`) | Verified before parsing (ACTUAL in the current webhook) |
| Staff browser pages | The existing session plus `X-CSRF-Token` | Unchanged. Staff pages are not part of `/api/v1`. |

The token format (for example, a signed JWT or an opaque token) is decided in S0-7, not here.

## 2. Gateway route table (PROPOSED)

One owner per path prefix. **Today every prefix points to the current Payment application.** Extracting a service changes only the target column, so consumers see no change (EXTRACTION_PLAN.md, rule 3).

| Path prefix | Owner | Target today | Replaces today (ACTUAL legacy entry point) |
|---|---|---|---|
| `/api/v1/me/billing`, `/api/v1/students/{studentRef}/billing` | Billing and Assessment | current app | `modules/student-portal/pages/account-balance.php`, `statement-of-account.php` (direct DB reads) |
| `/api/v1/me/payments`, `/api/v1/students/{studentRef}/payments` | Payment and Ledger | current app | `modules/student-portal/pages/payment-history.php` (direct DB reads) |
| `/api/v1/me/payment-intents` | Payment Gateway | current app | `modules/payment/api/paymongo/create-qr-payment.php`, `create-checkout.php` (called from `account-balance.php:709`); `modules/student-portal/api/check-payment-status.php`, `cancel-payment.php`, `resume-payment.php` |
| `/api/v1/me/payment-concerns` | Evidence and OCR | current app | `modules/student-portal/pages/student-concern-portal.php` (loads `PaymentConcernService` in-process) |
| `/api/v1/webhooks/paymongo` | Payment Gateway | current app | `modules/payment/api/paymongo/webhook.php` (see A-2) |
| `/api/v1/enrollment/...` | Billing and Assessment | current app | none (G-4) |
| `/api/v1/notifications` | Notification | current app | Core `includes/notifications.php:923-980` (direct Payment DB access, V-07) |
| `/internal/v1/terms/...` | Fee Catalogue and Policy, Billing, Ledger (per path, section 4) | in-process | PHP interfaces (ACTUAL) |
| `/internal/v1/fee-catalogue/...` | Fee Catalogue and Policy | in-process | direct reads (V-10) |
| `/internal/v1/billing/...` | Billing and Assessment | in-process | direct reads |
| `/internal/v1/ledger/...` | Payment and Ledger | in-process | direct `payments` writes (V-01) |

## 3. External API: `/api/v1` (PROPOSED)

### Student Portal (other department), with a delegated student token

| Method and path | Owner | Purpose | Idempotency | Main errors |
|---|---|---|---|---|
| `GET /api/v1/me/billing?term=...` | Billing | Assessments with their lines (category, group, breakdown), payable balance per term, closed-term balances still collectible | — | `404` unknown term |
| `GET /api/v1/me/billing/statement?term=...` | Billing | Statement of account for one term | — | `404` |
| `GET /api/v1/me/payments?limit&cursor` | Ledger | Payment history with allocations and receipt numbers | — | — |
| `GET /api/v1/me/payments/{paymentRef}` | Ledger | One payment | — | `404` (also for another student's payment) |
| `POST /api/v1/me/payment-intents` | Gateway | Start an online QR Ph payment. Body: `amount`, `allocation_context` (`ENROLLMENT_PRIORITY`, `SPECIFIC_ITEM`, `GENERAL_PRIORITY`, `CATEGORY_PRIORITY`, the ACTUAL contexts in `PaymentAllocationService`), optional `billing_item_ref`. The server checks the amount against the balance and the payment rules (PAY-1, PAY-2) and adds the processing fee from the Payment Fee Policy. | **Required** | `422 AMOUNT_NOT_ALLOWED`, `409 PENDING_INTENT_EXISTS`, `503 GATEWAY_UNAVAILABLE` |
| `GET /api/v1/me/payment-intents/{intentRef}` | Gateway | Intent status. A browser redirect is never proof of payment; only the verified webhook posts. | — | `404` |
| `POST /api/v1/me/payment-intents/{intentRef}/cancel` | Gateway → Ledger `changePendingStatus` | Cancel a pending intent | **Required** | `409 INTENT_NOT_PENDING` |
| `POST /api/v1/me/payment-intents/{intentRef}/resume` | Gateway | Resume a pending QR intent | **Required** | `409 INTENT_EXPIRED` |
| `POST /api/v1/me/payment-concerns` (multipart) | Evidence | Report a payment concern with a receipt image. File type and size checked; stored in the database, not on local disk (Q-7). | **Required** | `422 FILE_REJECTED`, `429` |
| `GET /api/v1/me/payment-concerns`, `GET /api/v1/me/payment-concerns/{concernRef}` | Evidence | Concern status. OCR text is never shown as a decision. | — | `404` |

Scope for all rows: `student:self` (delegated token). The same reads for staff or other systems use `/students/{studentRef}/...` with a service token and the scope `billing:read` or `payments:read`.

### Enrollment Department (G-4), with a service token

| Method and path | Owner | Purpose | Idempotency | Notes |
|---|---|---|---|---|
| `POST /api/v1/enrollment/payment-step-events` | Billing | "Student at Payment step" for one student and term. Billing validates it and creates the assessment (AD-3). | **Required**: the Enrollment event id | `422 TERM_NOT_OPEN`, `503 FEE_SCHEDULE_UNAVAILABLE` (fail closed, no billing created) |
| Outbound: "payment step complete" | Billing calls the **Enrollment** API | Sent after Billing receives `payment.posted` and PAY-1 is met | Billing's event id | The endpoint belongs to Enrollment and is not defined here (A-4) |

### Registrar and Curriculum Department (outbound; Payment is the caller)

| Call | Owner of the adapter | Data | Status |
|---|---|---|---|
| Registrar student and cohort endpoints | Billing (the `students` read model, D-1) | Students, program, year level, active context | ACTUAL clients (`RegistrarStudentClient`, `RegistrarCohortClient`); not connected (DEF-11) |
| Registrar program and year-level codes | Fee Catalogue and Policy (`FeeApplicabilityScopeProvider`) | Valid codes | Admin list today (OD-2) |
| Registrar document requests | Fee Catalogue and Policy (price list); charge owner pending | Requests for Departmental Fees | Process not confirmed (DEP-2, DEP-3) |
| Curriculum Department | Billing | Subjects and units per program, year level and term | None. Needed by FS-T16 |

The paths of these external systems belong to Registrar and Curriculum. They are listed in `API_INTEGRATION_CONTRACT_MATRIX.csv` when they are known.

### Core (SMS2), with a service token

| Method and path | Owner | Purpose |
|---|---|---|
| `GET /api/v1/notifications?recipient=...` | Notification | Replaces Core's direct read and write of `payment_notifications` (V-07) |

### PayMongo

| Method and path | Owner | Rules |
|---|---|---|
| `POST /api/v1/webhooks/paymongo` | Payment Gateway | Verify `PayMongo-Signature` on the raw body before parsing. De-duplicate on the PayMongo event id. Out-of-order events are safe. Respond `2xx` only after the event is stored. Posting happens through `postPayment` with the event id as the idempotency key. |

## 4. Internal API: `/internal/v1` (PROPOSED)

Today each row is an in-process PHP interface. After extraction, the same interface gets an HTTP client, so callers do not change and the same contract tests run against both (EXTRACTION_PLAN.md, rule 5).

| Method and path | Provider | Consumers | Interface today | Idempotency |
|---|---|---|---|---|
| `GET /internal/v1/terms/{termId}/published-fee-schedule` | Fee Catalogue | Billing | `PublishedFeeScheduleReader` (ACTUAL) | — |
| `GET /internal/v1/terms/{termId}/billing-activity` | Billing | Fee Catalogue | `TermActivityReader` (ACTUAL) | — |
| `GET /internal/v1/terms/{termId}/close-blockers` | Ledger | Fee Catalogue | `TermCloseBlockerReader` (ACTUAL) | — |
| `GET /internal/v1/fee-catalogue/school-sale-items` | Fee Catalogue | Collections and Cashier | direct reads today | — |
| `GET /internal/v1/fee-catalogue/payment-fee-policy` | Fee Catalogue | Payment Gateway | direct read of `payment_gateway_settings` (V-09) | — |
| `GET /internal/v1/billing/students/{studentRef}` | Billing | every service that shows a student (D-1) | direct reads of `students` (V-11) | — |
| `GET /internal/v1/billing/students/{studentRef}/balance` | Billing | Collections and Cashier | direct reads | — |
| `POST /internal/v1/ledger/payments` | Ledger | Gateway, Cashier, Evidence | none: callers write `payments` directly (V-01) | **Required** |
| `POST /internal/v1/ledger/payments/{paymentRef}/pending-status` | Ledger | Gateway | none (V-01) | **Required** |
| `GET /internal/v1/ledger/posted-payments?from&to` | Ledger | Evidence (reconciliation) | direct reads | — |

### `postPayment`: the most important contract (S0-2)

This is a **draft** for S0-2. Field names must be checked against the `payments` and `payment_allocations` columns before implementation.

- **Request.**
  - `source`: `GATEWAY`, `CASHIER` or `CONCERN`.
  - `source_ref`: the PayMongo event id, the cashier transaction id or the concern id. It is also the `Idempotency-Key`.
  - `student_ref`.
  - `amount` and `amount_centavos`.
  - `currency`: `PHP`.
  - `channel` and `method`.
  - `allocation_context` and an optional `billing_item_ref`.
  - Provider references, for online payments.
  - `received_at`.
  - The actor: a staff user, or the system for webhooks.
- **Validation.**
  - The amount is greater than zero, with two decimals.
  - The student exists.
  - The allocation context is valid.
  - For a webhook, the provider amount equals the intent amount.
  - The allocation never exceeds the payment (CLAUDE.md §7).
- **Processing.** One transaction in the Ledger:
  - insert the payment;
  - allocate it;
  - update the Billing balance (R6 exception while co-deployed);
  - write `payment.posted` to the Ledger outbox.
- **Response `201`.** `payment_ref`, the status, and the allocations (each with `billing_item_ref` and amount).
- **Replay.** The same key returns the first `201` body.
- **Errors.**
  - `409 IDEMPOTENCY_CONFLICT`: same key, different body.
  - `422 ALLOCATION_EXCEEDS_PAYMENT`.
  - `422 STUDENT_NOT_FOUND`.
  - `503`: the database is unavailable. Nothing is created.
- **Retries.** A caller retries only with the **same** key. A timeout is not treated as failure: the caller asks again with the same key and gets the first result. Blind retries without the key are forbidden.

## 5. Events (outbox; PROPOSED shape)

Every event has the same envelope: `event_id` (UUID), `type`, `version`, `occurred_at`, `correlation_id`, `producer`, `payload`. Consumers de-duplicate on `event_id`. Delivery is at least once (ADR-001, rule 2).

| Event | Producer | Consumers | Payload (main fields) |
|---|---|---|---|
| `payment.posted` | Ledger | Billing (payment step, G-4), Notification, Reporting | `payment_ref`, `student_ref`, `term_ref`, amounts, allocations |
| `billing.notification_requested` | Billing | Notification | `student_ref`, template, references |
| `evidence.ocr_requested`, `evidence.ocr_completed` | Evidence | the OCR worker, Evidence | `concern_ref`, `image_ref`, result reference |
| Audit event | every service | Audit and Operations → Core `activity_logs` | the existing `payment_audit_outbox` fields (ACTUAL shape) |

## 6. Tests required before any endpoint is used (PROPOSED)

For each endpoint:
- valid request;
- malformed body (`400`);
- no token (`401`);
- wrong scope (`403`);
- another student's resource (`404`);
- duplicate `Idempotency-Key` with the same body (same result) and with a different body (`409`);
- concurrent duplicates (one result);
- dependency down (`503`, nothing created);
- rate limit (`429`).

For the webhook:
- bad signature;
- duplicate event;
- out-of-order event;
- amount mismatch.

Contract tests run against the in-process implementation and, after extraction, the HTTP one. Consumer tests (Student Portal, Enrollment, Core) run against the gateway.

## 7. Decisions

**A-1 to A-6 were APPROVED by the owner on 2026-11-17, as recommended below.** A-5 means: reconcile with the October drafts first, then approve G0-12. A-6 is designed in `SECURITY_ARCHITECTURE.md` (S0-7).

| ID | Decision | Approved |
|---|---|---|
| A-1 | Student endpoints use `/me/...` with a delegated token (no student id in the path) | **Yes.** The student can never be taken from the request. |
| A-2 | The PayMongo webhook URL. The registered URL points to the current file path. | Keep the old path working through the gateway route, and change the registered URL in PayMongo only in a planned, separately approved step. |
| A-3 | Which service serves receipts for online payments (receipt number and download) | Ledger exposes receipt references in `/me/payments`. The receipt file service follows the Receipt merge (Collections and Cashier) for cashier receipts. Confirm the online-payment receipt rules with Accounting (OR format item). |
| A-4 | The Enrollment Department's endpoint for "payment step complete" | Enrollment defines it. Payment needs its URL, auth and payload before integration. |
| A-5 | Approve this list as the G0-12 contract list | Reconcile with the October drafts first. |
| A-6 | The token format for service and delegated student tokens (S0-7) | Decide in S0-7 |
