# OR-03 Financial Adjustment Technical Specification

**Plan:** SMS2 Master Rebuild Plan — OR-03 workstream  
**Phase:** Phase 2 — Technical Specification  
**Document status:** Phase 2 specification committed; Phase 3 local recovered-snapshot audit completed; production verification and owner review pending  
**Date:** 2026-12-14  
**Scope:** Payment Management only. Registrar, Enrollment, and other departmental integrations remain out of scope until separately scheduled.  
**Implementation status:** Specification only. No migrations, production changes, or live financial-data changes are authorized by this document.

This document is the canonical target-behavior specification for OR-03 financial adjustments. It reconciles the owner-approved decisions with the Phase 1 repository audit. Where older implementation notes describe current branch behavior differently, use this document for the target behavior and use the implementation notes only as a status record. The source audit is documented in docs/or03-ledger-and-balance-audit.md.

## 1. Purpose and outcomes

OR-03 must correct financial mistakes while preserving the original records, producing one consistent amount due across the student account, Statement of Account (SOA), cashier collection, online payment validation, reports, and exports.

The system must:

- preserve posted billing, payment, allocation, receipt, adjustment, and audit history;
- route financial correction requests from an Accounting Officer maker to an independent Accounting Manager checker;
- record excess verified payment as student credit, with refunds handled through a separate approval workflow;
- require a document, reference number, and explanation for each correction request;
- ensure a pending or approved-but-unposted correction never changes a financial balance;
- publish an adjustment to users and reports only after an atomic, idempotent posting;
- derive every financial output from the same calculation and eligibility rules.

## 2. Owner-approved policy decisions

These are policy inputs, not proposed defaults:

1. **Fee correction:** Use compensating adjustments. Never directly rewrite or delete a posted financial record.
2. **Student overpayment:** Record the excess as student credit. A refund requires a separate request and approval workflow.
3. **Evidence:** Every correction request requires an uploaded document, a reference number, and an explanation.
4. **Separation of duties:** Accounting Officer is the maker. Accounting Manager is the independent checker.
5. **Approval:** Every in-scope financial correction requires Manager approval regardless of amount. No self-approval, Accounting Admin override, automatic bypass, or approval ceiling is authorized. If an authorized Manager is unavailable, the request waits.
6. **Draft Billing revision:** Manager approval must apply to the exact final draft revision being processed. Approval of that run is approval of every correction contained in that exact revision.

Registrar-owned identity and enrollment data and Accounting Admin-owned fee master/version policy remain outside Officer correction authority. Correct source data at its owning system and revalidate the Payment snapshot.

## 3. Terms and financial invariants

- **Original Billing** means the immutable, verified posted obligation for the student and billing scope, with applicable discounts represented exactly once in its authoritative basis.
- **Debit adjustment** increases the amount owed for a billing item.
- **Credit adjustment** decreases the amount owed for a billing item. These terms describe student-obligation adjustments; they do not define general-ledger debit/credit accounts.
- **Valid allocated payment** is an allocation backed by a verified, eligible payment under the Payment system's authoritative source/status rules, net of posted allocation reversals. Test, failed, pending, or otherwise ineligible attempts are not official collections.
- **Student credit** is a separate liability/balance record for verified payment value not currently applied to an obligation. It is never a negative billing item or negative amount due.
- **Posted** means the immutable adjustment/credit/allocation effects and their balance projections have committed successfully. An approval intent is not a posting.

The canonical equations are:

- Effective Billing = Original Billing + Posted Debit Adjustments - Posted Credit Adjustments
- Outstanding = max(Effective Billing - Valid Allocated Payments, 0)
- Available Student Credit = Posted Credit Deposits - Posted Credit Applications - Posted Refunds

Calculate at billing-item level and aggregate for the student, term, and account views. When a correction reduces an item below the amount previously allocated, the excess allocation must be transferred through explicit compensating allocation/credit entries so that the item has no over-allocation and the student receives the matching credit. Preserve the original allocation row and link each reversal/transfer to it. Never silently rewrite an allocation.

A credit must not be counted both as an allocation against billing and as student credit. Every posting group that moves value from an item to credit must have linked, equal-value effects and one idempotency key. Credit application to a later bill is not authorized by this specification; until an owner decision and workflow exist, do not auto-apply credit.

## 4. Exact-money and discount rules

- Use integer minor units (centavos for the current two-decimal currency) or exact decimal database arithmetic in all calculations. Do not calculate financial values with binary floating point.
- Store monetary amounts in exact fixed-precision database types after Phase 3 confirms the deployed schema. Normalize input once; reject unsupported precision, overflow, malformed values, and invalid signs. Do not silently round a correction into a different amount.
- Each adjustment entry is immutable, has a currency/scope, a unique business reference, and links to its request, target billing item, original snapshot, and posting group.
- Discounts must be applied exactly once in Original Billing. The Phase 1 audit found a possible mismatch: billing headers can be net of discounts while billing items remain gross. Before enabling any adjustment or balance calculation, Phase 4 must decide the canonical discount representation and reconcile existing header/item behavior. Do not subtract the header discount again if the original item basis is already net, and do not use gross item balances where net payable is intended.

No adjustment may cause an obligation below zero. If a proposed credit would exceed the remaining obligation, split the effect: reduce the obligation only to zero and transfer the excess to student credit with explicit, linked entries. Reject or return the request for correction if the posting cannot be represented without a negative obligation.

## 5. Correction types and required behavior

| Correction | Required treatment |
|---|---|
| Wrong fee assigned or wrong amount billed | Post a credit adjustment against the incorrect obligation and a linked debit adjustment for the corrected obligation where applicable. Preserve the original assignment and snapshots. |
| Charge should be reduced or removed | Post a credit adjustment; if valid payment allocation exceeds the corrected obligation, transfer the excess to student credit. |
| Charge was understated or omitted | Post a debit adjustment with evidence and a Manager decision before posting. |
| Payment exceeds valid obligations | Keep the verified payment record; post the unapplied excess to student credit. Do not reject a valid overpayment solely because it is over the current obligation. |
| Payment was allocated to the wrong item | Do not edit the original allocation. Use linked compensating allocation reversal/replacement entries through a specifically authorized allocation-correction path. Do not infer that ordinary fee correction approval alone authorizes payment reallocation. |
| Refund requested from student credit | Create a separate refund request and approval/execution workflow. A correction approval does not issue a refund. Reduce available credit only when the authorized refund is actually posted. |
| Posted record deletion, direct overwrite, or ordinary amount edit | Prohibited. Use an approved compensating entry or a separately authorized workflow. |

For a fee-assignment correction, the request must identify both the incorrect obligation and the intended corrected obligation where known. The posting group must balance its obligation-side changes and make the resulting allocation and credit effects explicit. It must not alter Registrar master data, fee master data, or historical fee-version snapshots.

## 6. Request, revision, approval, and posting lifecycle

### 6.1 Posted-financial correction request

Target lifecycle:

1. **Draft:** Officer enters the target, proposed correction, explanation, reference number, and supporting document.
2. **PendingManagerReview:** Server validates permissions, evidence, target, reason, and original-value snapshot; writes an immutable request version. No billing, payment, allocation, balance, receipt, or report changes.
3. **ApprovedPendingPosting:** A different Accounting Manager approves that exact request version and snapshot. Approval is a decision only; no financial output changes yet.
4. **Posting:** The posting service rechecks the approved version, target snapshot, eligibility, and idempotency key under transaction/locking rules.
5. **Posted:** All compensating entries, credit/allocation effects, projection updates or refresh signals, and audit/outbox events commit atomically.
6. **Rejected, Stale, Cancelled, or PostingFailed:** No financial effect. A changed target or changed request requires a new version and a new Manager decision. A failed posting must be safely retryable without duplicate entries.

No person may approve a request they created. Accounting Admin and MIS Admin cannot bypass or substitute for the Accounting Manager. A request remains pending if no authorized Manager is available.

### 6.2 Managed Billing Draft revision

Every successful revision increments the run's revision number and writes immutable before/after snapshots, reason, actor, timestamp, and correlation identifier. The Manager decision stores both approved_revision_number and a hash of the exact revision snapshot.

- A revision after approval invalidates that approval and requires a new Manager decision.
- Processing is allowed only when the current revision number and snapshot hash equal the approved values.
- The Manager reviews the latest revision and its complete change history.
- The final run approval satisfies Manager approval for all corrections in that exact revision; it does not approve a later edit.
- A stale preview, prior approval, or client-supplied revision is never sufficient authorization.

### 6.3 Atomic posting contract

Approval must not itself mutate financial outputs. Posting must run in a database transaction that:

- locks and revalidates the request, target, and revision;
- verifies the Manager decision and maker/checker separation;
- writes one complete immutable adjustment group and any linked student-credit or allocation-transfer entries;
- updates or invalidates derived balance projections consistently;
- writes audit/outbox records with actor, decision, target, version, timestamp, and correlation ID;
- commits all financial effects together, or commits none.

Use a unique idempotency key derived from the approved request version/posting group. Replays must return the original result or fail safely, never create another adjustment. Do not invoke external gateways or send a refund as part of an adjustment posting transaction.

## 7. Evidence and audit

Evidence is mandatory before submission: one or more uploaded document references, a non-empty reference number, and a clear explanation. Bind evidence to the immutable request version and include uploader, upload time, private storage identifier, content type/size metadata, and a cryptographic content hash.

Evidence must not be stored at a publicly addressable path. Enforce server-side file validation, configured file-type and size limits, malware scanning where available, authorization on every view/download, and audit access. Exact accepted types, size limits, retention, and storage provider are operational settings to confirm before Phase 6; the absence of those settings must block submission rather than silently accept an unevidenced correction.

Audit evidence must preserve the requester and Manager as distinct users, effective roles, decision/rejection reason, approved request/revision identifier, original and proposed snapshots, evidence identifiers, posting group, and correlation/idempotency identifiers. Never copy sensitive document contents into general logs.

## 8. Roles and authorization

| Role | Allowed OR-03 action |
|---|---|
| Accounting Officer | Prepare and submit an evidenced correction request; revise an eligible Managed Billing Draft; view own request status. Cannot approve, post, edit posted records, or delete records. |
| Accounting Manager | Review evidence and snapshots; approve or reject another user's exact request/revision with a reason; view the resulting posted history and financial reports within existing scopes. Cannot self-approve or bypass evidence. |
| Accounting Admin | No OR-03 approval override. Existing Fee Setup/Fee Version authority remains separate. |
| MIS Admin | Technical administration only; no financial decision or approval by role alone. |
| Cashier | No OR-03 correction approval or posted-record mutation. Existing payment collection actions remain governed by their own permissions. |
| Student | Read only the authorized account balance, SOA, posted payment, and credit information. Cannot see internal evidence or decision data. |

Authorization must be enforced in API and service layers. UI visibility is supplementary only. Use existing permission naming where available; confirm exact permission grants and denials during implementation review. Do not introduce a broad edit permission.

## 9. One financial output contract

All financial consumers must call the same authoritative balance/eligibility service or consume projections built by it. They must not reimplement adjustment formulas independently.

| Consumer | Required output |
|---|---|
| Student Account Balance and SOA | Effective obligation, valid allocated payments, outstanding amount, available student credit, and clear separation of pending correction requests from posted amounts. |
| Cashier payable/search and payment validation | The same currently payable amount and eligible billing scope; reject stale or ineligible scopes. |
| Online checkout and settlement allocation | Validate against the same payable rules; allocate only eligible settled payments and route valid excess to student credit according to the approved credit contract. |
| Accounting reports and exports | Use the same posted-only definitions and filters as the visible report. Separate official collections from attempts, pending items, TEST, UNKNOWN, and failed activity. |
| Receipts and transaction history | Preserve original transaction/allocation records; show posted adjustments and credit events as linked, clearly labeled entries. |

Presentation rules:

- Pending, rejected, stale, and approved-but-unposted corrections do not change Outstanding, Available Student Credit, collections, or receivables.
- Display approved-but-unposted state as a workflow status, never as a completed correction.
- Show student credit separately from billing due; never render credit as a negative invoice or silently net it against a later charge.
- A posted correction displays the original amount, signed adjustment, resulting effective amount, decision, posting status, and traceable reference.
- Reconcile report totals to posted payment/allocation and adjustment/credit entries. Do not label the transaction/allocation history view as a general ledger unless a true ledger is implemented.

## 10. Logical data requirements (not DDL)

Phase 3 must verify the deployed database before any schema is finalized. The implementation will need equivalent durable records for:

- correction request and immutable request versions/snapshots;
- evidence metadata and private object identifiers;
- Manager decisions bound to an exact request or billing-run revision;
- immutable adjustment groups and debit/credit adjustment entries;
- allocation reversals/replacements or credit-transfer entries when required;
- student credit deposits, applications (only after separate authorization), and executed refunds;
- idempotency/posting status and transactional audit/outbox events.

Require restrictive foreign keys to source records, uniqueness for business/idempotency references, actor/time/reason fields, and append-only semantics for posted entries. Do not update or cascade-delete posted financial history. This is a logical contract only; it is not a migration or approved DDL.

## 11. Phase gates and current status

| Phase | Work | Status |
|---|---|---|
| 1 — Read-only code/schema-artifact audit | Map existing writers, allocations, balance consumers, reports, triggers, and gaps. | Code/schema artifact audit complete. Live DB inspection remains pending. |
| 2 — Technical specification | Define correction, credit, approval, posting, evidence, and output rules. | This specification is the Phase 2 artifact; review/alignment remains open. |
| 3 — Read-only database verification | Confirm actual schema, indexes, constraints, triggers, migration state, and reconciliation exceptions on the intended isolated/read-only DB. | Completed for the recovered local snapshot using a separate read-only recovery copy. XAMPP now runs normally from the restored local datadir; production was not accessed. See docs/or03-database-verification-phase3.md. |
| 4 — Calculation foundation | Resolve discount basis, exact-money contract, canonical balance service, and legacy reconciliation. | Pending Phase 3 findings and owner review. |
| 5 — Adjustment and credit posting engine | Implement immutable compensating adjustments, overpayment credit, idempotent atomic posting. | Not implemented. |
| 6 — Evidence and approval workflows | Enforce upload/reference/explanation, exact revision approval, Manager-only decision, and separate refund request controls. | Existing request/decision intent code exists on the review branch; mandatory evidence and exact-revision validation are not yet verified. |
| 7 — Consumer integration | Align SOA, student balance, cashier, online validation, reports, exports, receipts, and history to one calculation contract. | Not complete. |
| 8 — Isolated validation and release readiness | Run regression/reconciliation suites and gated HostForge preflight; owner review before release. | Not started. |

The current branch contains Draft revision and posted-correction request/Manager-decision code, but its approval intent is marked AwaitingLedgerIntegration and does not post a financial adjustment. The branch's migrations and regression tests have not been executed in an isolated environment. Do not describe those intents as posted corrections or use them to change student balances.

## 12. Phase 3 and implementation acceptance gates

Before Phase 4, Phase 3 must verify the actual schema and installed trigger definitions, especially the allocation-to-billing-item behavior, migration history, discount-bearing records, overpayments, partial allocations, and header/item discrepancies. Record counts and findings without exposing student PII. No repair or migration is part of this read-only audit.

Before any financial posting is enabled, demonstrate that:

1. Every financial consumer returns identical outstanding and credit values for the same account scope.
2. Pending and approved-but-unposted requests have zero effect on official balances and collections.
3. Manager approval is bound to the exact immutable request or draft revision; any subsequent edit invalidates approval.
4. No maker self-approves, no Accounting Admin/MIS override exists, and unavailable Manager means wait.
5. Evidence document, reference number, and explanation are all mandatory and tied to the approved version.
6. Fee corrections preserve originals and produce linked compensating entries.
7. Excess allocation is transferred once to student credit; the billing item does not go negative and credit is not double-counted.
8. Refund request and execution remain separate from adjustment approval; credit is reduced only by a posted refund.
9. All monetary values are exact to the supported currency precision and discount is applied exactly once.
10. Retries, duplicate approvals, stale target values, concurrent requests, and partial transaction failures cannot create duplicate or partial postings.
11. Reconciliation reports identify all differences between source payments, allocations, obligations, credits, and derived displays.
12. Isolated database migrations and regression suites pass before a separate owner-reviewed release decision.

## 13. Decisions still required before implementation details are frozen

The following operational choices are not settled by the approved OR-03 policy and must be recorded before the relevant phase:

- whether and how a student may apply credit to a later bill (automatic application is prohibited until approved);
- which exact file types, size limits, retention period, malware-scanning control, and private storage provider apply to evidence;
- exact refund request maker/executor, tender-specific handling, and external gateway behavior;
- how legacy discounts and existing inconsistent billing snapshots are normalized;
- deployed currency and schema precision if they differ from the current two-decimal centavo model;
- the exact posting/error-recovery and credit expiry rules, if any.

No implementation may invent these decisions silently.