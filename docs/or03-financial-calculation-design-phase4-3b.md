# SMS2 OR-03 — Phase 4.3B Financial Calculation Design

- **System:** SMS2 Payment Management System
- **Prepared:** 2026-12-14
- **Status:** Technical design draft; implementation and deployment are not authorized by this document
- **Source branch reviewed:** `feat/accounting-manager-approval-workflows-2026-12-14`
- **Source commit reviewed:** `8bf140008981f0d3e6309c7fe8528f6585a22f5d`
- **Policy inputs:** OR-03 approved decisions and `docs/or03-financial-calculation-foundation.md`
- **Database boundary:** Prior Phase 3 local recovered-snapshot report reviewed; no database connection was made for this design

## 1. Purpose and status

This document turns the approved Phase 4.2 calculation contract into a proposed technical boundary for exact money, immutable posting events, and shared balance reads. It is a design artifact, not an implementation specification for a particular physical schema. The final table layout, indexes, constraints, backfill, and migration sequence depend on a fresh target-schema inventory.

The Phase 4.3A source audit found separate calculations across billing, allocation, cashier, SOA, online validation, and accounting reports. The current project directory has no Git metadata, so the source was checked against the pinned feature-branch commit through its archived source snapshot and GitHub branch metadata. The separate `review-pr29` checkout remains dirty and was not used or modified.

The Phase 3 report says the recovered local MariaDB instance previously ran on port 3307 and was inspected with SELECT statements. In the current session, no MySQL/MariaDB process or listener was found on ports 3306 or 3307. The current local database schema and migration state therefore remain unverified. No production database was contacted.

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

The safeguards above are **proposed fail-closed behavior**, not final business-policy decisions. Accounting Manager/business-owner review is required for any operational restriction or exception rule.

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

The Phase 3 report describes a recovered local snapshot with `DECIMAL(10,2)` money columns, nullable payment status, one unique payment/item allocation pair, four triggers, and no OR-03 adjustment or Student Credit tables. It reported no discounted billing headers in its inspected sample. It also reports no application migration-tracking table in the recovered local Payment/Core schemas. These findings describe that snapshot only.

The checked-in trigger source derives item remainders as gross `amount - paid_amount`; the header insert trigger deducts `discount_amount`; allocation inserts increment item `paid_amount`; there is no allocation update/delete trigger. Existing allocations and projection fields therefore cannot be reinterpreted without reconciliation. The legacy schema has no universal posted indicator, so `Unpaid` is not proof that a billing record is a Draft.

Do not backfill events or rebuild projections until the target schema is inspected and each legacy row class has an approved mapping. Backfill must be repeatable, traceable to its original row, and compared against the original totals; mismatches go to an exception report and never auto-correct historical records.

## 9. Implementation order after design review

1. **Restore read-only verification access:** confirm the intended local database target, start/restore it only through the user's normal XAMPP workflow, and use a dedicated read-only database account if available. Record table/column precision, engines, triggers, FKs, indexes, and migration artifacts; do not export student-level or monetary values.
2. **Resolve/defer policy gates:** obtain Accounting Manager/business-owner decisions for legacy discounts, Standard eligibility, Registrar timing/corrections, One-Time identity, old unallocated payments, credit lifecycle/refunds, allocation reversal/reassignment, historical reporting, and evidence handling. A defer decision must name the safe hold/exception behavior.
3. **Approve physical event model:** choose authoritative tables, event constraints, source/reversal links, precision, indexes, lock order, and migration/backfill plan from actual schema evidence.
4. **Implement the Money boundary alone:** exact decimal-string parser, checked centavo arithmetic, storage/overflow limits, and deterministic formatting. No financial writer changes until this boundary is reviewed.
5. **Implement pure calculation/read model:** item-level equations, all-open-terms result, Student Credit separation, and exception outputs. Compare the result with existing projections without writing to production.
6. **Implement posting services:** verified payment allocation plus credit remainder, adjustment and reversal events, Student Credit applications/refunds, approval/evidence binding, and idempotent transactions in an isolated branch/database.
7. **Migrate consumers incrementally:** assessment, account/SOA, cashier, online, OCR/Payment Concern, reports, dashboards, and exports. All use the same read result.
8. **Validate only in isolated databases:** run the Phase 4.2 scenario matrix, rollback/retry tests, concurrency tests, projection reconciliation, and output comparisons. Production migration/release requires a separate authorization.

## 10. Readiness gates

| Gate | Status | Evidence needed to close |
|---|---|---|
| Phase 4.2 calculation contract reviewed | **Ready as design input** | Preserve its unresolved decision list; do not reinterpret it as production approval. |
| Phase 4.3A source architecture audit | **Complete** | Source audit at pinned commit; the report remains a local artifact due that task's no-push instruction. |
| Current local Payment/Core DB inventory | **Blocked** | In this session no DB listener was present on 3306/3307; obtain current SELECT-only schema inspection after the intended local DB is available. |
| Production schema/migration state | **Not verified** | No production access was attempted. Requires a separately authorized read-only inventory. |
| Business decisions affecting posting | **Open** | Decisions or explicit safe deferrals from Accounting Manager/business owner. |
| Physical event schema and migration plan | **Pending** | Target schema, engine/precision, trigger and FK inventory, concurrency/idempotency review. |
| Application implementation and tests | **Not started** | Separate authorization and isolated development/test database after the gates above. |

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

