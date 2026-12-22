# SMS2 OR-03 — Phase 4.3B Financial Calculation Design

- **System:** SMS2 Payment Management System
- **Prepared:** 2026-12-14
- **Status:** Technical design draft; unresolved policy gates are owner-approved for deferral with manual holds; standalone Money core is authorized on an isolated branch
- **Source branch reviewed:** `feat/accounting-manager-approval-workflows-2026-12-14`
- **Source commit reviewed:** `8bf140008981f0d3e6309c7fe8528f6585a22f5d`
- **Money core branch:** `feat/or03-money-core-2026-12-14`
- **Policy inputs:** OR-03 approved decisions and `docs/or03-financial-calculation-foundation.md`
- **Database boundary:** Current local Payment and SMS2 Core schemas inspected using SELECT-only metadata queries; production was not accessed

## 1. Purpose and status

This document turns the approved Phase 4.2 calculation contract into a proposed technical boundary for exact money, immutable posting events, and shared balance reads. It is a design artifact, not an implementation specification for a particular physical schema. The final table layout, indexes, constraints, backfill, and migration sequence depend on a fresh target-schema inventory.

The Phase 4.3A source audit found separate calculations across billing, allocation, cashier, SOA, online validation, and accounting reports. The current project directory has no Git metadata, so the source was checked against the pinned feature-branch commit through its archived source snapshot and GitHub branch metadata. The separate `review-pr29` checkout remains dirty and was not used or modified.

The current local XAMPP instance was confirmed as MariaDB 10.4.32 on port 3307, with `payment_db` and `sms2_db` reachable. The schema-only recheck below reconciles with the earlier Phase 3 recovered-snapshot report. The server reports `@@read_only = 0`; the audit used only `SELECT` statements against server metadata and `information_schema`, and did not retrieve student or financial row values. This was query-only by execution, not enforced by a read-only database account. No production database was contacted.

## 2. Scope and guardrails

This design covers academic payment calculations and their read models. It excludes School Sales refund processing, other department integrations, and production deployment.

- No active discount or scholarship calculation is introduced.
- Existing discount columns, historical values, triggers, and old reader behavior are preserved until an approved transition plan exists.
- Posted financial records remain immutable. Corrections use linked compensating events.
- A correction request or Manager approval is not a financial posting. Financial output changes only when the posting transaction commits.
- Accounting Officer is the maker; a different Accounting Manager is the checker. No amount-based bypass, Accounting Admin override, or self-approval is introduced.
- A Student Credit refund is a separate approved request and payment-out workflow. Student Credit is never represented as a negative billing balance.
- Unknown legacy records are exceptions. This design does not infer their meaning or silently convert them.
- No application code, database record, schema, migration, trigger, permission, production setting, or test was changed or executed for this design.

## 3. Confirmed rules and open decisions

### 3.1 Confirmed policy inputs

| Policy | Design consequence |
|---|---|
| Active assessments include applicable Mandatory fees with Standard and One-Time behavior only. | Fee applicability is resolved before an assessment event is posted; Optional/Manual and other legacy behavior is not silently included. |
| Active discount and scholarship computation is out of scope. | The new formula has no discount or scholarship term. Historical discount support remains a transition concern. |
| Fee correction uses compensating adjustments; original posted records remain preserved. | A correction creates linked events after independent Manager approval; it does not edit or delete the original item, payment, or allocation. |
| Student overpayment becomes separate Student Credit; refund is a separate request. | New payable amounts cannot be negative; credit application and refund are distinct event types. |
| Every correction requires a document, reference number, and explanation. | Evidence metadata must be bound to the correction request and approval. Evidence storage and retention remain open design gates. |
| Accounting Officer prepares the request; Accounting Manager independently approves or rejects it. | Maker/checker identity is enforced by the posting service and persisted with the decision. If the Manager is unavailable, the request waits. |
| Manager approval is required regardless of amount; no Admin override or approval bypass. | No threshold branch or alternate approver is part of the correction posting contract. |

### 3.2 Decisions still open

These policy items remain open under Phase 4.2 Section 14. The technical design must not present a choice as approved merely to enable implementation.

| Open decision | Interim technical safeguard proposed for review |
|---|---|
| Registrar enrollment status, effective assessment date, and post-assessment Registrar corrections. | Require a dated Registrar eligibility snapshot as input; stop assessment if eligibility or effective date is ambiguous. Confirm the authoritative source and correction workflow before implementation. |
| Exact Standard fee eligibility and selection evidence. | Do not infer eligibility from a user selection alone; require a resolved rule and auditable input. |
| Duplicate One-Time fee history and canonical identity merges. | Search all available history by canonical identity; hold assessment where identity or historical eligibility cannot be proven. |
| Existing billing with non-zero `discount_amount`. | Preserve its source rows and values. Do not automatically recalculate, collect against a newly computed amount, or distribute the discount until a per-record treatment is approved. |
| Existing Verified payments with no allocation, partial allocation, NULL status, or missing provenance. | Exclude from new recognized balance calculations and hold for reconciliation until source evidence and retained value are established. |
| Student Credit aging, carry-forward, unclaimed balances, ownership after Registrar merges, and statement presentation. | Keep credit separately attributable and do not expire, transfer, or apply it automatically. Define lifecycle and ownership rules before enabling applications. |
| Credit refund authority and operational payout workflow. | Do not pay out on a credit balance alone. Require a separately approved refund request and confirmed payout event. |
| Allocation reversal/reassignment authority and evidence. | Preserve the original allocation and prevent direct update/delete. Do not enable reversal/reassignment until its authority, evidence, and reason rules are approved. |
| Historical/as-of receivable reporting. | Label current balance as current. Do not claim historical balances until event-effective dates and as-of rules are approved. |
| Production precision, DB engine, triggers, isolation, migration and idempotency state. | No production migration or write. Verify actual schema and runtime guarantees using an explicitly read-only inventory. |
| Evidence types, size limits, storage, access, integrity hash, and retention. | Keep correction requests incomplete until secure evidence handling requirements are approved. |

The specific safeguards above remain **technical proposals**, not approved final accounting treatment. The owner-approved interim rule is to defer every open item and hold affected records/workflows for manual review, as recorded below.

### 3.3 Owner-approved policy deferral and implementation scope

On 2026-12-14, the system owner approved deferring the unresolved Phase 4.2 policy decisions while affected records remain on manual review/hold. This deferral applies to every open item in the table above; it does not decide the eventual accounting treatment.

- Non-zero legacy discounts, incomplete/unknown/unallocated payments, and ambiguous eligibility or student identity remain exceptions. They do not enter automated recalculation, posting, allocation, or credit creation.
- Credit aging/carry-forward, refunds, allocation reversals/reassignments, historical balance rules, and incomplete evidence handling remain unavailable for automated posting until their policies are separately decided.
- The approval authorizes development of the standalone exact-money core on an isolated branch. It does not authorize wiring that utility into payment posting, changing balances, applying migrations, enabling blocked workflows, or touching production.
- Manual review is a temporary operational hold. It must not be represented to users as a final accounting decision.

## 4. Authoritative calculation contract

All calculations occur per assessed fee item before roll-up. Store financial event amounts as non-negative centavos; use event type to determine direction.

```text
gross_assessed_cents
  = sum(posted applicable assessment amounts)

effective_assessed_cents
  = gross_assessed_cents
  + posted debit adjustments
  - posted credit adjustments

net_payment_allocations_cents
  = posted payment allocations
  - posted allocation reversals
  + posted replacement allocations

posted_credit_applications_cents
  = posted applications to this item
  - linked application reversals

item_outstanding_cents
  = max(0,
      effective_assessed_cents
      - net_payment_allocations_cents
      - posted_credit_applications_cents)

available_student_credit_cents
  = posted credit deposits and authorized increases
  - posted credit applications
  - posted refunds
  + confirmed posted reversals of those events
```

Credit applications are not payment allocations and must not be deducted twice. A reversal always links to the original event and offsets that event's effect. A refund reversal increases available credit only after the returned funds or refund reversal has been confirmed and posted.

If a posted credit adjustment lowers an item below its existing allocation, keep the original allocation. Post a linked allocation reversal for the excess and a Student Credit deposit linked to the source payment/allocation. After the atomic posting, the bill remains at zero outstanding and the student credit contains the reconciled excess.

## 5. Money boundary

### 5.1 Representation

The proposed application boundary is an immutable `Money` value (or equivalent central utility) represented internally as integer centavos. Authoritative constructors accept either a validated integer-centavo value or a decimal string from a trusted database/API boundary. They do not accept PHP floats.

Decimal input is trimmed at the transport boundary, then must match a strict decimal grammar with zero, one, or two fractional digits. Reject signs, exponent notation, thousands separators, non-numeric values, more than two decimal places, and values outside the verified storage/runtime limit. Do not round malformed input into a payable amount.

All additions, subtractions, comparisons, and allocations use checked integer arithmetic. The implementation must verify 64-bit PHP integer support and cap values at the lesser of the verified database precision and PHP integer capacity. If that ceiling is insufficient, use a reviewed decimal/integer-string arithmetic library rather than a float fallback.

### 5.2 Persistence and APIs

- Keep PDO `DECIMAL` values as strings and persist canonical values as decimal strings to an appropriately sized `DECIMAL(p,2)` column, after the real schema is inventoried.
- Do not use SQL `FLOAT` or `DOUBLE` for financial posting values.
- Serialize amounts as decimal strings in APIs and exports. If cents are exposed, serialize them as a decimal string too, so browser integer precision cannot silently truncate large amounts.
- Apply one documented rounding rule only at a named conversion boundary when an external calculation can produce fractional centavos. No per-row or repeated intermediate rounding is allowed.
- Keep PayMongo processing fees and checkout totals separate from the student's base payment. Only the verified retained base amount participates in obligation allocation or Student Credit.
- Cash change is not student payment value. Reconcile `amount` as the retained amount and keep `cash_received`/`change_amount` as tender evidence.

The exact maximum supported amount and final database precision are open until the target schema and financial volume are confirmed.

## 6. Logical posting-event contract

The accounting contract requires one authoritative logical source for posted effects. Whether it is implemented as one journal table or several typed append-only tables is a physical schema decision that must follow the target-schema inventory. A posting must never be counted once from a legacy row and again from a mirrored event.

Every posted event should carry, at minimum:

- stable event ID and event type;
- positive integer-centavo amount and explicit economic direction from the type;
- student identity and, where applicable, billing, term, and item references;
- source type and source record ID (receipt, approved correction, credit application, refund, or assessment);
- original-event reference for a reversal/replacement;
- actor, independent approver where required, and posting timestamp;
- evidence/reference metadata where policy requires it;
- a unique idempotency key and correlation ID;
- effective date only if an approved as-of reporting rule defines it.

Proposed event types and effects:

| Event type | Item outstanding effect | Student Credit effect |
|---|---:|---:|
| `ASSESSMENT_POSTED` | Increases assessed amount | None |
| `PAYMENT_ALLOCATION_POSTED` | Decreases outstanding | None |
| `PAYMENT_ALLOCATION_REVERSED` | Restores outstanding for the reversed amount | None by itself |
| `ADJUSTMENT_DEBIT_POSTED` | Increases assessed amount | None |
| `ADJUSTMENT_CREDIT_POSTED` | Decreases assessed amount, floored at zero outstanding after allocation reconciliation | None by itself |
| `STUDENT_CREDIT_DEPOSIT_POSTED` | None | Increases available credit |
| `STUDENT_CREDIT_APPLICATION_POSTED` | Decreases the named item's outstanding | Decreases available credit |
| `STUDENT_CREDIT_APPLICATION_REVERSED` | Restores the named item's outstanding | Restores available credit |
| `STUDENT_CREDIT_DEPOSIT_REVERSED` | None | Decreases the linked original deposit |
| `STUDENT_CREDIT_REFUND_POSTED` | None | Decreases available credit once payout is posted |
| `STUDENT_CREDIT_REFUND_REVERSED` | None | Restores credit only after refund funds are returned/confirmed |

These logical types do not authorize every workflow today. In particular, credit application, allocation reversal/reassignment, adjustment posting, and refunds remain gated by the applicable approval, evidence, and unresolved policy decisions.

### 6.1 Event immutability and idempotency

- Posted event rows are append-only. Financial corrections add a linked compensating event; they never update/delete the posted original.
- Approval/request rows are workflow records, not posted financial events. An `ApprovedPendingPosting` request remains pending until its posting transaction commits.
- Use a unique database constraint for each idempotency key. A repeated request returns the original posting result, not a second event.
- Record complete source links and reversal relationships; reject orphan reversals and cross-student/item mismatches.
- Use transactional locks for the source payment, target item/credit balance, and relevant approval state. Recheck eligibility and remaining values inside the transaction before inserting events.
- Projection update or rebuild failure must roll back the posting or create a durable, visible exception. Do not report success while its allocation, credit, or balance projection is incomplete.

## 7. Shared read model

Create one calculation/read service as the only place that resolves posted financial events into current balances. It should return a typed result, not a collection of unrelated header/item totals. The calculation core should be deterministic and side-effect free; database access, event posting, and serialization sit around it.

The result contract should include:

| Result | Required content |
|---|---|
| Student account | Every eligible open academic term separately, plus a consolidated outstanding total. Consolidation is display/reporting only and does not authorize cross-term payment allocation. |
| Term/item details | Student and term identity, original fee-version snapshot, gross assessment, posted debit/credit adjustments, net allocations, posted credit applications, and non-negative item outstanding. |
| Student Credit | Available credit shown separately from each term's outstanding balance, with links to its posted source events. |
| Payment quote | Eligible item scope, exact amount due, permitted payment amount, separate provider fee/tender information, and quote/version token if stale-value protection is required. |
| Exceptions | Unknown status/provenance, unallocated/partial legacy receipt, non-zero legacy discount, missing source, duplicate event, stale projection, or arithmetic/storage-limit failure. |
| Metadata | Calculation version, as-of/current timestamp, source event watermark or equivalent, and reconciliation status. Historical as-of semantics remain gated. |

The current source consumers that must converge on this contract are student account balance and SOA, cashier lookup/quote/validation, online QR validation/settlement, Payment Concern review, accounting reports, dashboard, and exports. A consumer must not recompute an alternative formula in SQL, PHP, JavaScript, or a spreadsheet-export path.

Billing header and item balance/status fields may remain for backward compatibility, but they become projections of the canonical calculation. Existing triggers and writers cannot remain competing authorities; they must be inventoried and replaced, constrained, or explicitly kept as synchronized projections in a separately reviewed migration plan.

## 8. Source-recognition and legacy transition

### New payment postings

Recognize a payment only after its status and source-specific evidence meet the approved verification contract. The current code already distinguishes live QR Ph settlements, Accounting-verified Payment Concerns, and Cashier Walk-in payments. Preserve those checks during design, then reconcile them to one verified-payment gate. A NULL/unknown status or missing timestamp/verifier/provider provenance is an exception, not an allocation or credit source.

For a verified payment with an eligible obligation, allocate the due amount to the named authorized scope. If policy-approved retained value exceeds that obligation, post the excess to Student Credit atomically with the allocation. A verified payment without a current eligible bill remains on reconciliation hold; it does not automatically become credit.

### Existing local snapshot and transition limits

The Phase 3 report describes a recovered local snapshot with `DECIMAL(10,2)` money columns, nullable payment status, one unique payment/item allocation pair, four Payment triggers, and no OR-03 adjustment or Student Credit tables. The Phase 4.3B schema-only recheck confirmed those Payment-schema facts and also confirmed the current local Core schema and migration-artifact boundary. These are local findings only; they do not establish production schema or applied migrations.

### Phase 4.3B current local schema recheck

The audit connected to the local databases identified by the project configuration: Payment on `payment_db` and SMS2 Core on `sms2_db`, both on MariaDB 10.4.32 at port 3307. Only server metadata and `information_schema` metadata were selected. No business-table records, row counts, student details, payment amounts, or other financial values were queried.

| Area | Current local observation | Design impact |
|---|---|---|
| Database/server boundary | Both databases are on MariaDB 10.4.32, port 3307. Each reports `@@read_only = 0`. | The audit executed SELECT-only metadata queries, but the server did not enforce a read-only account. Use a dedicated read-only account for future inventories. |
| Payment table inventory | 15 InnoDB application tables, including `billing`, `billing_items`, `payments`, `payment_allocations`, `fees`, `students`, Payment Concern/OCR, PayMongo, bank-statement, and `scholarships` tables. | `scholarships` and discount columns remain legacy schema objects even though active discount/scholarship calculation is out of scope. Preserve them until a reviewed transition plan exists. |
| Academic financial precision | All inspected Payment money columns use `DECIMAL(10,2)`. `ocr_results.confidence_score` and `scholarships.discount_percentage` use `DECIMAL(5,2)`. | The current local Payment schema ceiling is confirmed for this snapshot only; production precision remains unknown. Keep `DECIMAL(5,2)` percentages separate from monetary amounts. |
| Recognition state | `payments.payment_status` is nullable and `payments.verified_at` is nullable. | Unknown or incomplete receipts remain reconciliation exceptions; do not use NULL as a successful payment state. |
| Allocation constraints | `payment_allocations` has a unique `(payment_id, billing_item_id)` index. Its FKs restrict deletion of linked payments/items. `billing_items.billing_id` uses `ON DELETE CASCADE`; `payments.billing_item_id` uses `ON DELETE SET NULL`. | Preserve allocation idempotency; the billing-header cascade remains a history-preservation risk and must be addressed in a future schema plan. |
| Payment triggers | Four triggers are installed: three derive header/item summary values and one increments `billing_items.paid_amount` after allocation insert. No allocation UPDATE/DELETE trigger was found. | Existing triggers are projection behavior, not a complete immutable event model. A new writer must not mutate allocations directly or double-apply the insert trigger. |
| Payment migration state | No table matching migration/schema-version tracking candidates exists. No managed billing or OR-03 correction, adjustment, or Student Credit tables are present in `payment_db`. | The local DB cannot reconstruct executed migration filenames. The branch's Managed Billing/OR-03 migrations are not installed in this local snapshot; this does not prove production state. |
| Core tables and triggers | 11 InnoDB tables are present, including `users`, `roles`, `role_permissions`, and `activity_logs`. No triggers are installed in `sms2_db`, and no migration-tracking table was found. | The checked-in `database/pms_core_schema.sql` defines append-only UPDATE/DELETE triggers for `activity_logs`, but the current local DB lacks them. This source-versus-local difference needs a separate Core migration/reconciliation review. |

The local Payment database therefore confirms the earlier Phase 3 financial schema baseline. One newly explicit discrepancy is that the checked-in Core DDL contains two `activity_logs` append-only triggers that are absent from the current local Core database. Do not assume these controls are installed from the DDL alone. The Core `roles` table contents were not queried in this schema-only pass; use the Phase 3 role-state findings only as prior local evidence and recheck role rows separately if role migration planning requires it.

The checked-in trigger source derives item remainders as gross `amount - paid_amount`; the header insert trigger deducts `discount_amount`; allocation inserts increment item `paid_amount`; there is no allocation update/delete trigger. Existing allocations and projection fields therefore cannot be reinterpreted without reconciliation. The legacy schema has no universal posted indicator, so `Unpaid` is not proof that a billing record is a Draft.

Do not backfill events or rebuild projections until the target schema is inspected and each legacy row class has an approved mapping. Backfill must be repeatable, traceable to its original row, and compared against the original totals; mismatches go to an exception report and never auto-correct historical records.

## 9. Implementation order after design review

1. **Preserve the local schema baseline:** the current Payment/Core inventory is complete for this local snapshot. For any follow-up inventory, use a dedicated read-only account. Treat production verification as separate work requiring an explicitly authorized read-only target; do not export student-level or monetary values.
2. **Resolve/defer policy gates:** obtain Accounting Manager/business-owner decisions for legacy discounts, Standard eligibility, Registrar timing/corrections, One-Time identity, old unallocated payments, credit lifecycle/refunds, allocation reversal/reassignment, historical reporting, and evidence handling. A defer decision must name the safe hold/exception behavior.
3. **Approve physical event model:** choose authoritative tables, event constraints, source/reversal links, precision, indexes, lock order, and migration/backfill plan from actual schema evidence.
4. **Review and validate the Money boundary:** a standalone `modules/payment/includes/PaymentMoney.php` value object now exists on `feat/or03-money-core-2026-12-14` with exact decimal-string parsing, checked centavo arithmetic, configurable storage limits, and deterministic formatting. It is not integrated into any financial writer; tests and review remain pending before use.
5. **Implement pure calculation/read model:** item-level equations, all-open-terms result, Student Credit separation, and exception outputs. Compare the result with existing projections without writing to production.
6. **Implement posting services:** verified payment allocation plus credit remainder, adjustment and reversal events, Student Credit applications/refunds, approval/evidence binding, and idempotent transactions in an isolated branch/database.
7. **Migrate consumers incrementally:** assessment, account/SOA, cashier, online, OCR/Payment Concern, reports, dashboards, and exports. All use the same read result.
8. **Validate only in isolated databases:** run the Phase 4.2 scenario matrix, rollback/retry tests, concurrency tests, projection reconciliation, and output comparisons. Production migration/release requires a separate authorization.

## 10. Readiness gates

| Gate | Status | Evidence needed to close |
|---|---|---|
| Phase 4.2 calculation contract reviewed | **Ready as design input** | Preserve its unresolved decision list; do not reinterpret it as production approval. |
| Phase 4.3A source architecture audit | **Complete** | Source audit at pinned commit; the report remains a local artifact due that task's no-push instruction. |
| Current local Payment/Core DB inventory | **Complete, local only** | MariaDB 10.4.32 on port 3307; Payment/Core table, money-column, trigger, FK, unique-index, and migration-tracking metadata inspected with SELECT-only queries. `@@read_only=0`, so read-only was procedural rather than server-enforced. |
| Production schema/migration state | **Not verified** | No production access was attempted. Requires a separately authorized read-only inventory. |
| Business decisions affecting posting | **Deferred with manual holds** | System owner approved deferring all unresolved Phase 4.2 items on 2026-12-14; affected records/workflows remain on hold until individual accounting policies are decided. |
| Physical event schema and migration plan | **Pending** | Target schema, engine/precision, trigger and FK inventory, concurrency/idempotency review. |
| Standalone Money core | **Implemented on isolated branch; unverified** | `modules/payment/includes/PaymentMoney.php` is not integrated into posting paths. No test suite was run. Review and an authorized test/validation pass are required before use. |
| Posting integrations, migrations, and deployment | **Not started** | Separate review and authorization after policy, schema, Money, and testing gates. |

## 11. Phase 4.3B completion criteria

The design is ready for implementation review only when:

- the exact Money input, arithmetic, overflow, persistence, and API serialization contract is approved;
- one canonical logical posting source and its reversal/idempotency contract are selected;
- all balance consumers are mapped to the single item-level read model;
- legacy discounts, unallocated payments, nullable/unknown statuses, and old allocations have approved per-record transition/hold rules;
- Student Credit deposit/application/reversal/refund gates are explicit;
- the current target schema and production boundary are clearly identified, without treating the recovered local snapshot as production evidence;
- all unresolved business decisions are decided or formally deferred with a named safe exception behavior;
- application tests and migration review are planned in an isolated environment.

Until these criteria are met, do not add a financial write path, run a migration, or report an approved correction as posted. This draft does not authorize deployment, production inspection, or production data changes.

