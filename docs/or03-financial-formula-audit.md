# OR-03 Phase 4.1 — Financial Formula Audit

- **Audit date:** 2026-12-14
- **System:** SMS2 Payment Management System
- **Scope:** Read-only source audit plus prior read-only verification of the recovered local database snapshot
- **OR-03 implementation reference:** PR #29, head commit 04c6cef81764cf701db024c80e340d151af7b639 (Draft; not merged)
- **Production access or changes:** None
- **Application/database changes in this phase:** None

## 1. Executive summary

The system does not yet use one authoritative financial formula across billing, payment validation, student balances, SOA, cashier collection, and reports. The main defect is discount treatment: billing headers hold net collectible balances, while billing items retain gross amounts and are still used as the payable basis by several validators and the allocation engine. A discounted account can therefore produce an item/header mismatch and, depending on payment context, allow collection against gross item balances above the net amount due.

Other material findings:

- The student SOA derives “Less Payments” as gross header total minus remaining header balance. Because that remaining balance already reflects the discount, the SOA can present a discount as if it were a payment.
- Core money values are stored as DECIMAL(10,2) in the recovered local database, but several PHP writers, validators, reports, cashier paths, correction calculations, and PayMongo paths convert money to binary floats. PaymentAllocationService uses integer centavos internally, but its public amount parameter is a float and it operates on gross item remaining amounts before subtracting the header discount.
- Payment allocations are append-only in the current application path and an INSERT trigger updates item paid amounts. The verified local database has no UPDATE or DELETE trigger for allocations. Direct mutation outside the service can leave item and header projections inconsistent.
- The current system blocks excess allocation; it has no academic student-credit ledger. That does not satisfy the approved policy that verified overpayments should become student credit, with refunds handled separately.
- PR #29 implements a correction request and Manager decision intent, but approval does not post an adjustment or change any balance, SOA, cashier payable, or report. The request currently captures amount and reason, not the approved evidence document and reference number.
- Accounting collection reports sum official verified allocations. Outstanding receivables are current billing-header snapshots, not historical balances as of the selected reporting date.

No confirmed production defect is claimed. The discount and precision risks are source-verified but were not observed in the local database sample because it contained no discounted billing headers. The local sample was small and is not production data.

## 2. Evidence, source basis, and limitations

### 2.1 Evidence labels

- **Source-verified:** Confirmed by inspecting the referenced PHP, SQL, or API source. Line numbers refer to the workspace application tree unless a GitHub PR permalink is shown.
- **Local DB-verified:** Confirmed by SELECT-only inspection of the recovered local Payment database snapshot documented in [OR-03 Phase 3 — Read-Only Database Verification](https://github.com/markjelsonberdin/payment_management_system/blob/04c6cef81764cf701db024c80e340d151af7b639/docs/or03-database-verification-phase3.md).
- **Not production-verified:** No production credentials, host, database, or financial data were accessed. Production schema, trigger state, discount rows, migration state, and reconciliation results remain unknown.
- **Policy / design recommendation:** Proposed target behavior for Phase 4.2; it is not current system behavior.

### 2.2 Sources reviewed

The audit covered these workspace modules:

- Billing and managed assessment: modules/payment/includes/BillingService.php, ManagedStandardAssessmentWriter.php, ManagedBillingRunService.php, and FeeBillingWorkflow.php.
- Student balance and SOA: modules/student-portal/pages/account-balance.php, modules/student-portal/pages/statement-of-account.php, modules/payment/api/fetch_collection_billing.php, and modules/payment/pages/accounting/view-soa.php.
- Cashier and payment validation: modules/payment/pages/cashier/payment-collection-portal.php, PaymentSecurityService.php, PaymentValidationService.php, OnlinePaymentValidationService.php, and PaymentAllocationService.php.
- Payment concerns/OCR: PaymentConcernVerificationService.php and PaymentConcernService.php.
- PayMongo: modules/payment/api/paymongo/create-qr-payment.php, webhook.php, modules/payment/includes/ConvenienceFeeService.php, and includes/paymongo/PayMongoService.php.
- Reporting and trigger source: AccountingReportingService.php, AccountingReportingPageService.php, PaymentReportingScope.php, cashier-dashboard-data.php, and modules/payment/database/migrations/payment_db_triggers.sql.
- OR-03 workflow: the correction service and API at the PR #29 head above. PR #29 remains Draft and has not been merged.

Static call-site searches found PaymentValidationService used by the QR checkout and student resume-payment paths. OnlinePaymentValidationService has no caller in the inspected application tree and is treated as a legacy/secondary validator pending route confirmation. BillingService generate/append methods are reached from the FeeBillingWorkflow wrapper; the static search found no runtime route invoking that wrapper. These older paths should not be assumed to be active without route confirmation.

### 2.3 Database verification limits

The recovered local database uses DECIMAL(10,2) for the inspected monetary columns. Its installed triggers matched the checked-in trigger definitions. Aggregate checks found no item/header/allocation mismatches in that small snapshot, but it contained no discounted billing headers. Some payment rows had NULL payment_status and no allocations; NULL is not treated as an official payment state. See Phase 3 report sections 2–4 for schema, triggers, and results.

Phase 3 queries were SELECT-only, but the rebuilt local MariaDB instance had global read_only disabled. “Read-only” describes the statements issued, not a database-enforced read-only account. No production database was queried.

## 3. Financial calculation inventory

| Area | Current calculation or source of amount | Money handling | Discount and consistency notes |
|---|---|---|---|
| Legacy billing creation | Gross = sum of selected fee default amounts; header due = gross − discount; each item due starts at gross item amount. BillingService::generateBilling(), lines 79–145. | PHP float arithmetic; DB DECIMAL in the local snapshot. | Header is net; items remain gross. |
| Legacy fee append | Header due = max(0, sum item amount − header discount − sum item paid). BillingService::appendFeesToBilling(), lines 217–259. | SQL SUM then PHP float. | Newly appended item balance is gross. Discount is not allocated to item rows. |
| Managed bulk preview | Projected run amount = sum of selected fee-version snapshot amounts × cohort size, rounded to 2 decimals. ManagedBillingRunService::preview(), lines 23–27. | Float/round. | A projection, not a per-student payable; it does not account for existing billing, duplicate skips, or student-specific exclusions. |
| Managed assessment write | Gross total = SUM(item amount); item remaining total = SUM(item remaining); header due = max(0, item remaining total − discount); net assessed = max(0, gross − discount). ManagedStandardAssessmentWriter::recalculateHeader(), lines 51–55. | Float casts over SQL DECIMAL sums. | Items retain gross remainders; header alone carries the discount. |
| Student Account Balance | Header total/due read from latest billing; total paid = sum of item paid_amount; categories use gross item amount and paid_amount; payable choices sum item remaining_amount. account-balance.php, lines 71–164. | PHP floats. | Header, item view, and payable choices can disagree when discounts exist. Only latest billing is loaded. |
| Student SOA | Header gross and remaining are read; displayed “Less Payments” = total_amount − remaining_balance. statement-of-account.php, lines 47–64 and 159–169. | PHP floats and formatting. | A header discount is included in the calculated “payments” amount. |
| Cashier lookup/payable breakdown | Item payable = sum of unpaid item remaining_amount; compared directly to header remaining_balance. fetch_collection_billing.php, lines 43–80 and 83–120. | PHP float accumulation and round. | Net header versus gross item remainder triggers the consistency-error response when a discount affects the difference. |
| Cashier collection | Cash change = cash received − amount applied. Payment row records amount, cash_received, and change; then the canonical allocation service distributes the applied amount. payment-collection-portal.php, lines 192–249. | Float inputs and round(..., 2). | For Enrollment Priority, PaymentSecurityService does not cap amount by header balance; it checks the selected item/category scope instead. |
| Online payment validation | Target is selected item remaining or sum of eligible non-tuition enrollment item remainders. Amount is compared with that target; minimum is min(₱1,000, target), with a one-cent tolerance. PaymentValidationService.php, lines 56–137. | Float amounts, sums, and comparisons. | It checks header Paid state but does not cap the request to net header remaining. |
| Payment allocation | Verified payment amount must equal requested allocation. Amounts are converted to cents; payment is greedily allocated to eligible items. Header due becomes max(0, SUM(item remainder) − discount). PaymentAllocationService.php, lines 19–155 and 254–283. | Integer centavos internally, but public amount parameter is float; DB amounts are decimal strings. | Allocation eligibility and amount cap use gross item remainders, then discount is subtracted only from the header summary. No excess/credit remainder is supported. |
| PayMongo processing fee | Pass-through: checkout = round((base + fixed fee)/(1 − percentage), 2); fee = checkout − base. Absorbed: checkout = base; fee = round(base × percentage + fixed, 2). ConvenienceFeeService.php, lines 32–71. | PHP float and round; provider amount is converted from minor units. | Payment.amount is the base applied to billing; processing_fee and checkout_total are separate. Only base amount is allocated. |
| Payment Concern/OCR | OCR extracted amount is screened against header remaining and duplicate reference; an Accounting reviewer confirms amount/reference/date/channel, then a verified payment is allocated. PaymentConcernVerificationService.php, lines 19–80; PaymentConcernService.php, lines 143–192. | OCR/verified values are numeric floats; allocation converts to cents later. | OCR is evidence for review, not a posting. Approval still has no student-credit path. |
| Accounting collections | Official collections = SUM(payment_allocations.allocated_amount) by payment verified_at. Net assessment = SUM(billing.total_amount − discount_amount); outstanding = current remaining_balance for Unpaid/Partial headers; collection efficiency = term-to-date official allocations ÷ net assessment × 100. AccountingReportingService.php, lines 10–27. | SQL DECIMAL aggregates converted to PHP float. | Assessment/outstanding are current AY/semester snapshots; collection date is payment verified_at. |
| OR-03 correction | Request stores a proposed amount/delta and snapshots. Manager approval creates an AwaitingLedgerIntegration intent only. PR #29 correction service, lines 21–69 and 80–135. | PHP float conversion/rounding in request calculations. | Approval does not post a debit/credit or update any amount consumed by balance, SOA, cashier, or reports. |

## 4. Formula and workflow details

### 4.1 Billing, discounts, and student balance

BillingService::generateBilling() sums selected fee amounts into a gross assessment (lines 79–86), calculates header remaining as gross minus discount (lines 93–110), and writes each billing item with amount and remaining_amount equal to the full fee amount (lines 123–145). The database before-billing trigger also sets header due to total_amount minus discount (payment_db_triggers.sql, lines 59–70). The item triggers calculate item remaining as amount minus paid_amount, without discount (payment_db_triggers.sql, lines 13–53).

The managed writer follows the same split: it stores gross items and sets header remaining to item remaining total minus discount (ManagedStandardAssessmentWriter.php, lines 35 and 51–55). The legacy append path has the same header-only discount behavior (BillingService.php, lines 217–243).

Student Account Balance reads the billing header for the displayed top-level amount but computes total paid from item paid_amount and derives payment choices from item remaining_amount (account-balance.php, lines 71–164). Accounting's internal SOA displays gross line amounts and a separate header discount (view-soa.php, lines 108–130), which is explicit about the discount.

The printable student SOA instead computes totalPaid = totalAmount − remainingBalance (statement-of-account.php, lines 51–64). If the header has a discount and no payment, this equation counts the discount as “Less Payments.” This is a source-verified formula defect for discounted accounts; no discounted example was present in the local sample.

### 4.2 Cashier, online payable, and allocation

Cashier collection first uses PaymentSecurityService to validate context. For non-Enrollment Priority contexts, it rejects an amount above the header outstanding balance (lines 98–105). Enrollment Priority is exempt from that header comparison; its branch checks only that the billing type is Enrollment (lines 107–112). Specific-item and category contexts are then bounded by their item/category remainders (lines 118–161). The collection page supplies the header balance but passes the selected context through this validator (payment-collection-portal.php, lines 192–210).

Online QR validation similarly gates only on whether the billing header is already Paid/zero (PaymentValidationService.php, lines 40–54), then sets its cap from gross item remaining values (lines 56–119). The request amount may therefore be valid against gross item remainders even if it is greater than the net discounted header balance. The allocation service also caps against the selected gross item scope (lines 111–119), then subtracts the discount only when updating the header (lines 254–283). The same gross/net split exists in OnlinePaymentValidationService.php (lines 42–79), but no caller was found in the inspected tree.

PaymentAllocationService accepts only verified payments with verified_at set (lines 44–55); checks source provenance (lines 161–188); rejects a partially allocated existing payment for manual reconciliation (lines 87–97); and treats a fully allocated retry as idempotent (lines 87–93). It rejects any payment larger than the selected items' remaining amounts (lines 111–119), creates allocation rows (lines 121–143), and fails if the entire payment cannot be allocated because there is no unapplied-credit policy (lines 145–147).

The database AFTER INSERT trigger increases billing_items.paid_amount by each allocation (trigger source lines 76–84). The before-update item trigger then recalculates remaining_amount and status (lines 34–53). The service separately recalculates the header. Local DB verification confirms these four triggers are installed and matched the source. No UPDATE or DELETE trigger for payment_allocations exists in the recovered local database; a static search found no application UPDATE/DELETE path for allocations in the inspected Payment PHP/SQL tree. The local database also has a unique payment/item allocation index. These facts do not prove the production installation is identical.

### 4.3 Payments, status recognition, and PayMongo

The billing-item trigger's formula is remaining_amount = amount minus paid_amount. Status is Paid when remaining is zero or less, Partial when paid_amount is positive, and Unpaid otherwise (payment_db_triggers.sql, lines 21–31 and 42–52). The header projection uses max(0, SUM(item remaining) minus discount); status is Paid at zero, Partial when paid activity exists below net payable, and Unpaid otherwise in PaymentAllocationService::updateBillingSummary() (lines 254–283). These status calculations are repeated in more than one writer and should be centralized.

Official reporting requires payment_status = Verified. Cashier and Payment Concern records must have verifier identity; online official payments must be live QR Ph with payment method Online and a non-empty intent (PaymentReportingScope.php, lines 11–29). Thus Pending, Failed, Rejected, NULL, or other unknown status values are not official collections. The local Phase 3 sample contains NULL-status payments with no allocations, which remain unclassified and should not be included in totals until their source is established.

PayMongo checkout stores base amount, processing fee, and checkout total separately (create-qr-payment.php, lines 154–187). The webhook converts the provider's minor-unit amount to decimal units (webhook.php, lines 58–63 and 96–101), compares it to the stored checkout_total with a one-cent tolerance (lines 254–256), marks the matching record Verified (lines 296–301), and allocates only explicit live-environment payments (lines 303–316). The allocation amount is payment.amount, not checkout_total, so the processing fee itself is not applied to a student fee balance. PayMongoService.php converts decimal amounts to integer provider units with round(amount × 100) (lines 102–115 and 170–176). The business calculations leading into this conversion still use floats.

### 4.4 Payment Concern and OCR

Google OCR results are used as review evidence. PaymentConcernVerificationService::evaluateConcern() checks for nonpositive amounts, compares extracted_amount with billing.remaining_balance, and flags duplicate references (PaymentConcernVerificationService.php, lines 60–80). It does not itself post a payment.

The service requires reviewer confirmation and verified amount, reference, transaction date, and channel before posting (PaymentConcernService.php, lines 143–152). It checks references against existing verified payments (lines 155–159), marks or creates a payment as Verified (lines 161–187), and calls PaymentAllocationService (lines 189–192). There is no student-credit result if the amount exceeds the payable item scope; the allocation transaction is expected to fail and requires reconciliation.

### 4.5 Reports and exports

AccountingReportingService sums official allocations for period collections (lines 10–11), but calculates net assessed amount from billing total less discount and current outstanding from billing.remaining_balance (line 24). It reports collection efficiency as term-to-date verified allocations divided by net assessed amount (line 24), and groups allocations by category and channel (lines 25–26). Its snapshot note explicitly says assessment and outstanding are AY/semester snapshots and category filters only apply to collection sections (line 27).

AccountingReportingPageService describes official collections as verified allocations and current outstanding as a current header snapshot, not a historical balance (lines 11–13). The “ledger” and transaction-history views are application payment/allocation histories; the reviewed source and recovered local schema show no academic general-ledger journal or OR-03 posting journal consumed by all financial readers.

## 5. Database dependencies

| Table/object | Financial fields and role | Audit notes |
|---|---|---|
| billing | student_id, term, total_amount, discount_amount, remaining_balance, billing_status. Header aggregate and current snapshot. | No universal posted indicator. “Unpaid” does not prove that a record is an unposted draft. |
| billing_items | billing_id, fee/name snapshot, amount, paid_amount, remaining_amount, status, source_context. | Local monetary columns are DECIMAL(10,2). Triggers derive remaining/status from gross amount and paid amount, without distributing discount. |
| payments | amount, payment_status, transaction type/source, verification fields, billing reference; cashier rows also record cash_received/change_amount; PayMongo rows include processing_fee/checkout_total. | payment_status is nullable in the local schema. An unknown state must be reconciled, not counted as official collection. |
| payment_allocations | payment_id, billing_item_id, allocated_amount. | Local schema has a unique payment/item pair index. Allocation INSERT increments billing_items.paid_amount. UPDATE/DELETE has no trigger. |
| payment_db_triggers.sql | before_billing_insert; before_billing_items_insert; before_billing_items_update; after_payment_allocations_insert. | All four were present in the recovered local snapshot and matched the checked-in definitions. |
| Foreign keys | billing_items references billing; allocations reference payments and billing_items; billing/payments reference students. | Local billing_items to billing uses ON DELETE CASCADE; allocations use ON DELETE RESTRICT. The cascade can erase an unallocated billing item's history if an eligible billing header is deleted. |
| OR-03 tables | Local snapshot has no correction-request, adjustment-intent, student-credit, or academic ledger tables. | PR #29 adds correction/revision migration artifacts. They were not executed in this audit; local Phase 3 state is not production migration state. |
| Migration tracking | No application migration-tracking table was found in the recovered local Payment/Core schema. | Applied-file history cannot be established from a DB migration ledger. |

**Local DB evidence:** Phase 3 report lines 21–28, 30–46, and 61–64. Its aggregate checks found no amount/header/allocation discrepancies in the inspected sample (lines 48–59), but the sample had no discounted billing rows and cannot confirm the conditional discount risks above.

## 6. Findings and severity

Severity definitions: **Critical** means a confirmed, active financial misstatement or loss path; **High** means a credible path that can misstate or over-collect amounts when its stated condition occurs; **Medium** means material inconsistency, auditability, or recoverability risk with narrower or unconfirmed impact; **Low** means limited presentation or operational impact.

No Critical finding was confirmed from the available local snapshot. High findings below are source-verified risks; discounted-row impact remains unconfirmed because the local sample contains no discounts.

### F-01 — Header and item discount bases diverge; over-collection is possible

**Severity: High — conditional on discounts being used.**

Billing headers use net due after discount while billing items retain gross remaining amounts. Cashier Enrollment Priority and the online validator can use gross item remainders as the amount cap; PaymentAllocationService also caps against gross item remainders before it subtracts discount only from the header summary. Therefore an applied payment can exceed discounted net due while still fitting the item-level cap. The API used by cashier lookup detects a mismatch between item remainder sum and header balance and can return an error rather than a payable breakdown.

**Evidence:** BillingService.php lines 79–145; ManagedStandardAssessmentWriter.php lines 51–55; PaymentSecurityService.php lines 98–112 and 118–161; PaymentValidationService.php lines 56–126; PaymentAllocationService.php lines 111–119 and 254–283; fetch_collection_billing.php lines 83–120. Local Phase 3 DB verification found no discounted headers, so no row-level impact was observed.

### F-02 — Printable student SOA can label the discount as payment

**Severity: High — for a discounted bill with no or partial payments.**

The student SOA computes Less Payments as header gross total minus header remaining. Since header remaining already subtracts the discount, the display can misstate actual payments. The Student Account Balance page instead sums actual item paid_amount, so the student-facing screens can disagree.

**Evidence:** statement-of-account.php lines 47–64 and 159–169; trigger source payment_db_triggers.sql lines 59–70; account-balance.php lines 93–97.

### F-03 — No academic student-credit ledger

**Severity: High — policy gap.**

The approved policy says verified student overpayment becomes credit and refund is separate. Current payment validation and allocation reject amounts beyond the selected item scope. There is no student credit balance or unapplied receipt record. If a verified amount cannot be fully allocated, the service throws “no unapplied-credit policy exists”; this is not a safe credit workflow.

**Evidence:** PaymentAllocationService.php lines 111–119 and 145–147; recovered local DB table inventory in Phase 3 report lines 23–28; current OR-03 ledger/code audit at PR #29 head says no academic student-credit or refund-request ledger.

### F-04 — Allocation consistency depends on INSERT-only trigger behavior

**Severity: High — integrity and reallocation risk.**

Allocation INSERT increments billing item paid_amount by trigger. There is no corresponding UPDATE/DELETE trigger in the local database. Direct allocation edits or deletion would leave paid_amount stale unless the item and header projections are reconciled through a controlled compensating workflow. The current application has no allocation update/delete path, which limits but does not eliminate administrative/database risk.

**Evidence:** payment_db_triggers.sql lines 34–53 and 76–84; Phase 3 DB verification lines 30–38; PaymentAllocationService.php lines 121–149.

### F-05 — Money arithmetic crosses binary floats in core paths

**Severity: Medium.**

DECIMAL(10,2) storage is exact to cents, but code converts money to float in billing creation/append, managed assessments, payment validation, the correction workflow, cashier cash/change, fee calculation, PayMongo minor-unit conversion, and reports. Allocation is the strongest exact-arithmetic path, but its amount argument is float and its centavo conversion accepts a float after checking/rounding. This creates inconsistent comparison and rounding boundaries across DECIMAL-backed data.

**Evidence:** BillingService.php lines 79–94 and 217–230; ManagedStandardAssessmentWriter.php lines 52–55; PaymentValidationService.php lines 87–131; payment-collection-portal.php lines 203–220; ConvenienceFeeService.php lines 32–69; PaymentAllocationService.php lines 286–312; AccountingReportingService.php lines 8, 11, 24–27; Phase 3 DB verification lines 23–26.

### F-06 — Correction approval creates an intent, not a posting

**Severity: High — workflow completion and user-facing status risk.**

At the PR #29 head, Manager approval creates a billing_adjustment_intents row with AwaitingLedgerIntegration and explicitly leaves the original billing item and balances unchanged. No student balance, SOA, cashier amount, allocation, report, or export reads that intent as a posted adjustment. The UI/API must not describe such approval as a completed financial correction.

**Evidence:** PR #29 head, modules/payment/includes/BillingCorrectionRequestService.php lines 115–135, especially the posting block reason at lines 121–124. The PR documentation also identifies that no ledger-aware writer or consumer integration is deployed.

### F-07 — Required correction evidence is not captured

**Severity: High — policy/control gap.**

The approved rule requires an uploaded document, reference number, and explanation for every correction. Current API accepts item ID, requested amount, and reason; the service stores reason and before/after snapshots, but the request call has no evidence document or reference number. The current flow cannot meet the approved evidence standard.

**Evidence:** PR #29 head, modules/payment/api/accounting/billing-corrections.php lines 43–50 and BillingCorrectionRequestService.php lines 21–30 and 57–69.

### F-08 — Student and cashier balance pages select only the latest billing

**Severity: Medium — depends on legacy/open-billing coexistence.**

Student Account Balance, student SOA, and cashier lookup each select one latest billing row. If older terms or legacy bills can remain unpaid concurrently, those screens can omit earlier receivables. The schema does not provide a universal posted/current flag that would make a single-row assumption safe by itself. Confirm whether the product intentionally limits each student to one payable billing.

**Evidence:** account-balance.php lines 70–73; statement-of-account.php lines 47–49; fetch_collection_billing.php lines 42–56; local Phase 3 report lines 28 and 40–46.

### F-09 — Bulk Billing projections and run totals use floats

**Severity: Medium — estimate and reconciliation precision risk.**

Bulk preview multiplies selected fee snapshot sum by cohort count, which is an estimate. Actual run totals sum per-student added amount values. Both paths use float, and the preview does not represent duplicate skips or per-student applicability. Treat projected_amount as an estimate, never as the authoritative assessed or collected amount.

**Evidence:** ManagedBillingRunService.php lines 23–43, 125–127, and 137–140; ManagedStandardAssessmentWriter.php lines 44–55.

### F-10 — Unknown/NULL payment statuses require explicit exception reporting

**Severity: Medium — reconciliation completeness risk.**

The database permits NULL payment_status in the verified local schema. Official reporting excludes it because it filters to Verified, and allocation also requires Verified plus verified_at. This is safer than silently treating unknown states as cash, but unexplained NULL or noncanonical states can disappear from official totals unless an exception report tracks them.

**Evidence:** PaymentReportingScope.php lines 19–29; PaymentAllocationService.php lines 44–55; Phase 3 DB verification lines 24–26 and 57–59.

### F-11 — Draft Billing revision approval boundary must be explicit

**Severity: Medium — policy-to-workflow alignment.**

PR #29 lets an Accounting Officer revise an unapproved Draft Billing run with a reason and immutable before/after snapshots. The run then has a separate Manager approval gate before processing. The approved OR-03 rule says every correction needs Manager approval, so the specification must say whether Manager approval of the final run snapshot is the required approval for all prior Draft revisions. That approval must be bound to the exact revision number and fee/cohort snapshot being processed.

**Evidence:** PR #29 head, modules/payment/includes/ManagedBillingRunService.php, reviseDraft() lines 58–62, history write lines 177–181, and revision update lines 193–195; Phase 3 ledger audit at the same PR head, section 3 and finding F3.

## 7. Recommended shared financial calculation architecture

Create one application-level financial calculation boundary and make every reader/writer consume the same rules. It must not replace immutable financial events as the source of truth; the database ledger/subledger remains authoritative.

### 6.1 Exact money boundary

- Accept money at API boundaries as validated decimal strings or integer centavos. Do not accept PHP float values as authoritative amounts.
- Use integer centavos for application comparisons and deterministic allocation; use DECIMAL(12,2) or another appropriately sized exact DECIMAL in database postings and snapshots. Preserve decimal strings across PDO/service boundaries.
- Centralize parsing, rounding, addition, subtraction, percentage calculation, and formatting in a Money value type. Define one rounding rule for fee computation and remainder distribution.

### 6.2 Shared assessment and balance functions

Use one shared calculation contract for student balance, both SOAs, cashier lookup, cashier validation, online validation, allocations, reports, and exports:

1. Gross assessment = sum of eligible fee-version/item gross amounts.
2. Approved discount = an explicit approved financial event with scope, reason, authorizer, and effective date.
3. Net assessed item amount = gross item amount minus its deterministically assigned discount, plus approved debit adjustments, minus approved credit adjustments.
4. Item open balance = net assessed item amount minus net posted allocations and other approved credits, floored at zero only when policy explicitly routes excess to student credit.
5. Billing due = sum of item open balances; header remaining_balance is a reconciled projection, not an independent formula.
6. Payment allocation is bounded by exactly the same open-balance values returned to cashier and online validation.
7. Student credit is a separate positive balance/credit liability. It is never represented by a negative billing balance or auto-refunded.

For category and priority payments, discount treatment must be explicit. Recommended candidate: allocate a bill-level discount to eligible fee items proportionally in integer cents, with a deterministic largest-remainder rule and a stored allocation snapshot. This gives category-level validators and allocation rows one consistent net item balance. Confirm discount eligibility (for example, whether tuition or only selected categories can be discounted) before implementation; the current code and local sample do not establish that policy.

### 6.3 Append-only posting and audit boundary

Financially effective payment, discount, debit/credit correction, allocation reversal/reassignment, student-credit, and refund events should be immutable and attributable. Corrections append compensating entries; they must not overwrite or delete the original posted row. Every OR-03 correction must require the approved uploaded document, reference number, explanation, Officer maker, independent Manager checker, decision reason, and durable audit correlation. No amount-based bypass or Accounting Admin override is allowed.

An approved request should remain clearly “approved pending posting” until the compensating entries commit. A successful correction should atomically post the compensating entries and update/rebuild projections. Student refund remains a distinct approved workflow and cannot be generated from an ordinary correction.

### 6.4 Read models and reconciliation

Have the shared service expose stable read models for:

- Per-item net assessed amount, paid allocations, open balance, and discount/adjustment composition.
- Per-billing and per-student current balance across all payable billings, subject to the confirmed rule for old terms.
- Cashier amount due and eligible allocation scope.
- Official verified collections, current receivable snapshots, and historical as-of balances if required.
- Exceptions: unknown payment status, verified payment with no/partial allocation, item/header mismatch, allocations above payment amount, or stale/missing trigger/projection state.

Exports should serialize the exact same read models as the screen; they should not independently recalculate.

## 8. Proposed Phase 4.2 remediation sequence

This is a plan only. No Phase 4.2 code or schema work was started in this audit.

1. **Freeze financial semantics.** Approve discount scope and item distribution; status/recognition rules; whether older open billing remains payable; student-credit lifecycle; correction/reallocation and refund posting dates; and treatment of legacy/unknown payment states.
2. **Specify the posting model.** Define immutable entries and idempotency keys for assessments, discounts, verified receipts, allocations, allocation reversals/reassignments, debit/credit adjustments, student credit, and refunds. Decide which existing columns remain projections and define their rebuild/reconciliation formulas.
3. **Design a shared exact-money service.** Define decimal-string/centavo parsing, rounding policy, shared assessment/balance calculation contracts, and stable read models. Keep gateway processing fees distinct from amounts applied to student fees.
4. **Complete OR-03 evidence and maker-checker contract.** Add document/reference/explanation capture and immutable evidence snapshots. Manager approval must create a posting-ready decision but must not claim a correction is complete until compensating entries post successfully. Enforce that only a different authorized Accounting Manager can decide; no bypass.
5. **Resolve allocation and credit workflow.** Route any verified excess to student credit under the approved policy; support allocation reversal/reassignment through compensating events; never mutate or delete an original posted allocation. Define the separate refund request/approval path.
6. **Migrate consumers in controlled order.** Billing writer and managed assessment; read-only reconciliation; student balance and SOA; cashier payable and validation; online validation and PayMongo settlement; Payment Concern verification; accounting reports and exports. Every consumer must use the same net due calculation.
7. **Reconcile in an isolated database.** Build migration and rollback plans only after the production schema inventory is separately authorized. Run historical and synthetic comparison scenarios for discounts, partial/full payments, duplicate webhooks, partial allocations, excess payments, corrections, reversals, refunds, NULL statuses, and rounding boundaries. Compare old/new totals without applying production writes.
8. **Review release gates.** Complete code review, migration review, permissions review, regression coverage, accounting sign-off, and a verified backup plan before a separately approved release. Keep PR #29 Draft until its full branch scope and the OR-03 posting boundary are reviewed.

## 9. Audit conclusion

Phase 4.1 confirms that the system currently relies on billing header snapshots plus gross billing-item balances and verified allocation rows, with different consumers recalculating different pieces. The most urgent specification issue is to make the discounted collectible amount identical across the student SOA, cashier, online validation, allocation, and accounting views. The system also needs an explicit student-credit posting model and a real compensating-adjustment writer before OR-03 approval can change a financial result.

The local recovered snapshot reconciled for the checks described in the Phase 3 report, but it had no discounted billing rows and does not establish production correctness. Use this audit as the Phase 4.2 design input, not as authorization to run migrations or change financial records.
