# M0: Service Inventory

| Field | Value |
|---|---|
| Date | 2026-11-16 |
| Branch / base | `arch/m0-service-boundaries` from `87ba39a` |
| Decision basis | ADR-001 (APPROVED 2026-11-16): microservices-first, Hybrid path |
| Method | Read-only source scan of every PHP file outside `vendor/`, `tests/`, `docs/` (270 files), plus `information_schema` on local dev `pms_payment_db` and `pms_core_db`. No database writes. |

**Labels.**
- **ACTUAL**: verified in this branch or in the local dev database.
- **TARGET**: what ADR-001 or the project rules require.
- **PROPOSED**: this document's recommendation; it needs owner approval.
- **APPROVED**: already approved in ADR-001.

**Baseline warning (ACTUAL).** This branch is not the production line.
- `origin/main` (`80dcc2b1`) has 36 commits that are not in `87ba39a`. They touch 75 files under `modules/payment` (merge-base diff).
- One of those commits is `6d054609`, "Store receipts in the Payment database". It is the only code that uses `payment_receipt_files`; that table exists in local dev, but no code in this branch reads it.
- The file lists below therefore describe the rebuild branch. They must be rechecked against `main` before any extraction (see BOUNDARY_VIOLATIONS.md, V-00).

## The 12 candidates

The candidate list is from project §3 (mirrored in the payment-rebuild-orchestrator skill, §4.2). Per project §3, a candidate does not have to become a separate deployable service.

| # | Candidate | Responsibility (TARGET) | ACTUAL code (under `modules/payment/`) | Tables it would own (PROPOSED) | Status (ACTUAL) | Merge recommendation (PROPOSED) |
|---|---|---|---|---|---|---|
| 1 | Identity and Access | Payment authentication adapter, MFA/passkeys, roles/permissions, sessions, revocation | 14 files: `includes/PaymentPermission{Management,Matrix}Service.php`, `PaymentPersonnelService.php`, `PaymentSecurity{,Monitoring}Service.php`, `PaymentRateLimiter.php`, `api/mis_admin/role-permission*.php`, `payment-users.php`, `security-monitoring.php`, `api/accounting/accounting-users.php`, `pages/mis_admin/{roles-permissions,payment-user-management,security-monitoring}.php`. Login, session, MFA, and passkeys live in Core: `includes/authentication.php`, `passkey.php`, `totp.php`. | None in `pms_payment_db`. ACTUAL: its data is in `pms_core_db` (`users`, `roles`, `role_permissions`, `user_authenticators`, `user_passkeys`, `security_otps`, `login_throttles`, `password_reset*`, `activity_logs`, `system_settings`, and the Payment-specific `payment_rate_limits`). | **Partial.** Permission management is in Payment; authentication and session are Core's. **Scope (APPROVED 2026-11-16):** staff login belongs to the Payment repository. | Keep separate. It is a prerequisite for every other extraction (service tokens, delegated student identity for the external Student Portal). |
| 2 | Fee Catalogue and Policy | Versioned fee definitions, AY and term, effective dates, school-sales catalogue, fee policy | 26 files: `AcademicTerm{Service,ApiController,Contracts}.php`, `FeeCatalog{Service,ApiController}.php`, `FeeSchedule{VersionService,ApiController}.php`, `FeeSetupService.php` (legacy, view-only since FS-T10), `FeeApplicabilityScopeProvider.php`, `SchoolSalesCatalog*`, `CashierSchoolSalesCatalog*`, `SchoolSalesApplicabilityScopeProvider.php`, `PaymentFeePolicyService.php`, 5 APIs, 4 pages | 23 tables: `academic_*` (4), `fees`, `fee_versions`, `fee_applicability`, `fee_categories`, `fee_groups`, `fee_types`, `fee_catalog_groups`, `fee_group_versions`, `fee_group_version_scopes`, `fee_breakdown_lines`, `fee_breakdown_line_scopes`, `fee_program_codes`, `school_sale_*` (7) | **Exists.** It is the newest code: one-transaction writes, outbox audit, idempotency, and contracts (`TermActivityReader`, `TermCloseBlockerReader`, `TermDraftArchiver`, `FeeApplicabilityScopeProvider`). | Keep as **one** service with three internal modules (CLAUDE.md §3, FS-06). Also keep the school-sales catalogue here. |
| 3 | Billing and Assessment | Assessments, billing lines, runs, scholarships and discounts, SOA | 17 files: `BillingService.php`, `ManagedStandardAssessment{Service,Writer}.php`, `ManagedBillingRunService.php`, `FeeBillingWorkflow.php`, `ScholarshipDiscountService.php`, `BillingStudentContext*`, `BillingTermActivityReader.php`, 4 APIs, 3 pages | 11 tables: `billing`, `billing_items`, `billing_runs`, `billing_run_assignments`, `billing_run_fee_versions`, `fee_billing_*` (3), `managed_assessment_headers`, `scholarships`, `billing_notification_outbox` | **Exists** (legacy and managed billing). FS-T12 and FS-T13 are pending. | Separate service, but **co-deployed with Payment and Ledger** until the balance projection is event-based (see the coupling note below). |
| 4 | Collections and Cashier | Cashier shifts, walk-in collection, cash sales, OR issue | 8 files: `CashSaleService.php`, `pages/cashier/{payment-collection-portal,school-sales,school-items-panel,walk-in-transaction-history}.php`, `api/{cashier-student-search,search-student,fetch_cash_sale_student}.php` | 7 tables: `cashier_transactions`, `cashier_transaction_fee_payments`, `cashier_payment_idempotency`, `cashier_sale_voids`, `cash_sales`, `cash_sale_items`, `cash_sale_line_reversals`. With the Receipt merge, also `official_receipt_sequences` and `cashier_receipt_print_events`. | **Exists.** `payment-collection-portal.php:227` writes `payments` directly from a page. | **Merge Receipt into this service** (see #8). |
| 5 | Payment Gateway | Payment intents, QR Ph, webhook events, provider reconciliation | 21 files: `includes/paymongo/*`, `api/paymongo/*` (7), `api/payment-webhook.php`, `OnlinePayment{Validation,Verification}Service.php`, `PaymentChannelService.php`, `PaymentValidationService.php`, `InternalPendingPaymentService.php`, `ConvenienceFeeService.php`, `PayMongo{Configuration,IntegrationSecurity}*.php`, MIS page and API | 3 tables: `paymongo_transactions`, `payment_gateway_settings`, `payment_settings_audit` | **Exists.** It writes `payments` directly in 11 places (`create-qr-payment.php`, `webhook.php`, `InternalPendingPaymentService.php`). | Keep separate. It must stop writing `payments` and call the Ledger posting contract instead. |
| 6 | Payment and Ledger | Immutable posted payments, allocations, balances, reversals, AR | 4 files: `PaymentAllocationService.php`, `PaymentHistoryService.php`, `PaymentTermCloseBlockerReader.php`, `pages/accounting/payment-history-ledger-system.php` | 2 tables: `payments`, `payment_allocations` (the critical source of truth, CLAUDE.md §7) | **Partial.** Allocation is centralized. Posting is not: `payments` has writers in four Payment contexts and in Student Portal. | Never extracted first (ADR-001). Co-deployed with Billing (see #3). |
| 7 | Evidence and OCR | Evidence uploads, OCR, concerns, bank reconciliation, review queues | 21 files: `includes/ocr/*` (9), `OcrConfigurationService.php`, `OcrTechnicalStatusService.php`, `PaymentConcern{,Verification}Service.php`, `bank_recon/BankReconciliationService.php`, `api/accounting/{ocr-scan-concern,import-bank-statement}.php`, `api/mis_admin/ocr-*.php`, 3 pages | 8 tables: `payment_concerns`, `bank_statements`, `bank_statement_rows`, `ocr_image_cache`, `ocr_results`, `ocr_scan_attempts`, `ocr_usage_ledger`, `ocr_usage_months`. Plus `payment_receipt_files` (student-uploaded evidence; used only by `main`'s `6d054609`). | **Exists.** OCR is turned off by the owner. Concern approval posts payments (`PaymentConcernService.php:173,185`). | Keep separate. Its OCR part (provider call plus `ocr_*` tables) is the low-risk half. |
| 8 | Receipt | Official receipt numbering, printing, reprints | 3 files: `OfficialReceiptService.php`, `pages/cashier/print-receipt.php`, `api/accounting/view-receipt.php` | `official_receipt_sequences`, `cashier_receipt_print_events` | **Partial.** | **PROPOSED: merge into Collections and Cashier.** Its only caller is the cashier. `cashier_receipt_print_events` has FKs to `cashier_transactions` and `cashier_sale_voids`. The receipt number must be taken in the same transaction as the collection. A separate service would need a distributed transaction for every sale. |
| 9 | Notification | In-app and email notices; outbox consumers | 3 files: `PaymentNotificationService.php`, `ManagedBillingNotificationDispatcher.php`, `dispatch-managed-billing-notifications.php`. Email goes through Core `includes/mail.php`. | `payment_notifications`. It consumes Billing's `billing_notification_outbox` (owned by the producer). | **Partial.** | Keep separate. **No foreign key crosses its boundary** (ACTUAL), so it is the cleanest first candidate (EXTRACTION_PLAN.md). |
| 10 | Reporting and Analytics | Authorized read models: collections, AR, shift reports, exports | 23 files: `Accounting{Reporting,ReportingPage,OfficerDashboard}Service.php`, `PaymentAdminReportingService.php`, `PaymentExportSnapshot.php`, `PaymentReportingScope.php`, `CashierHistoryExportService.php`, reporting periods, `SimpleXlsxWriter.php`, 6 APIs, 6 dashboards and report pages | None (PROPOSED: its own read-model tables later) | **Exists as direct queries.** It makes 116 reads of other services' tables. | Keep separate, but extract late. It needs events or read APIs from every other service first. |
| 11 | Audit and Operations | Audit and security events, alerts, jobs, backup evidence | 4 files: `MisOverviewService.php`, `pages/mis_admin/{overview,dashboard}.php`, `api/mis_admin/overview.php`. Plus the shared writer `SchoolSalesCatalogMutationInfrastructure.php`. | `payment_audit_outbox` (ACTUAL: shared by every new write path) | **Partial.** | Keep separate. Each extracted service must keep its own outbox and ship events here. |
| 12 | Integration/API Gateway | `/api/v1` edge, contracts and adapters for Core, Registrar, Student Portal, PayMongo, Vision | 2 files: `RegistrarStudentClient.php`, `RegistrarCohortClient.php`. `/api/v1` exists only as drafts: `evidence/P0G-PAYMENT-API-V1-DRAFT-2026-10-30.openapi.yaml` and `P0G-REGISTRAR-API-V1-DRAFT-2026-10-30.openapi.yaml`, both outside the repo and both marked "DRAFT, NOT APPROVED". | `students` (ACTUAL: a Payment-side copy of Registrar data, upserted by `RegistrarStudentClient.php:143`) | **Partial.** | **PROPOSED: treat it as an edge component, not a business service.** The gateway routes `/api/v1`. Each adapter belongs to the service that uses it. The `students` copy becomes a read model fed by the Registrar contract. |

**Result (PROPOSED).** The 12 candidates become:
- 10 business services;
- 1 edge gateway;
- Receipt, merged into Collections and Cashier.

Billing and Payment/Ledger stay co-deployed until the conditions in EXTRACTION_PLAN.md are met. No candidate is added beyond the project list.

## Coupling note: Billing and Ledger (ACTUAL)

Billing and Ledger are tied together inside the database.

- **Trigger.** `after_payment_allocations_insert` is a trigger on a Ledger table. It runs `UPDATE billing_items SET paid_amount = paid_amount + NEW.allocated_amount` in the same transaction.
- **Billing triggers.** `before_billing_items_insert` and `before_billing_items_update` then derive the item status and refuse overpayment.
- **Direct header update.** `PaymentAllocationService.php:276` also updates `billing.remaining_balance` and `billing_status` directly.

Splitting them means replacing this one-transaction update. That is why ADR-001 puts them last.

## Repository scope (APPROVED by the owner, 2026-11-16)

- **The Payment repository holds three things:**
  - the landing page;
  - login (staff identity and access, candidate #1);
  - the Payment Management System (candidates #2 to #12).
- **Student Portal belongs to another department.** It is an **external consumer** of Payment `/api/v1`, like Registrar and Core.
- **`modules/student-portal` is FROZEN.** It gets no new features. It keeps running until the other department's portal uses the Payment API, and is then removed from this repository and its deployment.
- **Its direct writes to `payments` move behind the Payment service layer** (the Ledger contract, EXTRACTION_PLAN.md S0-2). Its reads move to `/api/v1`.

Consequences for this inventory (PROPOSED):
- **Identity and Access (#1)** is in scope as Payment's own staff login. Its data is in the Core identity database today (ACTUAL), so moving that data is part of #1, not an external dependency.
- **Code outside the approved scope stays in the repository for now, with no decision on its future.** It is listed here only so nobody mistakes it for Payment code. This is owner question Q-13 in BOUNDARY_VIOLATIONS.md:
  - the research and thesis features in `includes/notifications.php`, `includes/navbar.php`, and `includes/sidebar.php`;
  - the research pages of `modules/student-portal`;
  - `modules/user-management`.

## Student Portal and Core inside the same application (ACTUAL)

Recorded before the scope decision. Student Portal is now FROZEN (see the section above).

ADR-001 says "Payment is already one independent service toward SMS2, Registrar and Student Portal (REST only)". The code does not yet match that.

**Student Portal (`modules/student-portal/`)** is in the same codebase and the same deployment:
- It writes `payments`: `api/cancel-payment.php:128`, `check-payment-status.php:82`, `resume-payment.php:72,204`.
- It reads `billing`, `billing_items`, `cash_sales`, `fees`, and `payments`.
- It loads Payment classes in-process: `PayMongoService`, `PaymentValidationService`, `PaymentChannelService`, `ConvenienceFeeService`, `PaymentConcernService`, `PrivateReceiptStorageService`.

**Core `includes/notifications.php:923`** opens its own connection to the Payment database.

Every Payment page and API authenticates through Core's `requireAuth()` and shared session. These are listed and ranked in BOUNDARY_VIOLATIONS.md.
