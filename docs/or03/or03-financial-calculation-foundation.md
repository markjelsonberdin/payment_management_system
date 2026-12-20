# OR-03 Phase 4.2 — Financial Calculation Foundation

- **System:** SMS2 Payment Management System
- **Prepared:** 2026-12-14
- **Status:** Corrected specification for review; not implementation authorization
- **Inputs:** [OR-03 Phase 4.1 — Financial Formula Audit](or03-financial-formula-audit.md), Phase 3 read-only database findings summarized in that audit, current application source, and approved OR-03 policy decisions
- **Database or production access in this phase:** None
- **Application implementation in this phase:** None

## 1. Executive summary

This document establishes the target calculation contract for student assessments, payments, outstanding balances, and student credit. It reconciles the formula audit with the confirmed business scope: the current SMS2 payment workflow has no active discount or scholarship feature. New financial calculations therefore exclude discounts and scholarships. Existing `discount_amount` columns, old calculation paths, triggers, reports, and historical values are documented as legacy dependencies; they are not deleted, rewritten, or adopted as new business rules here.

The target model starts from applicable assessed fee items and approved posted adjustments. Verified payment value is applied to eligible obligations; any excess becomes a separately posted student credit. A bill never carries a negative balance. Credit is not a payment allocation until a specific application event posts, does not automatically refund, and is not silently transferred to another bill. Billing headers are projections reconciled from item-level financial events.

The source audit confirms that current readers do not share one calculation boundary, payment allocation has no credit remainder path, some readers use only the latest billing, and several paths use floating-point arithmetic. A recovered local database snapshot used `DECIMAL(10,2)` and had no discounted billing rows in its small sample. It is not production data and does not establish the live schema or migration state.

**Phase 4.2 output:** the target formulas, recognition and allocation contract, credit and correction boundaries, exact-money requirements, legacy dependency inventory, read-model proposal, reconciliation expectations, unresolved decisions, implementation sequence, and a scenario matrix. This is a specification only. Phase 4.3 must wait for review of the decisions listed in Section 14.

## 2. Confirmed financial scope

### Confirmed decisions

- The active SMS2 calculation model has **no discounts and no scholarships**.
- Applicable mandatory fee items are the basis of assessed amounts for a student and an academic year/semester.
- Posted debit adjustments increase the amount assessed; posted credit adjustments decrease it.
- Valid verified payment allocations reduce obligations. Properly posted compensating allocation events must be included in the net allocation history.
- Outstanding balance cannot be negative. Verified excess value follows the separate Student Credit workflow.
- Student credit remains separate from billing, does not trigger an automatic refund, and is not counted as an allocation until a specific credit application is authorized and posted.
- Posted financial records remain preserved. Corrections use compensating events and require the approved OR-03 maker-checker controls.
- Historical discount columns, values, and calculation dependencies must be preserved pending a separately approved migration and reconciliation plan.

### Explicitly out of scope

This phase does not define discount allocation, scholarship deductions, waivers, or any new discount/scholarship user flow. It does not remove historical columns or permissions, change payment/OCR behavior, define a live production migration, or implement a calculation engine. No production financial records were inspected.

### Evidence labels used below

- **Confirmed scope:** a decision supplied and approved for SMS2.
- **Existing behavior:** behavior found in the current source or the limited recovered local database snapshot; it is not automatically the target design.
- **Proposed design:** a technical contract for review, not implemented behavior.
- **Open decision:** source evidence does not establish the policy, so this document does not assume an answer.

## 3. Authoritative formulas

For a student and a defined academic year/semester, calculate amounts from eligible item-level records and posted financial events. Do not use a billing header as an independent source of truth. All financial amounts are non-negative integer centavos; event types determine financial direction.

1. **Gross Assessed Amount** = sum of applicable mandatory fee-item assessment amounts.
2. **Effective Assessed Amount** = Gross Assessed Amount + posted debit adjustments − posted credit adjustments.
3. **Net Payment Allocations** = posted payment allocation events − posted payment allocation reversals + replacement payment allocation events.
4. **Posted Credit Applications** = explicitly posted Student Credit application events assigned to the relevant billing items, net of their linked reversals.
5. **Outstanding Balance** = `max(0, Effective Assessed Amount − Net Payment Allocations − Posted Credit Applications)`.
6. **Available Student Credit** = posted credit deposits + other authorized credit increases − posted credit applications − posted refunds, adjusted for linked credit reversals.

Payment allocations and credit applications are separate calculation components. A credit application must not be included in Net Payment Allocations and then deducted again. Evaluate the formulas at item scope before aggregation.

### Credit event direction

Every credit event must have an explicit event type and financial direction:

- A credit deposit increases available credit.
- A credit application decreases available credit and reduces the named obligation.
- A credit application reversal restores available credit and reverses the original obligation effect.
- A credit deposit reversal decreases available credit.
- A posted refund decreases available credit.
- A refund reversal restores credit only when the corresponding financial event establishes that the refunded amount has been returned or reversed.

A reversal references its original event and produces the opposite financial effect. It is not a generic credit deduction.

### Adjustment and over-allocation rule

If a posted adjustment reduces an obligation below its existing payment allocations, transfer the excess through linked compensating allocation and Student Credit events. Preserve the original allocation. No negative billing balance is permitted. No excess may be silently discarded, automatically refunded, or counted twice.

There is no discount or scholarship term in these active formulas. Legacy non-zero discount values remain transition exceptions and are not included in the active calculation formulas.

## 4. Financial terminology and definitions

| Term | Target meaning |
|---|---|
| Fee version | A versioned fee definition with an amount and academic year/semester applicability. Preserve the version and amount used by each assessment item. |
| Applicable fee item | A fee item selected for the student and term after fee-version, program/course, year-level, enrollment, behavior, and any required selection evidence have been resolved. |
| Gross Assessed Amount | Sum of applicable mandatory item amounts before posted adjustments. It excludes discounts and scholarships under the confirmed scope. |
| Debit adjustment | An approved, posted compensating event that increases an obligation. |
| Credit adjustment | An approved, posted compensating event that decreases an obligation. It is not a refund and does not itself mean cash was returned. |
| Effective Assessed Amount | Gross assessment adjusted by posted debit and credit events. |
| Verified payment | A receipt whose status and source-specific verification evidence satisfy the official recognition rules. `Verified` without required provenance or verification timestamp is not sufficient. |
| Allocation | A posted assignment of a verified payment amount to a specific billing item. |
| Net Payment Allocations | Valid posted allocations after linked reversals and replacement allocations are included. Credit applications are a separate component; they are not included here. Excludes cash tender returned as change and unapplied value held for credit. |
| Outstanding Balance | Non-negative open obligation after valid allocations and explicitly posted credit applications. |
| Student Credit | A separate positive student-level balance produced by a posted credit deposit or another expressly authorized credit event. |
| Projection | A cached/header value derived from item-level events. It may be reconciled or rebuilt; it is not itself a financial event. |
| Exception | An amount or state that cannot be safely classified from available evidence, such as an unknown payment status, verified receipt without allocation/credit posting, or a header/item mismatch. |

## 5. Fee applicability rules

### Confirmed SMS2 fee rules

The active fee setup supports Mandatory fees only, with `Standard` and `One-Time` behavior only. There is no active Optional fee behavior, Manual fee behavior, discount, or scholarship deduction.

All active applicable mandatory fees must resolve against the student's authoritative program/course, year level, academic year, semester, and applicable fee version. Assessment amounts are preserved as item-level snapshots.

### Standard fees

Standard fees follow their approved academic-term applicability and assessment rules. A user selection alone does not make a fee optional or non-mandatory. Accounting selection and assessment authorization must follow the approved fee setup and applicability rules.

### One-Time fees

A One-Time fee may be assessed only once per student lifetime. Use the canonical student identity and historical assessment records to determine whether the fee has already been assessed. A historical record must not be ignored merely because it belongs to an earlier academic year, semester, or billing record.

If identity reconciliation or historical assessment evidence is incomplete, hold the assessment for review rather than automatically creating a duplicate obligation.

### Existing implementation and historical behavior

- The managed assessment service selects active fee identities and fee versions for the supplied academic year and semester, then loads `fee_applicability` by fee-version ID (`modules/payment/includes/ManagedStandardAssessmentService.php:70-83`).
- Applicability is checked against program/course and year-level context (`ManagedStandardAssessmentService.php:107-118`).
- The current service automatically includes required `Standard` fees, allows selected non-required `Standard` and `One-Time` fees, marks `Optional` as requiring per-student opt-in evidence, and excludes `Manual` from managed bulk assessment (`ManagedStandardAssessmentService.php:92-102`). Non-Mandatory Standard, Optional, and Manual paths are legacy dependencies, not supported active fee requirements under this specification.
- The current `One-Time` history lookup searches student fee history beyond the current term (`ManagedStandardAssessmentService.php:100` and `oneTimeHistory()`); the approved target is once per lifetime using canonical identity and all historical assessment records.
- Managed billing-run snapshots are term-specific (`ManagedBillingRunService.php:125-128`). The legacy `BillingService::getActiveSelectedFees()` validates active fee IDs but does not apply the managed service's full fee-version/program/year applicability rules (`modules/payment/includes/BillingService.php:14-38`).

### Target rule

Include only fee items with a resolvable student identity, term, fee-version snapshot, applicable program/year scope, Mandatory requirement, supported behavior, and authorized assessment event. Never recalculate a historical item using the current fee master amount.

### Remaining fee applicability questions

- Confirm authoritative Registrar enrollment status and effective assessment date.
- Define handling of Registrar corrections to program/course or year level after assessment. Registrar-owned data must not be manually overwritten in Payment.
- Define how duplicate historical One-Time records and identity merges are reconciled.
- Confirm exact eligibility and selection evidence for each Standard fee.

The Mandatory-only scope and One-Time lifetime rule are confirmed decisions, not unresolved questions.

## 6. Payment recognition rules

### Existing implementation behavior

- `PaymentAllocationService::allocatePayment()` requires `payment_status='Verified'` and a non-empty `verified_at` (`modules/payment/includes/PaymentAllocationService.php:19-55`). It also validates payment source provenance at `:161-190`.
- `PaymentReportingScope::officialCondition()` further qualifies offline and online payment sources; live online QR Ph requires live environment, Online method, QRPh channel, and a non-empty provider intent (`modules/payment/includes/PaymentReportingScope.php:11-29`).
- Period collection reports sum official payment allocations, rather than every payment header amount (`modules/payment/includes/AccountingReportingService.php:10-27`).
- The local Phase 3 sample included nullable payment statuses with no allocations. This was a limited local snapshot observation; no production status distribution was verified.

### Target rule

A payment amount affects a student obligation only through a posted allocation. When posting a retained verified receipt against a known eligible obligation, allocate up to the amount due and post any authorized excess to Student Credit in the same controlled operation. If there is no current eligible bill, hold the receipt for reconciliation; do not automatically create Student Credit. A provider fee, cash tender amount, or receipt that lacks student/term attribution does not by itself reduce a bill.

Unknown, null, unsupported, pending, failed, rejected, cancelled, or expired status values are excluded from recognized payment and collection totals. They are surfaced in an exception/reconciliation view. A `Verified` value missing `verified_at`, verifier identity, online settlement evidence, or other source-specific requirements is also an exception, not a valid allocation source.

### Verified but unallocated payments

- **Proposed design:** A newly verified payment with a known student and payable scope is posted atomically to eligible item obligations and, if there is excess, to Student Credit.
- **Open decision / legacy exception:** An existing verified receipt without allocations, with an unknown target, a partial allocation, or a broken posting sequence cannot be silently classified as available credit. It remains an exception until source, retained amount, student, and intended term are reconciled and an authorized credit/allocation event is posted.
- Receipts and allocation rows must reconcile: allocated amount plus credit-deposit amount must not exceed the verified retained payment amount. Processing fees and returned change are excluded from this equation.

## 7. Payment allocation rules

1. The cashier/online quote, validator, allocation writer, student account, SOA, report, and export must use the same eligible item open-balance read model.
2. Allocation is limited to the amount due in the selected, authorized scope. Allocation order (for example, priority sequence or item-specific selection) must be explicit, reproducible, and stored with the posting result.
3. Partial allocations reduce only the targeted item's open amount. Full allocation settles the targeted amount. Retrying the same posting request must be idempotent.
4. Verified retained excess is posted as Student Credit, not as a negative item/header balance. No automatic refund or unrelated-bill application occurs.
5. Original allocation postings are append-only. A correction uses linked reversal and replacement allocation events; it does not update or delete the original allocation row.
6. Header and item projections must be updated or rebuilt in the same database transaction as posting, or a durable reconciliation task must make projection failure visible. A successful receipt must not appear fully posted while its allocation/credit projections are missing.

### Existing mismatch to remediate later

Current `PaymentAllocationService.php:111-147` rejects an amount above the selected item remainder and throws if any amount remains unapplied; it explicitly has no unapplied-credit policy. It inserts allocation rows at `:121-143`. The database trigger source increments item paid amounts on allocation insert (`modules/payment/database/migrations/payment_db_triggers.sql:76-84`). The recovered local database had no allocation update/delete trigger, per the Phase 3 audit. Therefore the proposed credit and reversal behavior requires a designed posting model; it is not present today.

## 8. Student Credit model

Student Credit is a separate student-level subledger. It is never represented by a negative billing balance.

### Credit creation

A credit deposit may be created through:

1. A verified payment with retained value exceeding the eligible payable obligation, after the required allocation and credit postings are authorized.
2. Another explicitly authorized credit event with documented source, reason, and approval.

A verified payment with no current eligible bill must not automatically create Student Credit. Hold it for reconciliation until student attribution, source evidence, retained amount, and intended treatment have been reviewed and an authorized credit posting is approved.

### Credit application authority

Credit applications use maker-checker control:

- **Accounting Officer:** submits the credit application request.
- **Accounting Manager:** independently reviews and approves or rejects it.
- The Manager must be different from the maker, is strictly the checker, and cannot create the request they approve.
- No self-approval, monetary-threshold bypass, or Accounting Admin override is permitted.

Each application identifies the student; source credit balance and source credit events; target billing item and original academic term; integer-centavo amount; explanation and supporting evidence/reference where applicable; requesting Officer; approving Manager; decision reason and timestamps; and correlation/idempotency references.

An application changes available Student Credit and the target obligation only after its posting transaction commits.

### Cross-term application

No automatic or silent cross-term application is allowed. Each application explicitly names its target billing item and academic term and receives the required approval.

### Credit reversals and refunds

Credit applications, deposits, reversals, and refunds are immutable financial events. Corrections use linked compensating events. Refunds remain a separate request, approval, and payment-out workflow. Available credit does not automatically authorize or execute a refund.

### Remaining credit decisions

- Credit aging and unclaimed-credit handling.
- Credit carry-forward presentation and notification.
- Student ownership reconciliation following Registrar record merges.
- Detailed credit refund authority and operational workflow.
- Credit statement presentation and retention requirements.

## 9. Adjustment and correction integration

### Draft Billing revision

Draft Billing revisions are pre-posting corrections. They do not directly modify posted financial records. The Accounting Officer remains the maker and may submit revisions to an eligible Draft Billing run with the required evidence.

Every Draft revision captures an uploaded supporting document, reference number, explanation, revision number, immutable before-and-after snapshots, actor identity, timestamp, and correlation ID.

### Manager approval

One final Accounting Manager approval covers the exact latest Draft revision and its complete revision history. The approval binds to the exact latest revision number, exact snapshot hash, complete revision history available at approval time, and the Manager's decision identity, timestamp, and reason. The Manager reviews the revision history and final snapshot before approval.

A subsequent revision automatically invalidates the previous approval and returns the revised run to the Manager approval gate. Processing is permitted only when the current revision number and snapshot hash exactly match the approved values.

This does not require a separate Manager approval for every intermediate Draft revision. The final approval covers the complete revision history and exact latest snapshot. The Manager remains strictly checker and cannot create or submit the Draft revision they approve.

### Posted financial corrections

For posted financial records, the existing OR-03 rules remain unchanged:

- The Accounting Officer submits the correction; a different Accounting Manager approves or rejects it.
- Every request requires an uploaded document, reference number, and explanation.
- No amount-based approval threshold or Accounting Admin override is allowed.
- Original posted records remain immutable. Approval does not equal completed posting.

### Adjustment-induced allocation-to-credit sequence

When an approved credit adjustment reduces an obligation below its existing allocated payment value:

1. Post the approved adjustment event.
2. Calculate the resulting excess allocation using exact integer-centavo values.
3. Create a linked compensating allocation reversal for the excess amount.
4. Create the corresponding Student Credit deposit linked to the source payment and allocation.
5. Reconcile the original payment, remaining allocation, and new credit deposit.
6. Update or rebuild all affected projections within the controlled posting transaction.
7. Mark the correction completed only after the required events and reconciliation succeed.

If any required event fails, roll back the transaction or leave a visible, recoverable pending-posting exception. Retries must not create duplicate credit.

### Calculation effect and current implementation status

Only posted adjustment events change Effective Assessed Amount. Submitted or approved-but-unposted requests have no balance, SOA, cashier, collection, or export effect. A posted debit adjustment increases the target item's assessed amount; a posted credit adjustment reduces it. Any excess allocation created by a credit adjustment is transferred through linked compensating events; the bill remains at zero outstanding.

The Phase 4.1 audit found that the current PR #29 correction approval path creates an `AwaitingLedgerIntegration` intent without changing any balance reader (`BillingCorrectionRequestService.php:115-135` at PR #29 head), and does not capture the required evidence document/reference in the request call (`modules/payment/api/accounting/billing-corrections.php:43-50` and `BillingCorrectionRequestService.php:21-30,57-69` at PR #29 head; see the Phase 4.1 report §§4.5, 6 F-06/F-07). This specification does not claim that posting behavior is implemented.

## 10. Legacy discount and scholarship dependency inventory

Search scope: current local `modules/payment`, `modules/student-portal`, `tests`, and payment database migration sources, supplemented by the Phase 4.1 report. References below are classified by their observed role. Installed production objects and migration history are unknown.

| Reference | Classification | Observed dependency and impact if removed/bypassed |
|---|---|---|
| `billing.discount_amount`; local Phase 3 schema verification and `tests/fixtures/accounting-reporting-test-schema.sql:69-77` | **Historical data field** | Preserves old billing snapshots. Do not drop, zero, or reinterpret it in this phase. A live production schema/value inventory is still required. |
| `modules/payment/includes/BillingService.php:55-109,168-230` | **Legacy calculation**; runtime reachability requires verification | `generateBilling()` accepts and subtracts a discount. `appendFeesToBilling()` reads a stored discount when recomputing the header. Bypassing this on a historical non-zero row could change its displayed/collectible header balance. Static source links through `FeeBillingWorkflow.php:158-170` exist, but route reachability and current use are not confirmed. |
| `modules/payment/includes/ManagedStandardAssessmentWriter.php:31,51-55` | **Active dependency** for compatibility with existing rows | New managed headers initialize the field to zero, but `recalculateHeader()` reads and subtracts a stored value. Replacing this formula without a legacy-row policy could change existing projections. |
| `modules/payment/includes/PaymentAllocationService.php:254-283` | **Active dependency** | Header recalculation reads `discount_amount` and subtracts it from item remainder/total. Removing that read can change balances for legacy non-zero rows. This is not an active discount feature requirement. |
| `modules/payment/database/migrations/payment_db_triggers.sql:59-70` | **Active dependency if installed; installation state unknown** | `before_billing_insert` sets the header remaining amount to total less discount. Trigger source is not proof that every database has it. Changing it could affect inserts and old data projection. |
| `modules/payment/includes/AccountingReportingService.php:24` | **Active dependency** | Net assessed report KPI is currently `total_amount - discount_amount`; after scope is implemented, this must use the canonical assessment read model while historical rows are reconciled. |
| `modules/payment/api/cashier-dashboard-data.php:79-90` | **Active dependency** | Term snapshot KPI subtracts stored discount. Removing the expression without a transition plan can change dashboard totals. |
| `modules/payment/includes/PaymentHistoryService.php:169-214,282-299`, `modules/payment/pages/accounting/payment-history-ledger-system.php:399`, and `modules/payment/assets/js/payment-history-ledger.js:202` | **Historical presentation/export dependency** | History returns the field and computes a legacy opening amount; the page provides a null default when the field is absent from a payload; UI displays a discount line only when present. Preserve auditable history; future exports should distinguish historical snapshot from active formula. |
| `modules/payment/pages/accounting/view-soa.php:119-129` | **Historical presentation dependency** | Accounting SOA conditionally displays a stored discount. Do not silently hide/alter an old statement during the transition. |
| `modules/student-portal/pages/statement-of-account.php:47-64,159-169` | **Legacy calculation coupled to stored header** | “Less Payments” is computed as `total_amount - remaining_balance`; a legacy discount embedded in remaining balance may be mislabeled as a payment. It should eventually consume the shared payment read model. |
| `modules/payment/api/fetch_collection_billing.php:83-120` and cashier/online validators | **Indirect legacy dependency** | They compare/use item-level remainders against a header balance. A historical discounted header can disagree with gross item remainders even when these files do not name the discount column. They need the canonical read model, not a blind removal of a field reference. |
| `modules/payment/database/migrations/payment_accounting_officer_grants.sql:9,18-20`; `tests/payment-accounting-role-matrix-regression.php:36` | **Unknown / requires migration-state verification** | A legacy migration contains `payment.discount` grant/revoke text, while current role regression denies that permission. Confirm applied migration history before any permission cleanup; this phase changes no role. |
| `tests/payment-accounting-reporting-regression.php:42,90-97,223,376-386` | **Legacy behavior test** | Fixture and assertions intentionally exercise discounted report arithmetic. Keep historical regression coverage where needed, but replace expectations for the target active model as part of reviewed implementation work. |
| `tests/payment-discount-removal-regression.php:4-23` | **Scope/absence regression** | Asserts that the former page, service, API, assets, permission, and student discount card stay removed while stored discount support remains. It is source evidence, not a test run in Phase 4.2. |
| `tests/payment-allocation-integrity-regression.php:23-25`; `tests/managed-billing-writer-mariadb-regression.php:44,50,67`; `tests/benchmarks/payment-accounting-xlsx-benchmark.php:57`; reporting fixture/preflight SQL | **Historical schema/test fixtures** | Most seed zero discounts or include the column for schema compatibility. Do not treat fixtures as proof of production data or active discount scope. |
| `modules/payment/pages/accounting/collection-reporting-integrated.php:189` | **Unused code / unrelated display text** | `ti-rosette-discount-check` is an icon name; no discount calculation depends on it. |
| Scholarship references in current reviewed tree | **Unused code / no active reference found; production requires verification** | The scoped search found no active scholarship service, API, column, trigger, or calculation. `payment-discount-removal-regression.php:4,9-13` asserts the old page/service/API/assets are absent. This does not prove production schema or external integrations contain no historical scholarship data. |

The recovered local Phase 3 database sample had no billing rows with a non-zero discount; the source risk therefore was not tested against a discounted local record. No production financial records were accessed. Preserve all legacy columns/data until a separately approved inventory, conversion, and reconciliation plan exists. For any historical row with a non-zero discount, whether collection continues against its stored balance or is temporarily held for review is an **open operational decision**; this document does not choose either treatment.

## 11. Exact money-handling specification

### Target contract

- Accept an amount at an application boundary only as a validated decimal string with at most two fractional digits or as an integer centavo value. Never accept a PHP float as the authoritative amount.
- Parse once into integer centavos with overflow and configured database precision checks. Do not cast an unvalidated string to float and then back to cents.
- Keep PDO `DECIMAL` values as strings until parsed by the money boundary. Persist exact decimal strings to a suitably sized `DECIMAL(p,2)` column; do not use SQL `FLOAT`/`DOUBLE` for financial postings.
- Use integer-centavo addition, subtraction, comparison, and allocation. A negative economic direction is represented by a typed debit/credit/reversal event with a positive amount, not by storing an undocumented signed amount.
- Reject malformed input, currency symbols, grouping separators, exponent notation, excessive fractional digits, negative payment/fee amounts, and values above the configured storage/runtime limit. Do not silently round user-entered money.
- Zero is valid for an aggregate with no rows and for explicitly zero-valued projections where permitted. A posted fee assessment, payment, credit deposit, refund, or adjustment must be greater than zero unless that event's reviewed contract explicitly permits zero.
- Derived calculations that inherently produce fractional cents must use a single documented deterministic rounding rule at a named boundary. Proposed default: round half up once at the final conversion to cents, never repeatedly per intermediate step. There is no discount percentage calculation in the active scope.
- Format decimal text only for display/export after calculation; formatting must not feed back into financial arithmetic.

The Phase 3 recovered local database used `DECIMAL(10,2)` for inspected monetary fields. A signed `DECIMAL(10,2)` has a maximum positive value of 99,999,999.99 (9,999,999,999 centavos). This is evidence about that local snapshot only. Confirm production column precision, PHP integer width, and business volume before selecting the target precision. Do not change schema in Phase 4.2.

### Money value object

**Proposed design:** introduce one immutable `Money` value object (or equivalent central utility) with a single integer-centavo representation; strict decimal-string parsing; checked arithmetic; comparison; conversion to a database decimal string; and display formatting. Constructors from float should be unavailable for authoritative amounts. Services should receive `Money` or validated centavos, not independently parse or round amounts.

`PaymentAllocationService` already has a centavo conversion helper (`modules/payment/includes/PaymentAllocationService.php:286-312`), but its public amount contract is float-facing and the service reads some DB values before centavo conversion. Use this as implementation input, not as proof that the system already meets the target money contract. Cashier code also parses/rounds through float (`modules/payment/pages/cashier/payment-collection-portal.php:27-31,119-125,220-249`).

## 12. Shared calculation architecture

**Proposed design:** a single financial calculation service owns applicability, payment recognition, item balances, credit, and reconciliation. It may expose separate commands and queries, but no consumer re-implements the outstanding formula.

### Required read models

- **Student-term account:** student, academic year/semester, all eligible billing items, fee-version snapshots, gross assessment, posted debit/credit totals, valid net allocations, outstanding total, separately available credit, and exception flags.
- **Billing-item balance:** fee snapshot, assessed cents, posted adjustments, valid allocation/reversal history, explicitly applied credit, open cents, and status derived from posted events.
- **Payment posting result:** verified retained receipt amount, allocation lines, credit deposit, payment source evidence, idempotency key, and reconciliation result.
- **Cashier/online quote:** the same open item balances and eligibility scope the posting command will consume. Validation and posting must not compute different caps.
- **Accounting snapshot/export:** officially recognized collections, current outstanding, available/applied/refunded credit, corrections, and exceptions, with the time basis and source predicate made explicit.

### Required consumers

Billing assessment writers, student account balance, student SOA, cashier payable and validation, online validation, allocation, Payment Concern/OCR review, accounting reports, exports, and dashboards consume these read models. OCR remains evidence for a human review; extracted text is not a posting. PayMongo convenience fees remain separate from the base amount assessed to the student. This phase does not change either integration.

The student-facing balance and SOA currently load the latest billing only (`modules/student-portal/pages/account-balance.php:71-97`; `modules/student-portal/pages/statement-of-account.php:47-64`). Cashier lookup also selects one latest payable billing (`modules/payment/api/fetch_collection_billing.php:42-55`). The confirmed target is to display all eligible open academic terms separately, with a consolidated outstanding total. This is a presentation aggregate only; it does not change item history or authorize cross-term allocation.

### Student-term and consolidated account read models

The calculation service supports all eligible open billings across academic terms. Student Account Balance and SOA must:

- Display all eligible open academic terms separately.
- Preserve each billing's original academic year and semester.
- Show each term's outstanding balance and a consolidated total across all included open terms.
- Display available Student Credit separately.
- Never silently transfer credit or payments between unrelated bills or terms.

Cashier and payment workflows retain explicit billing and term selection. A consolidated student balance does not authorize allocating a payment to an arbitrary term. Historical bills remain associated with their original academic term even when the student has current-term assessments.

## 13. Database projections and reconciliation rules

### Target principles

- Immutable item assessment, receipt, allocation, adjustment, credit, refund, and compensating events are the financial history. A header is a rebuildable projection.
- Reconcile by student, term, billing, item, payment, and event correlation. Persist enough source/version/actor metadata to reproduce the read model.
- Header `remaining_balance` must equal the sum of canonical item outstanding for that header. Student-term outstanding is the sum across the confirmed in-scope payable items, not a separately maintained formula.
- `total_amount`, `discount_amount`, item `paid_amount`, `remaining_amount`, and status values are legacy/current projections whose target mapping must be explicitly versioned. Do not rewrite them in this specification.
- Credit is reconciled separately and never offsets a header until a credit-application event posts.
- An exception is raised for missing/duplicate fee snapshots, unknown payment state, verified payment without complete allocation/credit posting, allocation totals above retained payment, item/header mismatch, non-zero historical discount, missing source evidence, or stale projection.
- Projection rebuild and online posting must be transactional or use a durable outbox/retry state with idempotency. A failed projection must be visible and must not present approval as completed posting.

### Status projection

Current item/header status triggers use amount/paid/remaining snapshots (`modules/payment/database/migrations/payment_db_triggers.sql:13-53,59-70`). The target status vocabulary and how to distinguish “paid by receipt” from “zero due after an adjustment” are not established here. Define that mapping before implementation; never infer a status solely from a legacy `Unpaid` label or assume it proves a bill is a draft/unposted record.

## 14. Unresolved business and operational decisions

Confirmed policies removed from the open list:

1. One-Time fees apply once per student lifetime, checked against canonical student identity and all historical assessment records.
2. Student accounts display all eligible open terms separately, with a consolidated outstanding total.
3. Accounting Officers submit Student Credit application requests; a different Accounting Manager approves or rejects them.
4. Verified payments without a current eligible bill remain on reconciliation hold; they do not automatically become Student Credit.
5. Final Draft Billing approval binds to the exact latest revision and snapshot hash and covers the complete revision history.
6. Every Draft Billing revision requires an uploaded document, reference number, and explanation.

The following remain implementation gates and must not be assumed:

1. **Registrar eligibility and timing:** authoritative enrollment status and effective assessment date.
2. **Historical Registrar corrections:** handling of program/course or year-level changes after assessment.
3. **Standard fee rules:** exact eligibility and selection evidence for each Standard fee.
4. **One-Time history reconciliation:** duplicate historical One-Time records and student identity merges that affect lifetime eligibility.
5. **Legacy non-zero discount rows:** collection using stored historical balance, hold for reconciliation, or another controlled treatment. No discount distribution basis is authorized.
6. **Legacy Verified payments:** reconciliation of fully/partially unallocated, NULL-status, or provenance-incomplete payments.
7. **Credit lifecycle:** aging, carry-forward, unclaimed credit, statement presentation, and student ownership reconciliation after Registrar merges.
8. **Credit refunds:** detailed refund authority and operational workflow.
9. **Allocation reversal/reassignment:** authority, workflow, and evidence requirements.
10. **Historical reporting:** whether as-of outstanding balances are required in addition to current snapshots and verified-at collection periods.
11. **Production environment:** DECIMAL precision, PHP integer width, database engine/trigger state, transaction isolation, migration history, and idempotency support.
12. **Evidence handling:** accepted document types, retention/access policy, integrity hash, and durable storage reference.

## 15. Proposed implementation sequence after review

1. Resolve or explicitly defer the Section 14 decisions; obtain Accounting Manager/business-owner sign-off for the calculation and credit rules.
2. Map current local/target schema, routes, and posting states. Any production inspection must be separately authorized and read-only, with no financial data copied into this document.
3. Specify the immutable posting model and idempotency keys for assessment items, verified receipts, allocations, reversals/reassignments, adjustments, student-credit deposits/applications, and refunds. Keep PayMongo provider fees outside student obligations.
4. Implement the exact `Money` boundary and focused calculation service in an isolated development branch/database. Do not change production data.
5. Add an exception/reconciliation report and compare canonical calculations with existing projections, especially legacy rows. Stop automated posting for unresolved non-zero legacy discounts until the approved treatment is explicit.
6. Migrate consumers in controlled order: assessment writer; item/student balance and SOA; cashier quote/validation; online validation and settlement; Payment Concern/OCR review; accounting reports, dashboards, and exports.
7. Integrate OR-03 evidence and maker-checker posting. Keep approved-but-unposted requests visibly pending. Ensure a different Manager checks each request and all posting is append-only.
8. In an isolated database, validate the Section 16 scenarios and reconciliation/rollback behavior. Compare old/new results without production writes.
9. Complete accounting, security, migration, and code review before any separately approved release. This document does not authorize deployment or migration.

## 16. Test scenario matrix

This is a required future validation matrix; **no tests were run in Phase 4.2**.

| Scenario | Expected calculation/posting result | Gate or exception |
|---|---|---|
| Required Standard fee applies to the student's program/year and term | Item snapshot included once; gross and effective amount equal its exact centavo amount before adjustments | None if applicability evidence is complete |
| Inactive or wrong-term fee version | No assessment created | Reject or review; never substitute a current version |
| Non-Mandatory Standard fee or legacy Optional/Manual behavior | Do not add an active assessment under the confirmed Mandatory-only, Standard/One-Time scope | Hold/reject as legacy or configuration exception |
| Duplicate fee selected or duplicate fee version already assessed | No duplicate obligation | Reject selection or reconcile historical duplicate |
| Partial valid payment | Posted allocation reduces targeted item by exact cents; remaining is positive | Projections reconcile |
| Full valid payment | Item outstanding reaches zero; payment allocation equals amount applied | Status follows approved status mapping |
| Verified payment exceeds eligible obligation | Allocate only amount due; post exact excess to separate Student Credit atomically | No negative bill; failure leaves visible exception/rollback |
| Cash tender exceeds amount retained | `change_amount` is excluded from student payment/allocation/credit | Reconcile payment amount to amount retained |
| Online checkout includes processing fee | Allocate only the student base amount; provider fee remains separate | Verify provider settlement amount and idempotency |
| Verified payment has no allocation and no credit posting | Exclude from allocated balance and flag | Reconciliation exception; do not silently spend as credit |
| Payment is Pending, Failed, Rejected, Cancelled, Expired, NULL, or unknown | No official collection or balance reduction | Exception report includes source/status |
| `Verified` lacks required verifier, timestamp, or provider provenance | No recognized posting | Quarantine/reconcile evidence |
| Duplicate webhook or retry | One receipt posting and one allocation/credit result | Idempotency key prevents duplicate value |
| Allocation amount exceeds retained verified payment | Transaction rejected or rolled back | Integrity exception |
| Allocation reversed and reassigned | Original row remains; linked compensating and replacement events net to the correct item amounts | Required approval/evidence and audit link |
| Posted debit adjustment | Effective assessed amount rises by the exact posted amount | Pending/approved-but-unposted request has no effect |
| Posted credit adjustment below existing allocations | Outstanding floors at zero; excess allocated value becomes linked Student Credit | No direct edit/delete; approved compensation required |
| Credit application posted | Reduces available Student Credit and the named obligation exactly once | Independent Manager approval and posting commit required |
| Credit application reversal | Restores available Student Credit and reverses the original obligation effect | Must link to original application |
| Credit deposit reversal | Reduces available Student Credit by the linked original deposit amount | Must link to original deposit |
| Refund reversal | Restores credit only after the corresponding refund reversal is confirmed and posted | No credit restoration based only on a request |
| Correction request approved but ledger posting fails | Request remains approved-pending-posting; no completion claim or duplicate retry | Visible retryable exception |
| Manager attempts self-approval or unauthorized override | Request decision rejected | Different authorized Manager required; no Admin bypass |
| Draft billing revision changes after approval | Previous approval cannot authorize the changed snapshot | Revision/hash mismatch invalidates approval |
| Draft revision has complete evidence | Revision is recorded with immutable snapshots, reference, document, and explanation | Officer maker identity and timestamp recorded |
| Draft revision is missing evidence | Reject the revision before approval | Document, reference number, and explanation required |
| Manager approves latest Draft revision | Approval binds to exact revision number/hash and full revision history | Manager must review the history and final snapshot |
| Draft changes after Manager approval | Previous approval becomes invalid and the run returns to the Manager gate | New approval required for current revision/hash |
| Manager attempts to approve own Draft revision | Reject the decision | Independent checker required |
| Credit application submitted by Officer | Remains pending until an independent Manager approves | No self-approval or Admin override |
| Credit application approved but not posted | No change to available credit or target billing balance | Completion only after posting transaction commits |
| Verified payment without a current eligible bill | Remains on reconciliation hold | No automatic Student Credit deposit |
| Multiple open academic terms | Display every term separately and show consolidated outstanding total | Keep term/item histories distinct |
| One-Time fee assessed in an earlier term | Reject duplicate lifetime assessment for the same canonical identity | Search all historical billing records |
| One-Time history or identity cannot be reconciled | Hold assessment for review | Do not create a possible duplicate obligation |
| Credit adjustment creates excess allocation | Post linked allocation reversal and Student Credit deposit without deleting the original allocation | Atomic, idempotent sequence; no duplicate credit on retry |
| Historical billing has non-zero `discount_amount` | Preserve original row and value; do not allocate discount across items | Hold/collection handling follows approved legacy decision |
| Multiple open billings across same and different terms | Display every eligible open term separately and show the consolidated outstanding total | Preserve each item's original term; a consolidated display does not authorize cross-term payment allocation |
| Student credit application to another bill | Apply only through a request naming the target item, amount, and term after an independent Manager approves and the posting commits | No automatic or silent cross-term application |
| Refund request from credit | Separate approved refund event; credit decreases only when refund posts | No automatic refund |
| Header/item projection mismatch | Rebuild from canonical events or flag discrepancy | Never silently accept stale header as truth |
| Amount with malformed text, exponent, negative value, >2 decimals, or overflow | Reject before financial write | No implicit float conversion or rounding |
| Maximum supported amount and centavo boundary | Exact parse, comparison, persistence, and round trip | Verify DB precision and integer width |
| Export compared with on-screen read model | Same exact assessment, allocations, credit, outstanding, and exceptions | No independent export formula |

## 17. Phase 4.2 completion criteria

Phase 4.2 may be marked specification-complete only after review confirms that:

1. Credit applications are not double-deducted from outstanding balance.
2. Credit event and reversal directions are explicit.
3. Fee applicability matches the Mandatory-only, Standard/One-Time active setup.
4. One-Time lifetime applicability is reflected in the specification and required scenarios.
5. Draft revision approval binds to the latest revision and snapshot hash and covers revision history.
6. Every Draft revision includes the required evidence.
7. Credit application follows independent Manager approval.
8. No-current-bill verified payments remain on reconciliation hold.
9. Student account read models include all open terms and a consolidated total.
10. Remaining unresolved decisions are explicitly retained as implementation gates.

These corrections amend the specification only. They do not authorize application code changes, database schema changes, migrations, triggers, permissions, financial record updates, production inspection, deployment, or PR merging.

**Next phase:** Phase 4.3 may begin with a reviewed implementation design only after the corrected specification has been saved, checked for consistency, and approved. Resolve or explicitly defer every unresolved decision affecting financial posting, with safe exception behavior, before implementation.

## Phase 4.2 conclusion

The target calculation model is defined without active discounts or scholarships. The main implementation risks are legacy discount dependencies in billing/allocation/reporting projections, the absence of a student-credit posting path, inconsistent latest-billing-only readers, and float-based money boundaries. The legacy references must be preserved and reconciled deliberately; bypassing them without a per-record transition rule can change historical results.

The remaining blockers are listed in Section 14. Review and approve those policies before Phase 4.3 begins. No application files, schema, migrations, triggers, permissions, database records, or production systems were changed in this phase.
