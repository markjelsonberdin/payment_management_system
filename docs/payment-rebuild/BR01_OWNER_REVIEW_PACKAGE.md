# BR-01 Owner Review Package — RBAC & Security

**Purpose:** owner decision package for G0 blockers G0-01 through G0-04. This is a proposal for review, not an approved authorization policy. **BR-01 remains OPEN; G0 NO-GO; Phase 1 NOT AUTHORIZED.**

## Reused evidence

The source review is already documented in `RBAC_PERMISSION_ANALYSIS.md`, `00-baseline/VERIFIED_PERMISSION_MATRIX.csv` (55 source-derived assignments), `RBAC_APPROVAL_CHECKLIST.md`, and `SUPERADMIN_ACCESS_POLICY_DRAFT.md`. This package does not repeat that source scan. It separates current source behavior from proposed policy and owner decisions in `RBAC_APPROVAL_DECISION_REGISTER.csv`.

Important distinction: source role bundles are permission ceilings, not deployed effective grants. No live/deployed Core permission rows were inspected. The 231 role-matrix and 24 enforcement check counts are local test results, not owner approval or deployed grant verification.

## Proposed policy for approval

| Principal | Intended boundary for review | Explicit exclusions / conditions |
|---|---|---|
| MIS Admin | Payment technical configuration, staff administration, security monitoring, and approved provider integration management | No financial reporting by default; no fee policy, billing approval, payment posting, refund, or reconciliation privileges |
| Accounting Admin | Financial policy/configuration, accounting reports, and specifically assigned approval authority | Read-only dashboard uses `report.view`; `billing.bulk.approve` should guard only a real approval action. Must not grant payment collection or bulk processing merely by dashboard access. |
| Accounting Officer | Operational billing, payment concern review, ledger/reporting, and reconciliation tasks expressly assigned by approved matrix | No MIS technical administration; no self-approval of high-risk work; exception actions remain denied unless implemented and explicitly approved |
| Cashier | Cash collection, receipt, and limited walk-in history/shift operations | Restrict to assigned active shift/desk and authorized student/transaction objects; no fee configuration, bulk approval, refund, or reconciliation by default |
| Core superadmin / technical superuser | Bounded technical access needed to administer authentication/security infrastructure | No automatic Payment financial privileges. Any break-glass path must be explicit, time-bounded, independently approved/reviewed, and audited. |

These role descriptions are proposed boundaries. Do not treat them as changes to the existing source matrix until MIS/Core Identity, Accounting, and Security sign them.

## Dashboard permission question

Source behavior requires `report.view` **and** `billing.bulk.approve` on the Accounting Admin dashboard. Source review describes that dashboard as read-only and did not locate a distinct approval action on that page. This couples broad approval capability to analytics access without a demonstrated need.

**Proposal:** make read-only dashboard authorization depend on `report.view` only. Keep `billing.bulk.approve` on a specific server-side approval route/action, with object/term scope and maker-checker enforcement. This is a policy recommendation only; no code changed.

**Decision required:** Accounting owner confirms whether there is an approval action intentionally embedded in the dashboard. If yes, provide its exact route/action, records affected, state transition, scope, audit event, and reason dashboard access requires it. MIS/Core Identity and Security approve the revised split. Effective grants must still be verified separately.

## Required security boundaries

1. **Fail closed:** Core permission lookup failure, explicit revocation, unknown permission, and unavailable capability deny access. No outage fallback to a broader role.
2. **Object scope:** Every route resolves and authorizes the actual student, billing, payment, concern, receipt, sale, or reconciliation object. Student self-service remains tied to Payment `student_id` via approved identity linkage; IDs are not interchangeable.
3. **Cashier shift scope:** Cashier reads and writes should be limited to the assigned active shift/desk and authorized objects. Shift handover/close/reopen and supervisor access require explicit separate policy and audited permissions.
4. **Maker-checker:** Prohibit self-approval for high-impact billing, discounts, refunds/reversals, reconciliation exceptions, and catalog activation where applicable. Identify maker, checker, final approver, and exception authority per action.
5. **Denied access:** Return the existing safe denial behavior, audit high-risk denied attempts without secrets or unnecessary personal data, and avoid leaking whether another student's/payment object exists.
6. **Least privilege:** Role ceiling plus deployed explicit grant/revoke behavior must be signed and reconciled; unavailable capabilities stay disabled.

## Specific sign-off questions

### MIS / Core Identity
- Do you approve the source permission evaluation semantics for the standalone Payment auth boundary: ceiling, explicit revoke, deny on lookup failure, unavailable capability deny?
- What is the authoritative deployed effective-grant source and who can provide an environment/date-stamped sanitized export?
- Do you approve the technical-only Core superadmin boundary and distinct service-auth/session identities?
- Which Core/Registrar identity and permission APIs are authoritative during transition?

### Accounting
- Should Accounting Admin dashboard access require only `report.view`? Is any approval action present on the dashboard? Identify exact action and object scope if yes.
- What operations require maker-checker and final approval? Who may perform each role, and what are exception/threshold rules?
- What AY/semester, student/cohort, desk, shift, and record scopes apply to Admin, Officer, and Cashier?
- What access is permitted after cashier shift close, during handover, or for receipt reprint/correction?

### Security
- Do you approve the bounded superadmin and break-glass policy, including authorization, expiry, audit, and independent review?
- Do you approve deny behavior during permission-source outage and the safe response/audit requirements?
- What additional monitoring is mandatory for role changes, denied attempts, and break-glass actions?

## Approval record

No approval evidence was supplied with this work item. Signer names, dates, decisions, and evidence references remain blank/PENDING in the decision register. Owners should return a signed decision or a versioned policy artifact; verbal/assumed approval is not recorded.

| Owner | Decision | Evidence/version | Date |
|---|---|---|---|
| MIS / Core Identity | PENDING |  |  |
| Accounting | PENDING |  |  |
| Security | PENDING |  |  |

BR-01 is resolved only after these approvals, effective-grant evidence, and required scope definitions are attached and independently verified. G0 remains NO-GO until all other blockers also close.
