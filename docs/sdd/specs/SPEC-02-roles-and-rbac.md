# SPEC-02 — Roles, Permissions, and Separation of Duties

| Field | Value |
|---|---|
| Spec ID | SPEC-02 |
| Status | **APPROVED by the owner, 2026-11-19 (revision 3).** R-1 and R-3 to R-7 are decided. R-2 is decided as a design (option B) and waits only for Accounting to confirm that enough Accounting Officers are on duty (see §7.2). Owner approval of this spec is a project-owner decision; it does not change G0 or P1 |
| Owning service | Identity & Access (SPEC-00 §7, service 1) |
| Revision | 4 — 2026-11-19 |
| Task | SDD-T02 (documentation only; no code, grant, schema, or database changed) |
| Governance | G0: NO-GO, P1: UNAUTHORIZED. Unchanged |
| Closes, once approved | Roadmap items **G0-01** (RBAC policy), **G0-02** (Super Admin), **G0-03** (object and shift scopes), **G0-04** (maker-checker); SPEC-00 open issue **AP-1** |
| Sources read | `includes/authentication.php` (`paymentRolePermissionBundles`, `paymentPermissionDecision`, `paymentCapabilityImplemented`), `modules/payment/includes/PaymentPersonnelService.php`, `api/mis_admin/payment-users.php`, cashier history and export APIs, `pages/accounting_admin/*.php` — all on `rebuild/future-payment-system` @ `c8168cb`. Docs: `PERMISSION_CATALOG.md`, `RBAC_APPROVAL_CHECKLIST.md` (RBAC-01–RBAC-17), `SUPERADMIN_ACCESS_POLICY_DRAFT.md`, `RBAC_MATRIX_DRAFT.md`, J5 D.10 and OR-11, FS-08, SPEC-00 rev 4 |

---

## 1. Purpose and scope

SPEC-02 says **who may do what** in the PMS, and which actions must never sit with the same person.

**In scope:** the four staff roles, the permission model, the role-by-capability matrix, record-level scopes, separation-of-duties rules, Super Admin, and what the server must check on every request.

**Out of scope:**
- How staff sign in, MFA, passkeys, and sessions → SPEC-80.
- How the Student Portal and other systems prove who they are (delegated student identity, service tokens) → SPEC-80 and SPEC-90.
- The detailed permissions of features not yet specified. Each later spec adds its rows here, in the same change.

## 2. Principles

| ID | Rule | Status | Source |
|---|---|---|---|
| RB-1 | Authorization is checked **on the server for every request**. Hiding or disabling a button is never enough | APPROVED | Project instructions §6; J5 D.10 |
| RB-2 | **Least privilege:** a role gets only what its job needs. Admin rights never imply financial rights | APPROVED | Project instructions §7 |
| RB-3 | **Fail closed:** if the permission store or the role cannot be read, access is denied | APPROVED; ACTUAL | Project instructions §6; `paymentEffectivePermission()` returns false on any error |
| RB-4 | A permission the code does not implement is **always denied**, whatever the grants say | ACTUAL | `paymentCapabilityImplemented()` |
| RB-5 | Accounting Admin has **no approval role**. It creates and configures, and views financial dashboards | APPROVED 2026-11-19 | SPEC-00 rev 3 |
| RB-6 | MIS Admin has **no financial authority**: no fee, billing, collection, posting, or approval rights | APPROVED; ACTUAL | Project instructions §7; MIS bundle |
| RB-7 | Every denied attempt on a state-changing action is **audited** | APPROVED | J5 D.9 category E |

## 3. Roles

| Role key | Role | One-line purpose (from SPEC-00 §4) |
|---|---|---|
| `mis_admin` | MIS Admin | Technical administration: staff accounts, roles and permissions, security monitoring, PayMongo and OCR settings |
| `accounting_admin` | Accounting Admin | Creation and configuration (terms, fee setup and activation, school-item price list), financial dashboards and reports, and **read-only** payment history and official-receipt transactions (`ledger.view`). **No approvals.** Does not issue or reprint receipts (Cashier) |
| `accounting_officer` | Accounting Officer | Operations: billing, SOA, payment concerns, reconciliation, adjustments |
| `cashier` | Cashier | Walk-in collection, official receipts, school item sales |
| `student` | Student | **Not a PMS role.** Reaches the PMS only through the external Student Portal, for their own records (SPEC-00 O-1) |

One person has exactly one PMS role. **Super Admin** is covered in §8.

## 4. How authorization works today (ACTUAL)

Verified in `includes/authentication.php` on `c8168cb`. A request is allowed only if **all four** checks pass:

```mermaid
flowchart LR
    R["Request for permission P<br/>by a user with role X"] --> A{"P implemented?<br/>paymentCapabilityImplemented"}
    A -- no --> D["DENY"]
    A -- yes --> B{"P inside role X's bundle?<br/>(the ceiling)"}
    B -- no --> D
    B -- yes --> C{"Core role_permissions row<br/>for X and P?"}
    C -- "row, granted = 0" --> D
    C -- "row, granted = 1" --> OK["ALLOW"]
    C -- "no row" --> E{"P on the<br/>explicit-grant list?"}
    E -- yes --> D
    E -- no --> OK
```

1. **Implemented check.** Six permissions are declared not implemented and always deny: `ar.view`, `ar.manage`, `payment.verify`, `billing.bulk.resume`, `payment.reconciliation.process`, `payment.reconciliation.exception.approve`.
2. **Role ceiling.** Each role has a hard-coded bundle. A database grant can never go above it.
3. **Database grant.** A row in Core's `role_permissions` can revoke (`granted = 0`) or confirm (`granted = 1`) a bundle permission.
4. **Explicit-grant list.** These need a `granted = 1` row; the bundle alone is not enough: reconciliation view, process, import, and exception approval; concern evidence review, decision, and verify; `ledger.export`; `fee.activate`; `academic_term.manage`; `report.export`.

**Where the data lives (ACTUAL):** roles and grants are in the Core database today (`users.role_key`, `role_permissions`). Moving them into the Identity & Access service is SPEC-80 work (boundary violation V-06).

## 5. Permission matrix

**Legend:**
- ✔ allowed today (ACTUAL)
- ✔ᴱ allowed only with an explicit grant row
- ✘ not in the role's bundle
- ⊘ in the bundle but not implemented, so always denied
- **TARGET** = what this spec proposes; blank means "same as today"

### 5.1 Configuration (Fee Catalogue & Policy)

| Capability | Permission | MIS | Acct Admin | Acct Officer | Cashier | TARGET / note |
|---|---|---|---|---|---|---|
| View fee setup | `fee.view` | ✘ | ✔ | ✘ | ✘ | Officer sees fees only inside Billing (FS-08, ISS-25) |
| Manage fee catalogue and Draft versions | `fee.manage` | ✘ | ✔ | ✘ | ✘ | |
| Activate fee versions | `fee.activate` | ✘ | ✔ᴱ | ✘ | ✘ | Configuration, not an approval (RB-5) |
| Create, open, close, archive AY and terms | `academic_term.manage` | ✘ | ✔ᴱ | ✘ | ✘ | J5.41, J5.24, J5.28 |
| Payment fee policy | `fee.manage` (page gate) | ✘ | ✔ | ✘ | ✘ | SPEC-12 may give it its own permission |
| School-item price list: view, manage, activate | `school_sales.catalog.view/manage/activate` | ✘ | ✔ | ✘ | ✘ | SPEC-00 rev 2 |

### 5.2 Billing and receivables (Billing & Assessment)

| Capability | Permission | MIS | Acct Admin | Acct Officer | Cashier | TARGET / note |
|---|---|---|---|---|---|---|
| View a student's billing | `billing.individual.review` | ✘ | ✔ | ✔ | ✔ | Cashier needs it to collect |
| Process individual billing | `billing.individual.process` | ✘ | ✘ | ✔ | ✘ | |
| Bulk billing: create, preview, process, retry, view | `billing.bulk.*` | ✘ | view only | ✔ | ✘ | |
| Bulk billing resume | `billing.bulk.resume` | ✘ | ✘ | ⊘ | ✘ | **Kept, not retired** (R-7, 2026-11-19). Bulk billing is planned in SPEC-20, which decides whether resume is needed |
| "Approve" bulk billing | `billing.bulk.approve` | ✘ | ✔ | ✘ | ✘ | **TARGET: retire.** Today it only gates the Accounting Admin dashboard (`pages/accounting_admin/dashboard.php:15`); no approval action uses it. The dashboard moves to `report.view` (R-4) |
| Accounts receivable view | `ar.view` | ✘ | ⊘ | ⊘ | ✘ | **TARGET: implement** (R-7, APPROVED 2026-11-19) for Admin, Officer, and Cashier, as OR-11 requires. Built with SPEC-20 |
| Accounts receivable manage | `ar.manage` | ✘ | ⊘ | ✘ | ✘ | **TARGET: retire from Admin** (RB-5). Balance changes go through adjustments (SPEC-21) |
| Discounts and scholarships | `payment.discount` | ✘ | ✘ | Core grant row exists | ✘ | Depends on scope decision C-4 / U-1. Revoked on local `pms_core_db` (Q1-b) |

### 5.3 Collection and posting (Collections & Cashier, Payment & Ledger)

| Capability | Permission | MIS | Acct Admin | Acct Officer | Cashier | TARGET / note |
|---|---|---|---|---|---|---|
| Walk-in collection and OR | `payment.collection` | ✘ | ✘ | ✘ | ✔ | **Cashier only** (R-5, APPROVED 2026-11-19). The Officer does operational work only: billing, payment-concern review, AUB reconciliation. J5 OR-11 is revised to match (§13 follow-up) |
| School item sales | `payment.school_sales` | ✘ | ✘ | ✘ | ✔ | |
| Own collection history and dashboard | `payment.walkin_history`, `payment.cashier_dashboard` | ✘ | ✘ | ✘ | ✔ | Limited to own `cashier_id` (§6) |
| "Verify payment" | `payment.verify` | ✘ | ⊘ | ✘ | ✘ | **TARGET: retire from Admin** (RB-5) |
| Ledger view | `ledger.view` | ✘ | ✔ | ✔ | ✘ | |
| Ledger export | `ledger.export` | ✘ | ✔ᴱ | ✔ᴱ | ✘ | Exports are sensitive: explicit grant kept |

### 5.4 Concerns and reconciliation (Evidence & OCR)

| Capability | Permission | MIS | Acct Admin | Acct Officer | Cashier | TARGET / note |
|---|---|---|---|---|---|---|
| View payment concerns | `payment.concern.view` | ✘ | ✘ | ✔ | ✘ | |
| Review evidence, decide, verify | `payment.concern.evidence.review/decision/verify` | ✘ | ✘ | ✔ᴱ | ✘ | The student submits and the Officer verifies: two different people by design |
| Reconciliation view, import | `payment.reconciliation.view/import` | ✘ | ✘ | ✔ᴱ | ✘ | |
| Reconciliation process | `payment.reconciliation.process` | ✘ | ✘ | ⊘ | ✘ | **Kept, not retired** (R-7, 2026-11-19). AUB reconciliation is planned in SPEC-42, which decides what "process" means |
| Reconciliation exception approval | `payment.reconciliation.exception.approve` | ✘ | ⊘ | ✘ | ✘ | **TARGET: retire from Admin** (RB-5). Who handles exceptions is part of R-2 |

### 5.5 Reports

| Capability | Permission | MIS | Acct Admin | Acct Officer | Cashier | TARGET / note |
|---|---|---|---|---|---|---|
| View reports and dashboards | `report.view` | ✘ | ✔ | ✔ | ✘ | Admin dashboard gated by this alone (R-4) |
| Export reports | `report.export` | ✘ | ✔ᴱ | ✘ | ✘ | |

### 5.6 Technical administration (Identity & Access, Gateway, Evidence settings)

| Capability | Permission | MIS | Acct Admin | Acct Officer | Cashier | TARGET / note |
|---|---|---|---|---|---|---|
| MIS overview, security monitoring | `payment.mis_overview`, `payment.security.view` | ✔ | ✘ | ✘ | ✘ | |
| Manage role permissions | `payment.permissions.manage` | ✔ | ✘ | ✘ | ✘ | Bounded by the bundles (§4 check 2) |
| Staff accounts: view, create, update, activate, deactivate, unlock, reset password | `payment_users.*` | ✔ | ✘ | ✘ | ✘ | See SoD-6 |
| Assign roles | `payment_users.role.assign` | ✔ | ✘ | ✘ | ✘ | See SoD-6 |
| PayMongo and OCR settings | `integration.paymongo.manage`, `integration.ocr.manage` | ✔ | ✘ | ✘ | ✘ | Live-key changes stay behind G0 (Project instructions §10) |

**Summary of approved changes (APPROVED 2026-11-19; no code change in this task, each is a separate build task):**
1. Retire four approval-type permissions from the Accounting Admin bundle: `billing.bulk.approve`, `payment.verify`, `ar.manage`, `payment.reconciliation.exception.approve`. Three of them are already dead (⊘), so only the dashboard gate changes.
2. Gate the Accounting Admin dashboard by `report.view` only (RBAC-02).
3. Implement `ar.view` (R-7). Keep `billing.bulk.resume` and `payment.reconciliation.process` until SPEC-20 and SPEC-42 plan bulk billing and AUB reconciliation (R-7).

## 6. Record-level scopes (G0-03)

| ID | Scope rule | Status | Evidence |
|---|---|---|---|
| SC-1 | A cashier sees and exports **only their own** collections and sales | ACTUAL | `api/cashier-dashboard-data.php:12`, `api/export-cashier-history.php:12`, `api/export-history.php:42` filter by `getCurrentUserId()` |
| SC-2 | **Shifts.** The Project scope mentions "cashier shifts", but **no shift exists in code**: no shift table, no open or close, no cash count | ACTUAL gap | No `shift` model in `modules/payment` |
| SC-3 | A student sees only their own records, through a delegated identity issued for the Student Portal. A student ID typed by a client is never trusted | APPROVED rule; TARGET implementation | Project instructions §5; SPEC-80, SPEC-90 |
| SC-4 | Accounting Admin and Officer see all students' records within their permissions. No per-program or per-department split | PROPOSED (matches today) | No row filter in Accounting pages |
| SC-5 | Accounting Officer sees term name and status only inside Billing screens | APPROVED | J5 ISS-25; FS-08 |

**R-3 (APPROVED 2026-11-19): no cashier shifts for now.** The scope stays at "own transactions" (SC-1). Shifts are discussed again when SPEC-31 (Cashier) is written, to avoid over-engineering now.

## 7. Separation of duties

### 7.1 Rules that already hold

| ID | Rule | Status | How it holds today |
|---|---|---|---|
| SoD-1 | Whoever sets prices (Accounting Admin) does not collect money (Cashier) or bill students (Officer) | APPROVED; ACTUAL | Bundles have no overlap: Admin has no `payment.collection` or `billing.*.process` |
| SoD-2 | MIS Admin, who manages accounts, has no financial permission | APPROVED; ACTUAL | MIS bundle |
| SoD-3 | A cashier cannot change a price or a fee | ACTUAL | Cashier bundle |
| SoD-4 | The student who submits a payment concern is never the one who verifies it | ACTUAL by design | Concern decision is Officer-only |

### 7.2 Gaps that need a decision

**SoD-5 — Who checks corrections (AP-1, G0-04).** Accounting Admin no longer approves anything (RB-5). So for the risky actions below, the question is whether a second person must confirm, and who.

| Action | Done by (TARGET) | Risk if one person does it alone |
|---|---|---|
| Reverse a posted payment | Accounting Officer | A real payment can be undone without anyone noticing |
| Billing adjustment (change what a student owes) | Accounting Officer | A balance can be lowered without a trace in daily work |
| Refund of student credit | Accounting Officer | Money leaves the school |
| Post-closure correction | Accounting Officer | A closed term's figures change |
| Bulk billing run | Accounting Officer | Wrong fees for many students at once |

Options (decision **R-2**):
- **A — One person, with strong controls.** The Officer does the action alone, with a mandatory reason. It is audited, and it appears on a "corrections" report that the Accounting Admin's dashboard shows. Simplest. Detects errors after the fact; does not prevent them.
- **B — Two Accounting Officers for money-out and money-undo only.** Reversals of posted payments and refunds need a **second, different Accounting Officer** to confirm. Adjustments, post-closure corrections, and bulk runs follow option A. Needs at least two Officer accounts.
- **C — Two people for everything in the table.** Strongest. Slows daily work and needs at least two Officers on duty.

**R-2 (APPROVED as a design, 2026-11-19): option B.** Reversals of posted payments and refunds need a **second, different Accounting Officer** to confirm. Adjustments, post-closure corrections, and bulk billing runs follow option A (one Officer, mandatory reason, audited, visible on the Accounting Admin dashboard). The checker is another Officer, never the Accounting Admin (RB-5). **Open condition:** the owner expects several accounting personnel, which the proposed role split supports, but the actual number of Accounting Officers on duty is not confirmed. Accounting confirms it before SPEC-21 or SPEC-30 is built. If only one Officer is ever on duty, the owner decides again; the system must not let the same person both prepare and confirm.

**SoD-6 — MIS Admin can create financial accounts.** MIS Admin creates accounts and assigns the Accounting Admin, Officer, and Cashier roles (`PaymentPersonnelService::MANAGED_ROLES`). So one MIS Admin could create a cashier account they control. **R-6 (APPROVED 2026-11-19).** Controls, none of which need an approval step:
1. Creating or changing a financial-role account is audited and shown to the Accounting Admin in a read-only **"Staff Account Changes" card** (UI rules in §7.3). It lists only accounts with an Accounting Admin, Accounting Officer, or Cashier role, and only these events: account created, role changed, account reactivated, password reset by MIS. The Accounting Admin **does not approve anything here**; the card exists so that someone outside MIS sees who can touch money (oversight, which fits the Admin's dashboard role). If something looks wrong, the Accounting Admin raises it outside the system.
2. An MIS Admin can never hold or assign themselves a financial role. To be **verified** in SPEC-80: whether the code already blocks this for the MIS Admin's own account.
3. New financial accounts must enroll MFA at first sign-in (SPEC-80).

### 7.3 UI rules for the "Staff Account Changes" card (R-6 control 1)

Owner rule (2026-11-19): **no banners or inline alerts.** This is a normal dashboard card, never a banner.

| Item | Rule |
|---|---|
| Page | Accounting Admin dashboard, `pages/accounting_admin/dashboard.php` (ACTUAL page: "Accounting Financial Overview") |
| Position | A **new full-width row at the very bottom** of the dashboard content, below the existing bottom grid ("Recent Verified Collections" and "Data Sources & Freshness"). It is the last card on the page |
| Why there | It is oversight information, less urgent than the collection figures, so it goes after them. The right-hand column is too narrow for five columns, so it gets its own full-width row |
| Component | The existing dashboard card: `section.accounting-panel` with `.accounting-panel__heading` (title + one-line description), and a table styled like "Recent Verified Collections" (`.accounting-recent` table rules: uppercase muted headers, `table align-middle`). No new colours; theme palette only |
| Title and description | "Staff Account Changes"; "Financial-role accounts created or changed by MIS Admin. Read-only." |
| Columns | When · Account · Role · Change · Done by (MIS Admin) |
| Change values | Account created · Role changed (old → new) · Account reactivated · Password reset |
| Rows | Changes in the dashboard's selected period, newest first, at most 10 |
| Empty state | One muted line inside the card: "No staff account changes in this period." Not an alert |
| Load error | Uses the page's pop-up error dialog (owner rule), not an inline alert |
| Actions | None. No approve, undo, or edit button. Read-only |
| Responsive | Below 768px the table scrolls horizontally inside the card (`.table-responsive`), like the other dashboard tables |
| Data | Read from the audit events of Identity & Access (SPEC-80, SPEC-70); the Accounting Admin needs `report.view` only |
| Mockup | Figma frame to be made before the build task (owner preference: Figma is the UI reference) |

**Finding (ACTUAL, same page):** the dashboard already shows two banners, which the no-banner rule forbids: `div.alert.alert-warning` for `$dashboardError` (line 78) and the `#accountingWarnings` container (line 99). Both should become pop-up dialogs. This is recorded for SPEC-60 (Reporting and Dashboards); it is not fixed here.

## 8. Super Admin (G0-02)

| Item | Content |
|---|---|
| ACTUAL | `paymentRolePermissionBundles()` defines only the four PMS roles. Core `superadmin` and `sms_admin` get **no** PMS permission. `tests/payment-accounting-role-matrix-regression.php` asserts this for `superadmin`, `finance`, and `payment_admin` (lines 43 and 56). `sms_admin` has no test yet; adding one is part of AC-02.06 |
| Decision (R-1, APPROVED 2026-11-19) | **Super Admin is out of PMS scope.** In Core, the super admin only creates admin users; it is not a PMS user. Core `superadmin`, `sms_admin`, generic `admin`, and the legacy `finance` and `payment_admin` roles get no PMS permission, financial or technical. **No break-glass role.** Outages of the permission store deny access; there is no fallback by role name |
| Why | The roadmap says "Super Admin is out", and the code already behaves that way. This only writes it down |

## 9. Service and student identities (pointer)

Service-to-service calls (for example, Gateway → Ledger `postPayment`) and Student Portal calls will use **scoped tokens, not staff roles**. A service token carries only the operations that service needs. A student token carries only that student's identity. Both are specified in SPEC-80 and SPEC-90; the S0-7 branch (`security/s0-7-service-identity`) is input to that work. Neither may ever map to a staff role.

## 10. What the server must do on every state-changing request

1. Authenticate the user (SPEC-80).
2. Resolve the permission through the four checks in §4.
3. Apply the record scope (§6).
4. Check CSRF on browser requests.
5. Check the business state, for example term status (J5 D.10 list).
6. Commit, or reject with HTTP 403 and a generic message plus a reference ID. Never show raw errors (D-1c).
7. Audit both the allowed action and the denied attempt (RB-7).

## 11. Acceptance criteria

These become tests: one allowed case and at least one denied case per row of §5, run against the API, not the UI.

| ID | Given / When / Then |
|---|---|
| AC-02.01 | **Given** any permission in §5, **when** a role marked ✘ calls the API directly, **then** the response is 403 and an audit event is written |
| AC-02.02 | **Given** a permission marked ⊘, **when** any role calls it, even with a `granted = 1` row, **then** it is denied |
| AC-02.03 | **Given** a permission marked ✔ᴱ, **when** no `granted = 1` row exists, **then** it is denied; **when** the row exists, **then** it is allowed |
| AC-02.04 | **Given** a `granted = 0` row for a bundle permission, **then** that permission is denied |
| AC-02.05 | **Given** the permission store is unreachable, **when** any protected route is called, **then** access is denied (fail closed) |
| AC-02.06 | **Given** a Core `superadmin` or `sms_admin` user, **when** they call any PMS route, **then** access is denied |
| AC-02.07 | **Given** cashier A, **when** they request history or exports, **then** no row belonging to cashier B is returned |
| AC-02.08 | **Given** an Accounting Admin, **when** they call any approval, collection, posting, or reversal endpoint, **then** it is denied (RB-5) |
| AC-02.09 | **Given** an MIS Admin, **when** they call any fee, billing, collection, posting, or report-export endpoint, **then** it is denied (RB-6) |
| AC-02.10 | **Given** an Accounting Officer, **when** they open Fee Setup or Term Management screens or APIs, **then** access is denied (FS-08) |
| AC-02.11 | *(R-2 = B)* **Given** a reversal or refund prepared by Officer X, **when** Officer X tries to confirm it, **then** it is refused; **when** Officer Y confirms it, **then** it is posted |
| AC-02.12 | *(R-6)* **Given** an MIS Admin, **when** they try to assign a financial role to their own account, **then** it is refused |

## 12. Use-case diagram (DG-04)

`diagrams/DG-04-use-cases.drawio`, with a preview in `diagrams/DG-04-use-cases-preview.png`. It shows the main use cases per role inside the PMS boundary. It follows the TARGET column of §5 as decided on 2026-11-19. Reversals and refunds (R-2) are added to it when SPEC-21 and SPEC-30 are written.

## 13. Decisions needed

| ID | Question | Recommendation (PROPOSED) | Closes |
|---|---|---|---|
| R-1 | Super Admin: no PMS role, no break-glass role | **APPROVED 2026-11-19: yes.** Super Admin only creates admin users in Core and is out of PMS scope | G0-02 |
| R-2 | Who checks reversals, refunds, adjustments, post-closure corrections, bulk runs? | **APPROVED as a design 2026-11-19: option B** (§7.2). Open condition: Accounting confirms the number of Accounting Officers on duty | G0-04, AP-1 |
| R-3 | Cashier shifts now? | **APPROVED 2026-11-19: not now.** Keep "own transactions"; revisit in SPEC-31 | G0-03 |
| R-4 | Retire the four Admin approval-type permissions; dashboard on `report.view` only | **APPROVED 2026-11-19: yes, remove them** | RBAC-02, RBAC-03 |
| R-5 | Does the Accounting Officer collect money? | **APPROVED 2026-11-19: no. Cashier only.** The Officer does operational work: billing, payment-concern review, AUB reconciliation. **Follow-up:** revise J5 OR-11 ("collect payment against historical billing": remove accounting_officer) in the J5 register | J5 OR-11 vs ACTUAL |
| R-6 | Controls on MIS Admin creating financial accounts | **APPROVED 2026-11-19: controls 1–3** (§7.2 SoD-6) | SoD gap |
| R-7 | `ar.view`, `billing.bulk.resume`, `payment.reconciliation.process` | **APPROVED 2026-11-19:** implement `ar.view`. Keep the other two until SPEC-20 (bulk billing) and SPEC-42 (AUB reconciliation) are planned | RBAC-04 |
| G0-01 | Approve §5 (matrix) and §6 (scopes) as the RBAC policy | **APPROVED by the project owner 2026-11-19** with R-1 to R-7. Accounting confirmation of R-2 staffing still open | G0-01 |

## 14. Traceability

| Item | Link |
|---|---|
| Parent | SPEC-00 rev 4 (§4 actors; open issues AP-1, G0-02, PI-7) |
| Decisions used | Project instructions §5–§7; SPEC-00 rev 3 (Accounting Admin: no approvals); J5 D.9, D.10, OR-11, ISS-25; FS-08 |
| Roadmap and checklist | G0-01 to G0-04; RBAC-01 to RBAC-17 (`RBAC_APPROVAL_CHECKLIST.md`) |
| Code (ACTUAL) | `includes/authentication.php`; `modules/payment/includes/PaymentPersonnelService.php`; `modules/payment/api/mis_admin/payment-users.php`; `modules/payment/api/cashier-dashboard-data.php`; `modules/payment/api/export-cashier-history.php`; `modules/payment/api/export-history.php`; `modules/payment/pages/accounting_admin/dashboard.php` |
| Tests | NOT TESTED (documentation). AC-02.01 to AC-02.12 become the RBAC test suite (RBAC-16) |
| Diagram | DG-04 |

## 15. Revision history

| Revision | Date | Change |
|---|---|---|
| 4 | 2026-11-19 | Owner UI rule for R-6: "Staff Account Changes" is a card at the bottom of the Accounting Admin dashboard, never a banner (§7.3). Finding: two existing banners on that dashboard |
| 3 | 2026-11-19 | **Owner decisions R-1 to R-7 recorded; spec approved.** Accounting Admin purpose adds read-only payment history and official-receipt transactions. Follow-up: revise J5 OR-11 (Officer collection) |
| 2 | 2026-11-19 | Owner accepted the document. Decisions R-1 to R-7 pending |
| 1 | 2026-11-19 | First draft (SDD-T02) |
