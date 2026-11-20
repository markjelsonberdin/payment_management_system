# SPEC-00 — System Overview

| Field | Value |
|---|---|
| Spec ID | SPEC-00 |
| Status | **APPROVED** by the project owner, 2026-11-19 (revision 4; revision 5 aligns it with SPEC-02 and changes no rule). Open issues in §13 stay open and are resolved in the specs that own them |
| Owning service | None. This spec covers the whole system |
| Revision | 5 — 2026-11-19 |
| Task | SDD-T01 (documentation only; no code, schema, branch, or database changed) |
| Governance | G0: NO-GO, P1: UNAUTHORIZED. Unchanged |
| Plan | `SDD-00_Spec_Driven_Development_Plan.md`, revision 2 |
| Sources read | Rebuild line `rebuild/future-payment-system` @ `c8168cb`; BPA branch `claude/adoring-shannon-5re0km` @ `3404bd6` (`docs/bpa/README.md`); architecture branch `arch/logical-system-architecture` @ `32dd88a` (`LOGICAL_SYSTEM_ARCHITECTURE.md`); `05-architecture/SERVICE_INVENTORY.md`; `01-decisions/ADR-001_MICROSERVICES_FIRST_HYBRID.md`; J5 Master Register Rev 6; FS-01–FS-09; Project instructions |

> **How to read this spec.** SPEC-00 creates **no new business rule**. Every rule it mentions points to the place where that rule is owned (a J5 or FS decision, a BPA requirement, an ADR, or the Project instructions). If SPEC-00 and its source ever disagree, the source wins and SPEC-00 is corrected.

---

## 1. Purpose

SPEC-00 is the shared starting point for every other spec. It fixes:
- what the system is for, and what it is not for;
- who uses it, and which outside systems it talks to;
- which capability belongs to which future service, and which spec will describe it;
- the words every other spec uses (glossary).

## 2. What the system is

The **SMS2 Payment Management System (PMS)** handles the money side of a student's stay at Bestlink College of the Philippines:
- It **configures** fees per academic term, and the price list of school items sold at the cashier (books, uniforms and their sizes, and similar items).
- It **bills** each student when they reach the Payment step of enrollment.
- It **collects** payments at the cashier, online through PayMongo QR Ph, and through verified bank-transfer evidence.
- It **posts and allocates** each payment exactly once.
- It **issues** official receipts.
- It **reconciles** the money with bank statements.
- It **reports** collections and balances to Accounting.

It does all this with an audit trail. Its financial records are owned by the PMS alone (Project instructions §5).

**Architecture, in one line (ADR-001, APPROVED 2026-11-16):** the target is microservices-first. Today the PMS is **one** deployable PHP application. Inside it, the modules are built as future services, each with its own tables and contracts, and they are extracted one at a time later (Hybrid path). Nothing in this spec claims a service is already deployed on its own.

## 3. Scope

### 3.1 In scope

From the Project instructions §1 and the repository scope decision (`SERVICE_INVENTORY.md`, APPROVED 2026-11-16):

| # | In scope | Detailed in |
|---|---|---|
| S-1 | Landing page and **staff** login (staff identity and access) | SPEC-80 |
| S-2 | Academic Year and Academic Term management | SPEC-10 |
| S-3 | Fee configuration: catalogue, versioned fee schedules, Copy Schedule | SPEC-11 |
| S-4 | Payment fee policy (who pays the online processing fee) | SPEC-12 |
| S-5 | Student billing and assessment, Statement of Account (SOA), EJA Foundation grant line | SPEC-20 |
| S-6 | Billing adjustments, reversals, and adjustment-caused student credit | SPEC-21 |
| S-7 | Payment posting, allocation, and receivables (the ledger) | SPEC-30 |
| S-8 | Cashier collections, shifts, and official receipts | SPEC-31 |
| S-9 | School item sales: the Accounting Admin's school-item price list (items such as books and uniforms, their variants and sizes, prices, and who may buy them) and the cashier's sales | SPEC-32 |
| S-10 | Online QR Ph payments through PayMongo | SPEC-40 |
| S-11 | Payment concerns: bank-transfer evidence, Google Cloud Vision OCR, human verification | SPEC-41 |
| S-12 | AUB bank reconciliation | SPEC-42 |
| S-13 | Email notifications | SPEC-50 |
| S-14 | Accounting dashboards and financial reports | SPEC-60 |
| S-15 | Audit trail and operational monitoring | SPEC-70 |
| S-16 | REST API for approved external systems (`/api/v1`) | SPEC-90 |

### 3.2 Out of scope

| # | Out of scope | Why / source |
|---|---|---|
| O-1 | The **Student Portal** user interface and student login | Owned by another department. It is an external consumer of the PMS `/api/v1` (repository scope, 2026-11-16; BPA AD-8 / G-1). The in-repo `modules/student-portal` is **FROZEN**: no new features, removed once the other portal uses the API |
| O-2 | The enrollment process itself (its steps, statuses, adds and drops) | Owned by the Enrollment Department (BPA ENR-1). The PMS only receives "student at Payment step" and sends "payment step complete" |
| O-3 | Student master data (number, name, program, year level) | Owned by the Registrar (BPA ENR-1). The PMS keeps only a read copy fed by the Registrar contract |
| O-4 | Subjects and enrolled **units** | Curriculum and enrollment data. The PMS only consumes billable units (FS-09 rule 3). Until that contract exists, tuition is not assessed |
| O-5 | Other SMS2 / Core modules (registrar, curriculum, class scheduling, LMS, HR, and others) | Project instructions §1: no expansion into unrelated modules |
| O-6 | Code in the repository outside the approved scope: research and thesis features, `modules/user-management` | Owner question Q-13 is still open. Listed here so nobody mistakes it for PMS code |
| O-7 | Payment deadlines, penalties, holds, and installment schedules | Not defined, and none exist in code (BPA SET-10, UNRESOLVED). Out of scope until the business defines them |
| O-8 | Live production payment processing, live PayMongo calls, real student data migration | Blocked until G0 and P1 approval (Project instructions §10) |

### 3.3 Scope still undecided

| # | Item | Status |
|---|---|---|
| U-1 | **Scholarships and discounts.** FS-09 rule 5 keeps Scholarship/Discount out of scope, but the legacy module and the `scholarships` table exist and M0 lists them under Billing | OPEN (SDD-00 C-4). SPEC-22 exists only if the owner keeps it in scope |
| U-2 | **Departmental fees** (document requests from the Registrar). The price-list owner is decided (G-2, APPROVED 2026-11-17). How the fees are requested, paid, and released is not | BLOCKED on BPA DEP-2 to DEP-4 |

## 4. Actors

### 4.1 Staff roles (inside the PMS)

Role keys are the ones used in J5 D.10 (OR-11). Detailed permissions belong to SPEC-02; this table only names each role's purpose.

| Role key | Role | Purpose | Never allowed (examples) | Source |
|---|---|---|---|---|
| `mis_admin` | MIS Admin | Technical administration: staff accounts, roles and permissions, security monitoring, PayMongo and OCR configuration | No financial approval or posting authority. No Fee Setup, no term actions | Project instructions §7; J5 D.10 |
| `accounting_admin` | Accounting Admin | **Creation and configuration, plus financial dashboards.** Creates and manages academic years and terms; the fee catalogue and fee schedule versions, including activating them; the **school-item price list** (items such as books and uniforms, their variants and sizes, prices, and which students may buy them). Views the financial dashboards and reports, and **read-only** payment history and official-receipt transactions (`ledger.view`; issuing and reprinting receipts stays with the Cashier, SPEC-02 rev 3) | **No approval authority** (owner, 2026-11-19): does not approve adjustments, reversals, refunds, billing runs, or other staff's work. Does not collect payments against historical billing (J5 D.10) | Owner decision 2026-11-19; FS-01, FS-02, FS-08; J5 D.10; BPA process 5.0; `pages/accounting_admin/school-sales-catalog.php` (ACTUAL). **Supersedes** "authorized financial approvals" in Project instructions §7 |
| `accounting_officer` | Accounting Officer | Operations: billing exceptions, SOA, payment-concern review, reconciliation, adjustments | No Fee Setup screens; sees term name and status only inside Billing (ISS-25) | Project instructions §7; FS-08; J5 ISS-25 |
| `cashier` | Cashier | Assigned shift; walk-in collection; official receipts; selling school items at the active price set by the Accounting Admin | No Fee Setup or term screens (FS-08; J5 D.10). Approval rights are set in SPEC-02 (G0-04 maker-checker) | Project instructions §7; FS-09 rules 11–13 |

**Super Admin is not a PMS role** in the current role bundle, and has no implicit PMS authority (`RBAC_MATRIX_DRAFT.md`). Writing this down as an approved decision is roadmap item G0-02 (open).

### 4.2 Student

The student is an actor of the PMS **only through the external Student Portal**. The student never signs in to the PMS. Through the portal, with a delegated student identity (SPEC-90, SPEC-80), the student:
- views their own assessment, SOA, balance, and payment history;
- pays online after official enrollment (FS-09 rule 14);
- submits a payment concern with bank-transfer evidence.

At the cashier, the student is served in person and does not use the system directly.

### 4.3 The system as an actor

Some steps have no human actor. The PMS:
- generates an assessment when a valid Enrollment notification arrives (BPA AD-3, BILL-1; PROPOSED until SPEC-20 is approved);
- posts and allocates a verified payment (SPEC-30);
- processes provider webhooks and sends notifications.

## 5. External systems

Taken from `LOGICAL_SYSTEM_ARCHITECTURE.md` §5 (PROPOSED) and BPA "Participants". The outage rules for each one belong to SPEC-90. The general rule (Project instructions §5) is that every external system is treated as possibly unavailable.

| External system | Direction | Data exchanged | Owning PMS service | Contract status (ACTUAL) |
|---|---|---|---|---|
| **Student Portal** (other department) | In and out | Balances, SOA, payment history, pay requests, concern uploads | Billing, Ledger, Gateway, Evidence (per path), through the API Gateway | `/api/v1` drafts only, outside the repo, NOT APPROVED |
| **Enrollment Department** | In and out | In: student at the Payment step, term, enrollment status. Out: "payment step complete" | Billing & Assessment (G-4, APPROVED 2026-11-17) | None. Questions ENR-9 / Q1–Q7 open |
| **Registrar** | In | Student number, name, program, year level; program and year-level codes | Billing & Assessment (student read model); Fee Catalogue & Policy (codes) | `RegistrarStudentClient`, `RegistrarCohortClient` exist; not connected (DEF-11) |
| **Curriculum Department** | In | Subjects and units per program, year level, and term | Billing & Assessment | None. Needed by FS-T16 (per-unit tuition) |
| **Core / SMS2** | In and out | Staff identity today (in-process, shared session) | Identity & Access | In-process today; to be replaced (boundary violations V-06, V-07) |
| **PayMongo** | Out and in | QR Ph payment request; signed webhook | Payment Gateway | ACTUAL |
| **Google Cloud Vision** | Out and in | Receipt images out; extracted text in (evidence only) | Evidence & OCR | ACTUAL; **paused by the owner** |
| **AUB Bank** | In | Bank statement file | Evidence & OCR | ACTUAL (file import) |
| **Email (SMTP)** | Out | Payment confirmations, receipts, login and password-reset emails | Notification | Through Core `includes/mail.php` today |

## 6. Capability map

**Build state** is ACTUAL on the rebuild line `c8168cb` unless marked otherwise. "Built" means built and tested on local dev; **nothing below is approved for production** (G0: NO-GO).

| # | Capability (BPA Level 1 module) | BPA process | Owning service | Spec | Build state |
|---|---|---|---|---|---|
| 1 | Academic Year and Term Management | 1.0 (term items) | Fee Catalogue & Policy | SPEC-10 | Built (FS-T3–FS-T5b), behind the `PAYMENT_FEE_SETUP_TABS_ENABLED` flag |
| 2 | Fee Setup Configuration | 1.0 | Fee Catalogue & Policy | SPEC-11 | Built (FS-T6–FS-T11, FS-UI-R1); legacy editor view-only (FS-T10) |
| 3 | Payment Fee Policy | not in hierarchy yet | Fee Catalogue & Policy | SPEC-12 | Legacy code (`PaymentFeePolicyService`) |
| 4 | Departmental Fees | not in hierarchy yet | Fee Catalogue & Policy (price list, G-2) | SPEC-13 | None |
| 5 | Student Billing and Assessment | 2.0 | Billing & Assessment | SPEC-20 | Legacy and managed billing exist; migration C on local dev only (FS-T12); FS-T13 pending |
| 6 | Billing Adjustment and Student Credit | 8.0 | Billing & Assessment (adjustments) + Payment & Ledger (credit), G-3 | SPEC-21 | None |
| 7 | Scholarships and Discounts | — | Billing & Assessment | SPEC-22 (if kept) | Legacy code; scope open (U-1) |
| 8 | Payment Verification and Allocation (ledger) | 4.0 | Payment & Ledger | SPEC-30 | Partial: posting contract S0-2a (webhook moved onto it); 13 other writers still write `payments` directly |
| 9 | Walk-in Payment Collection and Official Receipts | 3.0 | Collections & Cashier | SPEC-31 | Legacy code + `CashierWalkInPaymentService` (D-1b, lock-first, gapless OR) |
| 10 | School Item Sales: price list (Accounting Admin) and sales (Cashier) | 5.0 | Fee Catalogue & Policy (price list) + Collections & Cashier (sales) | SPEC-32 | Price list exists: "School Item Configuration" page for Accounting Admin with items, variants (size label), draft and active prices, and cashier applicability (`school_sale_*` tables). Cashier sales exist; voids and reversals not written |
| 11 | Online Payment (QR Ph) | 3.0 | Payment Gateway | SPEC-40 | Legacy code; webhook on the ledger contract (S0-2a, local) |
| 12 | Payment Concern and Receipt Verification | 6.0 | Evidence & OCR | SPEC-41 | Legacy code; OCR paused |
| 13 | AUB Bank Reconciliation | 7.0 | Evidence & OCR | SPEC-42 | Legacy code (file import) |
| 14 | Notifications | — | Notification | SPEC-50 | Partial (billing notification outbox; Core mail) |
| 15 | Collection Reports and Analytics | 9.0 | Reporting & Analytics | SPEC-60 | Legacy code (direct cross-table queries) |
| 16 | Audit Logs | 10.6 | Audit & Operations | SPEC-70 | Partial (`payment_audit_outbox`) |
| 17 | User Accounts and Role Management; staff login, MFA, passkeys | 10.1, 10.2 | Identity & Access | SPEC-80, SPEC-02 | Partial: permission management in PMS; login and session still in Core |
| 18 | Integration and security configuration (PayMongo, OCR, security monitoring) | 10.3–10.5 | Identity & Access, Payment Gateway, Evidence & OCR (each owns its own settings; S0-6) | SPEC-80, SPEC-40, SPEC-41 | MIS Admin pages exist |
| 19 | External API for Student Portal, Enrollment, Registrar, Core | — | API Gateway + owning adapters | SPEC-90 | Drafts only |

The BPA module **Student Account Portal** is not a PMS capability. It is the external Student Portal (O-1).

## 7. Service landscape (TARGET)

After the 2026-11-19 decision C-2 (Receipt merged into Collections & Cashier), the target is **10 services plus an API gateway**. This is the target, not the current deployment. The full boundaries belong to SPEC-A1. The other M0 proposals are still awaiting approval.

| # | Service | Owns, in one line |
|---|---|---|
| 1 | Identity & Access | Staff login, MFA and passkeys, roles and permissions, service identities |
| 2 | Fee Catalogue & Policy | Academic years and terms, fee catalogue, fee schedule versions, payment fee policy, school-sale and departmental price lists |
| 3 | Billing & Assessment | Assessments, billing snapshots, SOA, EJA grant line, adjustments, Enrollment integration |
| 4 | Collections & Cashier | Cashier shifts, walk-in collections, school item sales, official receipt numbering and printing |
| 5 | Payment Gateway | PayMongo QR Ph intents, webhooks, provider status checks |
| 6 | Payment & Ledger | Posted payments, allocations, balances, reversals, the student credit ledger |
| 7 | Evidence & OCR | Payment concerns, evidence files, OCR results, bank reconciliation |
| 8 | Notification | Email and in-app notices, delivery retries |
| 9 | Reporting & Analytics | Read models for dashboards and reports |
| 10 | Audit & Operations | Audit events, monitoring, job health |
| — | API Gateway | `/api/v1` edge: routing, request validation, external authentication. Treated as an edge component, not a business service (M0, PROPOSED) |

**Money rule across services (ADR-001, Project instructions §3–§4):**
- Every money change commits in **one** transaction of **one** owning service.
- There are no distributed transactions.
- Billing & Assessment and Payment & Ledger are **never extracted first**.

## 8. System context diagram (DG-01)

The editable draw.io version for the capstone paper is `diagrams/DG-01-system-context.drawio`. The version below renders on GitHub.

```mermaid
flowchart LR
    classDef pms fill:#1E40AF,stroke:#1E3A8A,color:#FFFFFF
    classDef staff fill:#FFFFFF,stroke:#1E40AF,color:#334155
    classDef ext fill:#F1F5FB,stroke:#64748B,color:#334155,stroke-dasharray:5 3

    subgraph STAFF["PMS staff"]
        AA["Accounting Admin"]:::staff
        AO["Accounting Officer"]:::staff
        CA["Cashier"]:::staff
        MA["MIS Admin"]:::staff
    end

    STU["Student"]:::staff
    SP["Student Portal<br/>(other department)"]:::ext
    ENR["Enrollment Department"]:::ext
    REG["Registrar"]:::ext
    CUR["Curriculum Department"]:::ext
    CORE["Core / SMS2"]:::ext

    PMS["SMS2 Payment Management System<br/>(10 services + API gateway, TARGET)"]:::pms

    PM["PayMongo<br/>(QR Ph)"]:::ext
    GCV["Google Cloud Vision<br/>(OCR, paused)"]:::ext
    AUB["AUB Bank"]:::ext
    SMTP["Email (SMTP)"]:::ext

    AA -- "terms, fee setup, school-item prices,<br/>financial dashboards" --> PMS
    AO -- "billing exceptions, concern review,<br/>reconciliation, adjustments" --> PMS
    CA -- "walk-in collection, receipts, school sales" --> PMS
    MA -- "staff accounts, roles, integration settings" --> PMS

    STU -- "views balance, pays online,<br/>uploads evidence" --> SP
    STU -. "pays in person" .-> CA
    SP <-- "/api/v1: balances, SOA, history,<br/>pay requests, concerns" --> PMS
    ENR <-- "in: student at Payment step<br/>out: payment step complete" --> PMS
    REG -- "student info, program, year level" --> PMS
    CUR -- "units per program and term" --> PMS
    CORE <-- "staff identity (today)" --> PMS

    PMS <-- "QR Ph request / signed webhook" --> PM
    PMS <-- "receipt image / extracted text" --> GCV
    AUB -- "bank statement file" --> PMS
    PMS -- "confirmations, receipts" --> SMTP
```

**Legend:** blue = the PMS. White = people. Dashed grey = external systems owned by others. All flows are TARGET unless the external-systems table (§5) marks them ACTUAL.

## 9. Key end-to-end flows (overview only)

These are summaries. The detailed rules, states, and acceptance criteria belong to the specs named in each row. The rules cited are the APPROVED ones; where the BPA disagrees, see §12.

| # | Flow | Path | Rules | Detailed in |
|---|---|---|---|---|
| F-1 | **Enrollment assessment** | Enrollment Dept → "student at Payment step" → Billing reads the Active fee schedule, the term (must be Open), and the student's program and year level → one assessment per student per term. Tuition is not assessed until Registrar units exist; when it is, the EJA grant line comes with it. The SOA is published to the Student Portal. **No payment is demanded at this point** | J5.7, J5.1; FS-07; FS-09 rules 3–8; FS-T12 rule 4; BPA SET-1, SET-2, BILL-1 | SPEC-20 |
| F-2 | **Enrollment payment** | Student pays **in person at the Cashier only** → allocated by enrollment priority (FS-05 order, **tuition excluded**) → posted once through the ledger contract → OR number taken in the same transaction → `payment.posted` → Billing checks the payment-step rule → "payment step complete" to Enrollment | FS-09 rules 10–12; FS-05; C-2; ENR-5 (PROPOSED); PAY-1 ₱1,000 minimum, cashier only (B-2, decided 2026-11-19) | SPEC-31, SPEC-30, SPEC-20 |
| F-3 | **Cashier excess cash** | Only when the cash handed over is more than what the student wants to pay: the student chooses **credit** (the excess goes to other outstanding items **in the same transaction**) or **change**. Nothing is stored as credit | FS-09 rule 12; SDD-00 C-1 (APPROVED 2026-11-19) | SPEC-31 |
| F-4 | **Post-enrollment cashier payment** | The student chooses which items to pay | FS-09 rule 13 | SPEC-31 |
| F-5 | **Online payment (QR Ph)** | **After official enrollment only**, from the Student Portal → the student selects items → the amount must equal **exactly** the outstanding balance of those items (backend-enforced) → QR Ph intent → signed webhook verified → posted once (idempotency key `reference_number`) → receipt email. A redirect is never proof of payment | FS-09 rules 14–15; S0-2a decisions; Project instructions §5 | SPEC-40, SPEC-30 |
| F-6 | **Bank-transfer payment concern** | Student uploads evidence through the Student Portal → OCR extracts text as **evidence only** (feature currently paused) → Accounting Officer verifies → posted once with the concern ID. OCR never posts by itself | Project invariants 11–12 | SPEC-41, SPEC-30 |
| F-7 | **Bank reconciliation** | AUB statement file → matched against posted payments → matches go to Accounting review. A match never posts by itself | `LOGICAL_SYSTEM_ARCHITECTURE.md` §7 | SPEC-42 |
| F-8 | **Term close and corrections** | Accounting Admin closes the term after the blocker checks → closed terms stay View-Only forever → payments on old balances continue → errors are fixed only by append-only adjustments or reversals, never by reopening | J5.24–J5.32, D.4; FS-02 rule 6; ISS-15 | SPEC-10, SPEC-21 |
| F-9 | **School item sale** | Accounting Admin sets up the item (for example a book or a uniform), its variants and sizes, its price, and which students may buy it → the cashier sees only active items that apply to the student → sells at the active price → official receipt. School sales are reported separately from academic fee collections | ACTUAL catalogue (`SchoolSalesCatalogService`); BPA process 5.0 and Level 1 flow "School sales, net of voids and reversals" | SPEC-32 |

## 10. Glossary

Terms are listed in the order a payment's life uses them. Each definition points to the rule that owns it. Later specs add terms here instead of redefining them.

| Term | Meaning in this system | Source |
|---|---|---|
| **Academic Year (AY)** | Parent record that holds terms. Status is derived: Upcoming, Active, Completed; Archived is explicit and permanent | J5.10, J5.18, OR-04, OR-13 |
| **Academic Term** | A semester (1st, 2nd, Summer) inside one AY. Lifecycle `UPCOMING → OPEN → CLOSED → ARCHIVED`, forward only. Only one term can be Open | J5.7, OR-01, D.1 |
| **Fee Category** | Fixed: Academic or Non-Academic. Not editable | J1, BPA AD-6 |
| **Fee Group** | A group of fees under a category, for example Miscellaneous. Carries the allocation priority | J1, FS-01, FS-05 |
| **Fee Breakdown** | One fee inside a group, for example Registration. Has a breakdown order | J1, FS-05 |
| **Fee Group Version** | The term-specific price list of a group. `Draft → Active → Superseded / Archived`. An Active version is immutable | FS-02 |
| **Applicability** | Which programs and year levels a version applies to. Must be chosen explicitly; there is no default | FS-07 |
| **Copy Schedule** | Copies the Active versions of an earlier term into a target term as Drafts | FS-02 |
| **Standard / One-Time** | Fee behaviour. One-Time is charged once per student over their whole stay | J4, FS-03 |
| **School item / variant / variant price** | A non-fee item sold at the cashier (for example a book or a uniform). A variant is one sellable version of it, such as a size. Each variant has its own price, which can be prepared as a draft before it becomes active. Kept separate from the Fee Setup schedule | ACTUAL (`school_sale_items`, `school_sale_item_variants`, `school_sale_variant_prices`); BPA process 5.0 |
| **Assessment** | The act of computing a student's fees for a term from the Active schedule. Produces billing | BPA BILL; FS-T12 |
| **Billing / billing item** | The student's charges for a term. One billing per student per term; items carry an immutable snapshot of the fee data used | FS-T12 rule 4; FS-02 rule 6 |
| **Statement of Account (SOA)** | The student's view of charges, payments, and outstanding balance | Project instructions §1 |
| **Outstanding balance** | Always **derived**: charges minus accepted allocations, adjustments, and reversals. Never typed in or stored as an edited number on the original billing | J5 D.4; Project invariant 5 |
| **EJA grant line** | Automatic billing line that covers tuition up to the cap (₱10,500 per student per semester today; the cap is configuration). Ships together with tuition | FS-09 rules 4–8 |
| **Tuition excess** | The part of tuition above the EJA cap. The only tuition a student pays | FS-09 rule 7 |
| **Enrollment priority** | The allocation order used for enrollment payments: FS-05 order, **tuition excluded** | FS-09 rules 10–11 |
| **Allocation** | Splitting a posted payment across billing items. Never exceeds the posted payment | FS-05; Project invariant 4 |
| **Posting / posted payment** | Recording a verified payment in the ledger, **exactly once**, append-only | Project invariants 3, 8; S0-2a |
| **Idempotency key** | A unique key that makes a retried request post nothing new. For PayMongo postings it is `reference_number` (APPROVED 2026-11-17) | S0-2a; Project invariant 9 |
| **Official Receipt (OR)** | The receipt issued for a collection, numbered in the same transaction as the collection. The number format is ACTUAL, not yet APPROVED by Accounting | D-1b; SDD-00 C-2 |
| **Cashier excess** | Cash handed over beyond what the student wants to pay: applied to other items in the same transaction (credit) or returned (change). **Never stored** | FS-09 rule 12; C-1 |
| **Student credit** | Stored money owed to a student. Arises **only** from an adjustment, for example a later price correction. Kept in the Payment & Ledger credit ledger; deferred to the adjustment workflow | FS-09 price-correction note; G-3; ISS-15 |
| **Adjustment** | An append-only record next to the original billing that changes what is owed. The original is never edited | FS-02 rule 6; FS-T12 owner decisions; BPA REV |
| **Reversal** | An append-only record that cancels the effect of an earlier posting or charge, with a mandatory reason | Project invariant 6; FS-T12 (NULL-reason REVERSAL refused) |
| **Payment concern** | A student's claim that they paid by bank transfer, with evidence. Reviewed by an Accounting Officer before anything is posted | Project invariants 11–12 |
| **OCR result** | Text extracted from evidence. Untrusted; never authorizes a payment | Project instructions §5 |
| **Reconciliation match** | A bank-statement row matched to a posted payment, for Accounting review. Not a payment | `LOGICAL_SYSTEM_ARCHITECTURE.md` §7 |
| **Payment step complete** | Signal to the Enrollment Department that a student met the enrollment payment rule. It is **not** full settlement | BPA SET-7, ENR-5 (PROPOSED) |
| **Partial / full settlement** | Partial: a balance remains and more payments are allowed. Full: nothing remains | BPA SET-5, SET-6 |
| **Service** | A future independently deployable part of the PMS that owns its tables and is reached only through its contract | ADR-001 |
| **Contract** | The only allowed way into a service: a PHP interface today, a versioned REST endpoint or event later | ADR-001 |
| **Outbox** | A table where a service records an event in the same transaction as the change, for later delivery | `LOGICAL_SYSTEM_ARCHITECTURE.md` §6 |
| **Correlation ID** | An ID carried through every log line of one request, so errors can be traced without showing raw details to users | Project instructions §3; D-1b |
| **ACTUAL / TARGET / PROPOSED / APPROVED / BLOCKED / NOT TESTED** | Status labels for every statement in a spec | Project instructions §14 |

## 11. Constraints and environment facts

| Item | Fact | Status | Source |
|---|---|---|---|
| Hosting | HostForge; auto-deploys production on every push or merge to `main` | ACTUAL | Owner |
| Production database | MariaDB 11.8.8, strict `sql_mode`, DB `payment_db` | ACTUAL | `PRODUCTION_DB_FACTS.md` |
| Local development | XAMPP; MariaDB 10.4.32 (non-strict). Tests also run on a local 11.8.8 | ACTUAL | `PRODUCTION_DB_FACTS.md`; `PROGRESS.md` |
| PHP version | 8.2 on the HostForge dashboard vs 8.4 in the `Dockerfile` | **UNRESOLVED** (Q-11) | `DEPLOYMENT_CONSTRAINTS.md` |
| Time zone | Payment-owned DATETIME values in Asia/Manila (+08:00); calendar dates without time for AY and term dates | APPROVED 2026-11-13; J5 OR-08 | `TIMEZONE_PROPOSAL.md` |
| Money | Integer centavos or exact DECIMAL; amounts passed as strings; never float | APPROVED | Project invariant 1; FS-T11 |
| Backups | No point-in-time recovery (`@@log_bin = 0`); full backup before every migration and financial data change | ACTUAL / required | `PROGRESS.md` 2026-11-17 |
| Production data | Production holds only test accounts made by the owner. "Go-live" = when the Registrar/admissions integration starts creating real students | ACTUAL | Owner |
| OCR | Turned off by the owner | ACTUAL | Owner; `SERVICE_INVENTORY.md` #7 |
| Governance | G0: NO-GO, P1: UNAUTHORIZED | ACTUAL | Project instructions §10 |

## 12. BPA corrections and conflicts found (input to DG-02)

The BPA (`docs/bpa/`, branch `claude/adoring-shannon-5re0km`) is a working draft. These items must be fixed or decided there. SPEC-00 does **not** change the BPA; it only lists the items.

| ID | Where in the BPA | Problem | Decided by | Action |
|---|---|---|---|---|
| B-1 | `CR-1`, `PAY-4`, `PAY-7`; Level 1 arrow "Walk-in Payment Collection → Excess cash as Student Credit → Billing Adjustment and Student Credit"; context catalogue process 3 ("change or credit") | Treats cashier excess as **stored** credit | **Decided:** FS-09 rule 12 wins (SDD-00 C-1, APPROVED 2026-11-19) | Reword to "applied to other items in the same transaction, or change"; remove the Level 1 arrow; limit `CR-2`–`CR-6` to adjustment-caused credit |
| B-2 | `PAY-1`, `PAY-3`, `PAY-6`, `PAY-8` | They assume an **online** enrollment down payment and "partial online payments". FS-09 says enrollment payments are **at the Cashier only** (rule 11), online is **post-enrollment only** (rule 14), and the online amount must equal **exactly** the selected items' balance (rule 15) | **Decided (owner, 2026-11-19):** the ₱1,000 minimum (PAY-1) applies **only at the cashier during enrollment** | Update the BPA: PAY-1 is cashier-only, which also answers PAY-8; PAY-3 means "pay fewer items", not any partial amount; PAY-6's online rule becomes "exact amount of the selected items" (FS-09 rule 15) |
| B-3 | BPA `FS-10` ("a term cannot close while Draft versions remain") | Already flagged in the BPA as a contradiction. The rebuild code has `TermDraftArchiver`, which handles open Drafts at term close | **Open** | Decide in the SPEC-11 wrapper task |
| B-4 | Process hierarchy and Fee Setup hierarchy | Still use the retired "four categories" (AD-1); do not show AY and Term Management, Payment Fee Policy, or Departmental Fees | Known (BPA "Known outdated") | Redraw in a BPA update task |
| B-5 | Level 1 diagram | Shows Receipt work inside walk-in collection, which matches C-2. No change needed | — | None |

## 13. Open issues

| ID | Issue | Blocks | Owner |
|---|---|---|---|
| U-1 | Scholarships and discounts in or out of scope (SDD-00 C-4) | SPEC-22 | Project owner |
| U-2 | Departmental fees process (DEP-2 to DEP-4) | SPEC-13 | Registrar / Accounting |
| B-3 | Drafts at term close (BPA FS-10 vs `TermDraftArchiver`) | SPEC-11 wrapper | Project owner |
| Q-13 | Future of code outside the approved scope | Repository cleanup only | Project owner |
| G0-02 | ~~Record "Super Admin is not a PMS role" as approved~~ **Resolved 2026-11-19** (SPEC-02 R-1: Super Admin is out of PMS scope) | — | — |
| AP-1 | ~~Who approves, if anyone~~ **Resolved 2026-11-19** (SPEC-02 R-2): a second, different Accounting Officer confirms reversals and refunds; other corrections are one Officer, audited, visible on the Accounting Admin dashboard. Open condition: Accounting confirms Officer staffing | SPEC-21, SPEC-30 | Accounting (staffing) |
| PI-7 | Project instructions §7 still lists "authorized financial approvals" under Accounting Admin | Future runs read the old rule | Project owner (edit the instructions) |
| ENR-9 | Enrollment process questions Q1–Q7 | SPEC-20, SPEC-90 | Enrollment Department |
| BPA Q8–Q24 | Registrar, Accounting, and departmental policy questions | SPEC-20, SPEC-21, SPEC-30, SPEC-31 | Registrar / Accounting |
| SET-10 | Payment deadlines, penalties, installments | Nothing now (O-7) | Accounting |
| D-SDD-3 | Bring the BPA and architecture branches into the rebuild line | Committing SDD files that link to them | Project owner |

## 14. Acceptance criteria for this spec

These are checks on the **documentation**, run when each later spec is added. They are how SPEC-00 stays true.

| ID | Given / When / Then |
|---|---|
| AC-00.01 | **Given** the capability map (§6), **then** every in-scope item S-1 to S-16 maps to exactly one spec ID, and every capability has exactly one owning service (or an explicit split, as in rows 6, 10, and 18) |
| AC-00.02 | **Given** a new spec, **when** it is approved, **then** its owning service matches §7, or SPEC-00 is revised in the same change |
| AC-00.03 | **Given** a term in any spec, **then** it is either defined in the glossary (§10) or added to it in the same change |
| AC-00.04 | **Given** any external flow in a spec, **then** the external system appears in §5 with the same direction |
| AC-00.05 | **Given** DG-01 (Mermaid and draw.io), **then** both show the same actors, external systems, and flow directions as §4 and §5 |
| AC-00.06 | **Given** any statement about build state, **then** it carries one of the Project §14 labels and does not call anything production-ready while G0 is NO-GO |

## 15. Traceability

| Item | Link |
|---|---|
| Plan | SDD-00 revision 2 (claude.ai Project `plans/`) |
| Decisions used | ADR-001; J5 Rev 6 (J5.7, J5.10, J5.18, J5.24–J5.32, OR-01, OR-04, OR-08, OR-11, OR-13, ISS-25, D.4, D.10); FS-01–FS-09; SDD-00 C-1, C-2; BPA AD-3, AD-5, AD-6, AD-8 (G-1–G-4) |
| Evidence used | `SERVICE_INVENTORY.md`, `LOGICAL_SYSTEM_ARCHITECTURE.md`, `PROGRESS.md`, `PRODUCTION_DB_FACTS.md`, `RBAC_MATRIX_DRAFT.md`, `docs/bpa/README.md` |
| Diagram | DG-01 (§8 and `diagrams/DG-01-system-context.drawio`) |
| Tests | NOT APPLICABLE (documentation). The document checks AC-00.01 to AC-00.06 run on each later spec |

## 16. Revision history

| Revision | Date | Change |
|---|---|---|
| 5 | 2026-11-19 | Aligned with SPEC-02 rev 3: Accounting Admin also views payment history and official-receipt transactions (read-only); G0-02 and AP-1 resolved. Still APPROVED |
| 4 | 2026-11-19 | **Approved by the owner.** Owner decision B-2: the ₱1,000 enrollment minimum (PAY-1) applies only at the cashier during enrollment. §9 F-2, §12 B-2, §13 updated |
| 3 | 2026-11-19 | Owner decision: **Accounting Admin has no approval role**; the role is creation/configuration plus financial dashboards. Role row, DG-01 label, and open issues AP-1 and PI-7 updated |
| 2 | 2026-11-19 | Owner review: added the Accounting Admin's school-item price list (books, uniforms and sizes, prices, applicability) to §2, S-9, the role table, capability row 10, flow F-9, the glossary, and the DG-01 label. Verified against `pages/accounting_admin/school-sales-catalog.php` and the `school_sale_*` tables on `c8168cb` |
| 1 | 2026-11-19 | First draft (SDD-T01) |
