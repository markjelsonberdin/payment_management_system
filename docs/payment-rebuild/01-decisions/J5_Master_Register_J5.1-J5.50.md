# SMS2 Payment Management System
# J5.1–J5.50 Master Register — Academic Year & Academic Term Management

| Field | Value |
|---|---|
| Document type | Consolidated decision register, owner resolutions, traceability matrix, issue register, and specification annexes |
| Revision | **6 — 2026-11-14.** Resolves ISS-25 (term visibility for accounting_officer), places Archive Academic Year in the Academic Terms tab, and records the archive readiness scope while ISS-06 stays deferred. Revision 5 (2026-11-14) resolved ISS-18: J5.1 wins over the 2026-11-06 Fee Setup wording. Revision 4 (2026-11-13) recorded owner resolution OR-15 (Draft Fee Group Versions in an Upcoming term). Revision 3 (2026-11-13) recorded OR-12 to OR-14. Revision 2 (2026-11-12) recorded OR-01 to OR-11. Revision 1 (2026-11-12) consolidated J5.1–J5.50. |
| Governing instruction | Master Prompt — J5.1–J5.50 Documentation Revision (S9) |
| Decision authority | Project owner. Every decision marked APPROVED and every owner resolution (OR) was selected by the project owner. |
| Scope | Documentation only. No code, schema, migration, or database was modified. |
| Governance | G0: NO-GO, P1: UNAUTHORIZED. Unchanged by this document. |
| Supersedes | `decisions/J5_Academic_Term_Lifecycle_Revision.md` (S10) as the consolidated record. S10 is kept as revision history. |
| Related | `decisions/Fee_Setup_Decisions_FS-01_FS-06.md`, which records the Fee Setup decisions made on the same date |

> **Repository copy (2026-11-13).** Copied verbatim from the Project document. Paths starting with `decisions/` refer to the Project. In this repository, the Fee Setup record is `FS_Fee_Setup_Decisions_FS-01_to_FS-09.md` in this folder. `J5_Academic_Term_Lifecycle_Revision.md` (S10) has not been copied yet.

## How to read this document

- **Part A** lists all 50 decisions with their approved choice, rules, and history. Where an owner resolution changed a decision, the entry says so.
- **Part A.6** lists the owner resolutions of 2026-11-12 and 2026-11-13 (OR-01 to OR-15).
- **Part B** is the traceability matrix.
- **Part C** is the issue register.
- **Part D** contains the specification annexes. They reflect the current rules, including the owner resolutions.

No J5 number is reused or invented. Owner resolutions carry their own IDs, because the content of J5.45–J5.50 is unknown and could overlap. A rationale is recorded only where a source documents one.

---

## Source Register

| ID | Source | Covers | Quality |
|---|---|---|---|
| S1 | Context Prompt — Fee Setup BPA Validation & Business Rules Finalization | J1–J4, J5 scope | Full text |
| S2 | Context Prompt — Fee Setup Validation J5.2 to J5.6 | J5.1–J5.6, consolidated lifecycle, financial integrity rules | Full text |
| S3 | Context Review — Academic Term Management J5.7 to J5.11 | J5.7–J5.11 | Full text |
| S4 | Context Handoff — J5.12–J5.20 | J5.12–J5.20, system-wide constraints | Full text |
| S5 | Master Revision Prompt — J5.2 and J5.28–J5.32 | J5.2, J5.24–J5.32 | Full text. J5.24–J5.27 as summaries only |
| S6 | Context Summary — J5.32 to J5.44 | J5.32–J5.44 | Full text |
| S7 | Review response, 2026-11-12 | States J5.21, J5.22, J5.23, J5.50 = Option A. Summarises J5.21 | **Secondhand** |
| S8 | J5.1–J5.50 Documentation Review, 2026-11-12 | Summarises J5.48, J5.49. Reports on other project files | **Secondhand** |
| S9 | Master Prompt — J5.1–J5.50 Documentation Revision | Governing instruction (§3–§13) | Full text. **Truncated** after §15 Deliverable C |
| S10 | `decisions/J5_Academic_Term_Lifecycle_Revision.md` (Project), 2026-11-11 | J5.2, J5.28–J5.32 revision. Technical content PROPOSED | Full text |
| S11 | J5.1–J5.50 documentation review (provisional), 2026-11-12 | Consistency findings | Secondhand |
| S12 | Fee Setup legacy audit, 2026-11-04 | Legacy fee and billing behaviour | Full text |
| S13 | **Owner decision list answers, 2026-11-12** | Items 1–18 of the consolidated decision list | **Owner's direct answers** |
| S14 | **Owner answers, 2026-11-13** | C1–C3, applicability dimensions, Fee Setup visibility | **Owner's direct answers** |
| S15 | **Owner answer, 2026-11-13** | FS-T1 review fix #2: Draft Fee Group Versions in an Upcoming term | **Owner's direct answer** |

**Searched with no further J5 source found:** the Project knowledge base, Google Drive, the user's past Claude conversations, and the linked desktop device (not connected).

---

# Part A — Decision Register

## A.1 Academic Term Lifecycle and Policies (J5.1–J5.11)

### J5.1 — Academic Term Closure Policy
- **Approved choice:** Option A — Lock Configuration and New Assessments. *(Label note: when first presented, this content was labelled "B". The content is what governs.)*
- **Status:** APPROVED. Reinforced by J5.31 (permanent closure).
- **Rules:** When a term is Closed: no new Fee Group Versions; existing versions cannot be edited or activated; no new student assessments. Existing billing remains accessible. Payment collection for outstanding balances continues. Historical records remain unchanged.
- **Source:** S2 §2

### J5.2 — Academic Term Reopening Policy
- **Original choice:** Option A — Controlled Reopening. Accounting Admin could reopen a Closed term directly, with a mandatory reason and full audit.
- **Current status:** **REVISED (2026-11-11). Reopening removed.**
- **Current rules:** A Closed term cannot return to Open. No reopening action, workflow, button, or endpoint exists. Closed terms are View-Only. Financial corrections never require reopening.
- **Rationale (S5):** Simplify the lifecycle, remove unnecessary workflows, and protect completed academic periods.
- **Source:** S2 §2, S5 §2

### J5.3 — Reclosing a Reopened Academic Term
- **Original choice:** Option A — Allow Reclosing.
- **Current status:** **SUPERSEDED.** Moot, because reopening no longer exists (S9 §3.1).
- **Source:** S2 §2, S9 §3.1

### J5.4 — Academic Term Deletion Policy
- **Approved choice:** Option A — No Permanent Deletion.
- **Rules:** Terms are never permanently deleted. Terms with assessments, billing, or payments are preserved. Audit trails are never deleted. Archiving is a lifecycle status.
- **Partially superseded:** "Incorrect or unused terms can be archived" is replaced by J5.28 (Closed only). Incorrect terms are corrected under OR-05 and OR-14. A never-opened unused term may be archived (OR-12).
- **Source:** S2 §2, S9 §6

### J5.5 — Academic Term Archiving Authorization
- **Approved choice:** Option A — Accounting Admin Only.
- **Rules:** Only Accounting Admin archives, with a mandatory reason, full audit, and no approval workflow. Archived terms stay accessible and receive no new assessments or configuration.
- **Current status:** APPROVED. Eligibility is set by J5.28 and OR-06.
- **Source:** S2 §2

### J5.6 — Archived Academic Term Restoration
- **Original choice:** Option A — Restore to the previously recorded status.
- **Current status:** **SUPERSEDED** by J5.29 (no restoration) and S9 §3.1.
- **Source:** S2 §2, S5 §2

### J5.7 — Multiple Active Academic Terms
- **Approved choice:** Option B — Single Active Academic Term Policy.
- **Rules:**
  1. Only one term can be Open.
  2. The Open term is the only Active term.
  3. The current Open term must be closed before another becomes Open.
  4. Other terms keep their own statuses.
  5. Previous-term balances remain collectible.
  6. ~~New Fee Group Versions and assessments belong to the Open term only.~~ **Amended by OR-15:** Draft Fee Group Versions may be created and edited in an Upcoming or Open term. Activation of Fee Group Versions, and new assessments, belong to the Open term only.
  7. The database must prevent multiple Open terms, including under concurrent requests.
- **Source:** S3 §2, S15

### J5.8 — Creating a New Academic Term
- **Approved choice:** Option A — Mandatory Closure First.
- **Original rules:** No term may be created while another is Open. No draft or pending state.
- **Current status:** **PARTIALLY SUPERSEDED by OR-01.** Creating a term is now allowed at any time, because a new term starts as Upcoming. The single-Open check moves to the open action (J5.7, J5.41). The previous term must still be closed, through closure validation, before the next one opens. The system never auto-closes a term.
- **Source:** S3 §2, S13

### J5.9 — Academic Term Duplicate Prevention
- **Approved choice:** Option A — Strict Duplicate Prevention.
- **Rules:** AY + Semester is unique regardless of status. Enforced at application and database level, including under concurrent creation. The check also runs again whenever a term's AY or semester type changes while it is Upcoming (OR-05, OR-14).
- **Partially superseded:** Rule 4, "restore the archived record to reuse it", no longer applies, because restoration does not exist. An archived AY + Semester combination can never be reused.
- **Source:** S3 §2, S9 §3.1

### J5.10 — Academic Year Structure
- **Approved choice:** Option A — Academic Year as a Parent Record.
- **Rules:** AY is a separate parent record holding many terms. Each term belongs to exactly one AY. Terms reference an existing AY. AY + Semester is unique.
- **Updated by OR-01:** The term lifecycle is Upcoming, Open, Closed, Archived.
- **Source:** S3 §2, S13

### J5.11 — Academic Year Completion Policy
- **Approved choice:** Option A — Automatic Academic Year Completion.
- **Rules:** Completion is system-derived and cannot be edited manually. No approval. Nothing financial changes.
- **Partially superseded:** Rule 5 (recalculate on term restore or reopen) no longer applies (S9 §3.1). Rule 6 (an Open term cancels Completed) is now moot. Under OR-04, a Completed AY has no Upcoming term and accepts no new term, so none of its terms can become Open.
- **Completion definition (OR-04):** at least one term, and every term Closed or Archived.
- **Source:** S3 §2, S13

## A.2 Academic Year and Term Creation, Status, and Dates (J5.12–J5.23)

### J5.12 — Academic Semester Creation Policy
- **Approved choice:** Option A — Manual Semester Creation.
- **Rules:** Accounting Admin creates terms manually under an AY. Supported types are 1st Semester, 2nd Semester, and Summer. Duplicates are prohibited. Creating a semester does not make it Open; it starts as **Upcoming** (OR-01).
- **Source:** S4 §3, S13

### J5.13 — Academic Year Creation Policy
- **Approved choice:** Option A.
- **Rules:** Accounting Admin creates an AY at any time. Creating an AY creates no terms and opens nothing. No duplicate AYs.
- **Source:** S4 §3

### J5.14 — Academic Year Deletion Policy
- **Approved choice:** Option A — Archiving Instead of Permanent Deletion.
- **Rules:** AYs are never deleted. Eligible AYs are archived with a mandatory reason and audit. Archiving deletes nothing.
- **Updated by OR-03:** An archived AY is permanent and View-Only, because AY restoration is removed.
- **Source:** S4 §3, S13

### J5.15 — Academic Year Restoration Policy
- **Original choice:** Option A — Controlled Restoration.
- **Current status:** **REVISED by OR-03 (2026-11-12). AY restoration removed.** Fee configuration from an old AY is reused through Copy Schedule (FS-02), not by restoring it.
- **Source:** S4 §3, S13

### J5.16 — Academic Year Archiving Eligibility
- **Approved choice:** Option A.
- **Rules:** An AY can be archived only when all its terms are Closed or Archived. An AY with an Open term cannot be archived, and neither can the current operational AY. Outstanding balances do not block archiving.
- **Updated by OR-04:** The AY must have at least one term. An AY with no terms cannot be archived.
- **Screen (owner, 2026-11-14):** Archive Academic Year is included in the Academic Terms tab (FS-T5), with a mandatory reason, a confirmation, and a permanent warning.
- **Source:** S4 §3, S13

### J5.17 — Academic Year Restoration Controls
- **Original choice:** Option A.
- **Current status:** **SUPERSEDED by OR-03.** There is no AY restoration to control.
- **Source:** S4 §3, S13

### J5.18 — Academic Year Status Management
- **Approved choice:** Option A — System-Managed Status.
- **Rules:** Upcoming, Active, Completed, and Archived. All system-derived except Archived. Never edited manually. Dates arriving do not change status.
- **Clarified by OR-04:** Upcoming means no term has ever been opened, including an AY with no terms. Completed means at least one term and every term Closed or Archived. Archived is explicit and permanent.
- **Clarified by OR-13:** Active means at least one term has been opened and the AY is not Completed, including between semesters.
- **Source:** S4 §3, S13

### J5.19 — Academic Year Date Configuration
- **Approved choice:** Option A — Mandatory AY Dates.
- **Rules:** Start and End are mandatory, and End must be later than Start. AY ranges cannot overlap. All terms fall within the AY range. Changes are validated and audited.
- **Updated by OR-04:** AY dates are editable only while the AY is Upcoming or Active. While Active, no term may fall outside the new range. Completed and Archived AYs are View-Only.
- **Date semantics (OR-08):** Calendar dates without time, inclusive, in Asia/Manila.
- **Source:** S4 §3, S13

### J5.20 — Academic Term Date Configuration
- **Approved choice:** Option A — Mandatory Term Dates.
- **Rules:** Start and End are mandatory, within the AY, and End must be later than Start. Changes are validated and audited.
- **Later changes:** J5.38 extends the overlap rule to all terms. J5.39 and OR-09 restrict when dates can change. OR-08 defines the date semantics.
- **Source:** S4 §3

### J5.21 — Academic Term Date Modification Policy
- **Approved choice:** Option A (S7). **PARTIAL SOURCE.**
- **Rule (S7 summary):** Dates may be modified with a reason, validation, no overlap, and audit. Existing records are preserved, without recalculation.
- **Current status:** **PARTIALLY SUPERSEDED by OR-02.** J5.21 governs *how* a date change is made (reason, validation, audit). J5.39 governs *when* it is allowed.
- **Source:** S4 §5, S7, S13

### J5.22 — *Title unavailable*
- **Approved choice:** Option A (S7). **SOURCE UNAVAILABLE** (ISS-01).

### J5.23 — *Title unavailable*
- **Approved choice:** Option A (S7). **SOURCE UNAVAILABLE** (ISS-01).

## A.3 Closing, Archiving, and Historical Access (J5.24–J5.32)

S5 records J5.24–J5.27 as summaries without option letters.

### J5.24 — Manual Closing with System Validation
- **Rules:** Accounting Admin closes the term manually after system validation. Mandatory reason and full audit. Records are preserved. The End Date does not close the term automatically.
- **Source:** S5 §4

### J5.25 — Block Only Critical Unfinished Operations
- **Rules:** Critical unfinished Accounting operations block closing, including pending payment verification and unfinished reconciliation. Unpaid balances and non-critical activities do not block.
- **Updated by OR-07:** Enrolled students who have not been assessed are a critical blocker.
- **Source:** S5 §4, S13

### J5.26 — Pending Payment Concerns During Term Closing
- **Rules:** Payment Concerns that need financial verification must be resolved before closing. A rejected concern needs a documented reason. Unpaid balances do not block.
- **Source:** S5 §4

### J5.27 — Pending Non-Critical Activities
- **Rules:** Non-critical pending activities keep their original term, submission dates, and references. Authorized personnel may continue processing them after closure. Nothing is moved to another term automatically.
- **Updated by OR-06:** All of them must be finished before the term can be archived.
- **Open:** The list of activity types is deferred by the owner (ISS-06).
- **Archive readiness while ISS-06 is deferred (owner, 2026-11-14):** archiving uses only confirmed checks. Term: status Closed, or Upcoming and never opened (OR-12); mandatory reason; confirmation. Academic Year: at least one term, every term Closed or Archived (J5.16, OR-04); mandatory reason; confirmation. **Gap:** the OR-06 check for remaining non-critical pending activity is not enforced until ISS-06 lists the activity types.
- **Source:** S5 §4, S13

### J5.28 — Academic Term Archiving Policy
- **Approved choice:** Option A — Controlled Archiving.
- **Rules:** Only Closed terms. Accounting Admin, mandatory reason, full audit. Nothing is deleted. Archived terms are View-Only. Archiving restores no operational access.
- **Updated by OR-06:** A readiness check blocks archiving while any non-critical pending activity of the term remains.
- **Extended by OR-12:** A never-opened Upcoming term may also be archived.
- **Source:** S5 §2, S13, S14

### J5.29 — Academic Term Restoration Policy
- **Previous policy (per S5):** Restore Archived to Closed.
- **Current status:** **REVISED (2026-11-11). Restoration removed.** No button, workflow, endpoint, or automatic restoration.
- **Source:** S5 §2

### J5.30 — Parent Academic Year Restoration Dependency
- **Current status:** **RETIRED (2026-11-11).** Term restoration does not exist.
- **Note:** Its preserved rule "AY restoration remains supported" is itself superseded by OR-03.
- **Source:** S5 §2, S13

### J5.31 — Permanent Academic Term Closure
- **Approved choice:** Option A — Permanent Closure.
- **Rules:** Manual close with validation. Permanent. Original dates preserved. Financial records unchanged. Corrections go through controlled adjustments. Full audit.
- **Source:** S5 §2

### J5.32 — Closed and Archived Academic Term Access Policy
- **Approved choice:** Option A — View-Only Access.
- **Rules:** Closed and Archived terms are permanently View-Only. Historical records are viewable per RBAC (OR-11). No editing, no new assessments or billing, and no deletion, reopening, or restoration.
- **Source:** S5 §2, S6 §2

## A.4 History, Configuration, and Opening (J5.33–J5.44)

### J5.33 — Status History and Audit Trail
- **Approved choice:** Option A. Status history inside Academic Term Details: acting user, timestamp, action, reason. View-Only, never edited or deleted, accessible in every status.
- **Source:** S6 §2

### J5.34 — Historical Data Retention Policy
- **Approved choice:** Option A — Permanent retention. No automatic deletion and no expiration.
- **Source:** S6 §2

### J5.35 — Historical Search and Filtering
- **Approved choice:** Option A. Search by AY. Filter by Term Name and status. Sort by newest or oldest. View-Only for Closed and Archived terms. RBAC enforced.
- **Updated by OR-01:** The status filter includes Upcoming.
- **Source:** S6 §2, S13

### J5.36 — Academic Term Deletion Policy
- **Approved choice:** Option A — No Manual Deletion. Incorrectly created terms need a controlled correction mechanism.
- **Correction mechanism:** OR-05 and OR-14 (AY and semester type corrected while Upcoming). A never-opened unused term is archived (OR-12).
- **Source:** S6 §2, S13

### J5.37 — Incorrect Term Configuration Correction
- **Approved choice:** Option A — Correction of permitted fields while Open, with a mandatory reason and previous and new values audited. Closed and Archived terms cannot be corrected.
- **Updated by OR-01:** The same corrections are allowed while Upcoming.
- **Source:** S6 §2, S13

### J5.38 — Term Date Overlap Validation
- **Approved choice:** Option A — Strict Overlap Prevention across all terms in every status. Adjacent ranges allowed. Server-side.
- **Semantics (OR-08):** Inclusive calendar dates. A same-day start is an overlap; a next-day start is adjacent.
- **Source:** S6 §2, S13

### J5.39 — Term Date Modification Validation
- **Approved choice:** Option A — Dates editable only before financial records exist. Reason and audit required.
- **Confirmed by OR-02:** J5.39 governs when dates may change.
- **Lock triggers (OR-09):** any associated assessment, billing statement, or payment transaction, in any status. Draft Fee Group Versions are configuration, not financial records, and do not lock dates (OR-15).
- **Source:** S6 §2, S13, S15

### J5.40 — Term Configuration Field Restrictions
- **Approved choice:** Option A — Controlled Field Editing. Term Name and descriptive fields are editable. Dates follow J5.39. All changes are audited.
- **Updated by OR-05:** The AY association can be changed while the term is Upcoming, and is immutable once opened. It was previously immutable after creation.
- **Field set (OR-10):**
  - Term Name is a separate display label.
  - Description/Remarks is the only other descriptive field.
  - Semester type can be corrected while Upcoming and is fixed once opened (OR-14).
- **Source:** S6 §2, S13

### J5.41 — Term Opening Authorization
- **Approved choice:** Option A — Accounting Admin only. One Open term. Required fields complete. J5.38 must pass. Confirmation and full audit. No MIS Admin approval.
- **Required fields (OR-10c):** AY, semester type, Term Name, Start Date, End Date.
- **Opened from:** Upcoming (OR-01).
- **Source:** S6 §2, S13

### J5.42 — Term Opening Date Validation
- **Approved choice:** Option A. A term may open before or on its Start Date. Opening does not change the date.
- **Source:** S6 §2

### J5.43 — Opening Confirmation and Validation Summary
- **Approved choice:** Option A. Before opening, the system shows the AY, Term Name, dates, current status (Upcoming), the overlap result, required-field checks, and that no other term is Open. Explicit confirmation is required.
- **Source:** S6 §2, S13

### J5.44 — Opening Failure Handling
- **Approved choice:** Option A. Blocked on failure, with the exact reason, the conflicting terms, and the invalid fields shown. No partial update. Failed attempts are audited. System errors never change the status.
- **Source:** S6 §2

## A.5 Decisions Outside the Available Sources (J5.45–J5.50)

| ID | Approved choice | Status | Known content |
|---|---|---|---|
| J5.45 | Unknown | **SOURCE UNAVAILABLE** | — |
| J5.46 | Unknown | **SOURCE UNAVAILABLE** | — |
| J5.47 | Unknown | **SOURCE UNAVAILABLE** | — |
| J5.48 | Unknown | **PARTIAL SOURCE** | Secondhand (S8, S11): unpaid balances stay under their original billing record and term |
| J5.49 | Unknown | **PARTIAL SOURCE** | Secondhand (S8, S11): outstanding balances are centrally visible across AYs and terms. TARGET, not ACTUAL |
| J5.50 | Option A (S7) | **SOURCE UNAVAILABLE** | — |

If any of J5.45–J5.50 conflicts with an owner resolution in A.6, the conflict will be raised before either is changed.

## A.6 Owner Resolutions — 2026-11-12 and 2026-11-13

All resolutions below are **APPROVED** by the project owner (S13, S14, S15).

| ID | Resolves | Item | Resolution | Decisions affected |
|---|---|---|---|---|
| OR-01 | ISS-03 | 1 | **A new term starts as UPCOMING.** The lifecycle is `UPCOMING → OPEN → CLOSED → ARCHIVED`. Terms may be created at any time, including while another term is Open. While Upcoming, a term allows the same corrections as an Open term, including date changes, and no ~~Fee Group Versions or~~ assessments. *(Amended by OR-15: Draft Fee Group Versions are allowed while Upcoming; activation is not.)* It opens through J5.41–J5.44. Several Upcoming terms may exist at once. | J5.8 (partially superseded), J5.10, J5.12, J5.35, J5.37, J5.41, J5.43. Extends S9 §3.1 |
| OR-02 | ISS-02 | 2 | **J5.39 governs *when* dates may change** (only before financial records exist). **J5.21 governs *how*** (reason, validation, no overlap, audit). | J5.21 (partially superseded), J5.39 |
| OR-03 | ISS-13 | 3 | **AY restoration is removed.** An archived AY is permanent and View-Only. Fees are reused through Copy Schedule. | J5.14, J5.15 (revised), J5.17 (superseded), J5.30 note |
| OR-04 | ISS-12 | 4 | **AY editability and status.** <br>Editability: Upcoming AY — label and dates editable, terms may be added. Active AY — terms may be added; dates editable only if every term stays inside the range. Completed and Archived AY — View-Only, no new terms. <br>Archiving: the AY needs at least one term, all Closed or Archived. <br>Status: Upcoming means no term has ever been opened. Completed means at least one term, all Closed or Archived. | J5.11, J5.16, J5.18, J5.19 |
| OR-05 | ISS-08 | 5 | **A term's AY can be changed while it is Upcoming.** The J5.9 uniqueness check runs again. The AY becomes immutable once the term is opened. This is the correction mechanism J5.36 requires. | J5.9, J5.36, J5.40 |
| OR-06 | ISS-07 | 6 | **Archiving is blocked while any non-critical pending activity of the term remains.** Nothing is processed after archiving. Payment collection on outstanding balances continues (S2 §4), and controlled adjustments remain the correction path (S5 §5.D). | J5.27, J5.28 |
| OR-07 | ISS-14 | 7 | **Enrolled students who have not been assessed are a critical closing blocker.** Until Registrar enrollment data is available (DEF-11), the close dialog requires a manual confirmation that all enrolled students have been assessed. The confirmation is audited. | J5.25 |
| OR-08 | ISS-09 | 8 | **Dates are calendar dates without time.** Start and End are inclusive. Two ranges overlap when each starts on or before the other's end. A next-day start is adjacent. Timezone is Asia/Manila. Applied to term dates (J5.20, J5.38) and, for consistency, to AY dates (J5.19). | J5.19, J5.20, J5.38 |
| OR-09 | ISS-10 | 9 | **Term dates lock once any associated assessment, billing statement, or payment transaction exists, in any status**, including draft, pending, failed, voided, and reversed. | J5.39 |
| OR-10 | ISS-11 | 10 | (a) Term Name is a separate display label, and semester type is fixed at creation. (b) Description/Remarks is the only other descriptive field. (c) Required to open: AY, semester type, Term Name, Start Date, End Date. | J5.40, J5.41 |
| OR-11 | ISS-21 | 12 | **RBAC assignments** (see D.10). View terms: accounting_admin, accounting_officer. Process pending activities: accounting_officer. Collect on historical billing: cashier, accounting_officer. View centralized balances: accounting_admin, accounting_officer, cashier. Student: own balances through the Student Portal only. mis_admin: none of these. | J5.27, J5.32, J5.35, J5.49 |
| OR-12 | ISS-22 | C1 | **A never-opened Upcoming term may be archived** by Accounting Admin, with a mandatory reason and full audit. The dialog warns that its AY + Semester is retired permanently (J5.9). It then counts as Archived for AY completion and AY archiving. | J5.4, J5.9, J5.28 (extended), J5.36 |
| OR-13 | ISS-23 | C2 | **AY status Active** means at least one term has been opened and the AY is not Completed. This covers the period between semesters when no term is Open. | J5.18 |
| OR-14 | ISS-24 | C3 | **Semester type can be corrected while the term is Upcoming**, with the J5.9 uniqueness recheck. It is fixed once the term is opened. | J5.40, OR-10a |
| **OR-15** | **ISS-26** | **FS-T1 review fix #2** | **Draft Fee Group Versions may be prepared in an Upcoming term.** Draft versions may be created and edited, and Copy Schedule may target, a term that is **Upcoming or Open**. **Activation stays Open-only, and so do assessments.** A Draft generates no billing. Consequences: (a) Drafts are configuration, not financial records, so they do not lock term dates (J5.39, OR-09); (b) changing an Upcoming term's AY or semester type (OR-05, OR-14) leaves its Drafts attached to the same term; (c) when an Upcoming term is archived (OR-12), its Drafts are archived with it; (d) when the term opens, its Drafts stay Drafts until Accounting Admin activates them. | J5.7 rule 6 (amended), OR-01 (amended), J5.39 (clarified), D.2, FS-02 |

**Item 11** (the list of non-critical pending activities, ISS-06) is **DEFERRED** by the owner, to be handled last.

---

# Part B — Decision Traceability Matrix

**Status key:** APPROVED = in force as selected · SUPERSEDED = replaced · RETIRED = withdrawn · REVISED = choice changed by a later revision · PARTIAL / UNAVAILABLE = source incomplete.

| ID | Original approved decision | Current documented rule | Revision status | Source |
|---|---|---|---|---|
| J5.1 | Closure locks configuration and new assessments | Unchanged. Closure is permanent (J5.31) | None | S2 |
| J5.2 | Controlled reopening | Reopening removed | REVISED | S2, S5 |
| J5.3 | Reclosing a reopened term | Moot | SUPERSEDED | S2, S9 |
| J5.4 | No deletion; incorrect or unused terms archivable | No deletion; Closed terms and never-opened Upcoming terms archivable | Partially superseded (J5.28, OR-12) | S2, S9, S14 |
| J5.5 | Accounting Admin archives | Unchanged | None | S2 |
| J5.6 | Restore to previous status | No restoration | SUPERSEDED | S2, S5 |
| J5.7 | Single Open term; versions and assessments in the Open term only | Single Open term unchanged. Drafts allowed in Upcoming or Open; activation and assessments Open only | **Amended (OR-15)** | S3, S15 |
| J5.8 | Close first, then create; no pending state | Create anytime as Upcoming; close before opening the next | Partially superseded (OR-01) | S3, S13 |
| J5.9 | Strict uniqueness; reuse by restore | Uniqueness kept and rechecked on AY or semester change; no reuse | Partially superseded | S3, S9, S13, S14 |
| J5.10 | AY parent record | Lifecycle includes Upcoming | Updated (OR-01) | S3, S13 |
| J5.11 | Automatic AY completion | Rule 5 gone, rule 6 moot; completion per OR-04 | Partially superseded | S3, S9, S13 |
| J5.12 | Manual creation; creation does not open | Creation results in Upcoming | Updated (OR-01) | S4, S13 |
| J5.13 | Create AY anytime | Unchanged | None | S4 |
| J5.14 | Archive AY instead of delete | Archived AY permanent | Updated (OR-03) | S4, S13 |
| J5.15 | Controlled AY restoration | Removed | **REVISED (OR-03)** | S4, S13 |
| J5.16 | AY archivable when all terms Closed or Archived | Also needs at least one term | Updated (OR-04) | S4, S13 |
| J5.17 | AY restoration controls | Moot | **SUPERSEDED (OR-03)** | S4, S13 |
| J5.18 | Derived AY status | All four statuses defined | Updated (OR-04, OR-13) | S4, S13, S14 |
| J5.19 | Mandatory AY dates | Editable only while Upcoming or Active; OR-08 semantics | Updated (OR-04, OR-08) | S4, S13 |
| J5.20 | Mandatory term dates within AY | Extended by J5.38; restricted by J5.39 and OR-09 | None | S4 |
| J5.21 | Date modification with reason, validation, audit | Governs *how* only | Partially superseded (OR-02) | S4, S7, S13 |
| J5.22 | Option A | Unknown | Source needed (ISS-01) | S7 |
| J5.23 | Option A | Unknown | Source needed (ISS-01) | S7 |
| J5.24 | Manual close with validation | Unchanged | Full text needed (ISS-01) | S5 |
| J5.25 | Only critical operations block closing | Adds unassessed students | Updated (OR-07) | S5, S13 |
| J5.26 | Payment concerns block closing | Unchanged | Full text needed (ISS-01) | S5 |
| J5.27 | Non-critical activities continue after closure | Must finish before archiving | Updated (OR-06); list deferred (ISS-06) | S5, S13 |
| J5.28 | Controlled archiving, Closed only | Adds readiness check; never-opened Upcoming terms also archivable | Updated (OR-06, OR-12) | S5, S13, S14 |
| J5.29 | Restore Archived to Closed | No restoration | REVISED | S5 |
| J5.30 | AY restore before term restore | Retired | RETIRED | S5 |
| J5.31 | Permanent closure | Unchanged | None | S5 |
| J5.32 | View-Only | Unchanged. Collection rule in D.4 | None | S5, S6 |
| J5.33 | Status history | Unchanged | None | S6 |
| J5.34 | Permanent retention | Unchanged | None | S6 |
| J5.35 | Search and filter | Filter includes Upcoming | Updated (OR-01) | S6, S13 |
| J5.36 | No deletion; correction mechanism required | Corrections via OR-05 and OR-14; unused terms archived (OR-12) | Updated | S6, S13, S14 |
| J5.37 | Correction while Open | Also while Upcoming | Updated (OR-01) | S6, S13 |
| J5.38 | Strict overlap prevention | OR-08 semantics | Updated (OR-08) | S6, S13 |
| J5.39 | Dates editable before financial records | Governs *when*; any status locks; Drafts do not lock | Confirmed (OR-02, OR-09); clarified (OR-15) | S6, S13, S15 |
| J5.40 | Controlled field editing; AY immutable | AY and semester type changeable while Upcoming; field set defined | Updated (OR-05, OR-10, OR-14) | S6, S13, S14 |
| J5.41 | Accounting Admin opens | Opened from Upcoming; required fields defined | Updated (OR-01, OR-10) | S6, S13 |
| J5.42 | Open before or on Start Date | Unchanged | None | S6 |
| J5.43 | Confirmation summary | Shows Upcoming as current status | Updated (OR-01) | S6, S13 |
| J5.44 | Specific errors on failure | Unchanged | None | S6 |
| J5.45 | Unknown | Unknown | Source needed (ISS-01) | — |
| J5.46 | Unknown | Unknown | Source needed (ISS-01) | — |
| J5.47 | Unknown | Unknown | Source needed (ISS-01) | — |
| J5.48 | Unknown (balances stay with original billing) | PARTIAL | Source needed (ISS-01, ISS-17) | S8, S11 |
| J5.49 | Unknown (centralized balance visibility) | PARTIAL; roles per OR-11 | Source needed (ISS-01, ISS-17) | S8, S11, S13 |
| J5.50 | Option A | Unknown | Source needed (ISS-01) | S7 |

---

# Part C — Documentation Issue Register

**Status values:** OPEN · RESOLVED · DEFERRED · DEPENDENCY.

| ID | Classification | Finding | Status | Resolution or next step |
|---|---|---|---|---|
| ISS-01 | Source unavailable | Rule text missing for J5.22, J5.23, J5.45–J5.47, J5.50. J5.21, J5.48, J5.49 secondhand. J5.24–J5.27 summaries only. Intermediate J5.6/J5.29 revision missing. S9 truncated. | **OPEN** | Owner to supply the original handoffs |
| ISS-02 | Contradiction | J5.21 vs J5.39 on when term dates may change | **RESOLVED** | OR-02 |
| ISS-03 | Contradiction | Initial term status undefined | **RESOLVED** | OR-01 |
| ISS-04 | Contradiction | J5.3, J5.6, J5.9 rule 4, J5.11 rule 5, S2 §3 depended on reopen or restore | **RESOLVED** | S9 §3.1 |
| ISS-05 | Contradiction | J5.4 archiving of incorrect or unused terms vs J5.28 | **RESOLVED** | S9 §6. Remaining gap moved to ISS-22 |
| ISS-06 | Omission | No list of non-critical pending activity types | **DEFERRED** | Owner deferred it to last (item 11). Confirmed again 2026-11-14: archive readiness uses only confirmed checks; the OR-06 pending-activity check is a documented gap (see J5.27) |
| ISS-07 | Owner decision | Archiving vs pending workflows | **RESOLVED** | OR-06 |
| ISS-08 | Omission | No correction path for a term created under the wrong AY | **RESOLVED** | OR-05 |
| ISS-09 | Omission | Date-boundary semantics | **RESOLVED** | OR-08 |
| ISS-10 | Omission | Which record statuses lock dates | **RESOLVED** | OR-09 |
| ISS-11 | Omission | Term field set and required-for-opening fields | **RESOLVED** | OR-10 |
| ISS-12 | Omission | AY status ambiguity; empty AY archivable | **RESOLVED** | OR-04. Remaining Active gap moved to ISS-23 |
| ISS-13 | Owner decision | AY restoration and editability | **RESOLVED** | OR-03, OR-04 |
| ISS-14 | Owner decision | Students not assessed before closing | **RESOLVED** | OR-07. Automatic detection depends on DEF-11 |
| ISS-15 | Dependency | No adjustment workflow exists (S12), yet it is now the only correction path for Closed and Archived terms | **DEPENDENCY** | Must exist before any real term is closed. Billing and Ledger planning |
| ISS-16 | Gap | Collection on Archived terms is confirmed (S2 §4). The as-is balance storage is unverified: older notes describe a trigger that updates the billing balance on payment | **OPEN** | Verify the schema. Balance must be derived (S9 §5.2) |
| ISS-17 | Source unavailable | J5.48 and J5.49 text. S8 reports previous-term balance visibility is missing as-is (TARGET) | **OPEN** | Part of ISS-01 |
| ISS-18 | Contradiction (reported) | The 2026-11-06 Fee Setup document says closing "locks Fee Setup" only | **RESOLVED** | Owner, 2026-11-14: **J5.1 wins.** Closing a term locks Fee Setup configuration **and** new assessments and billing for that term. Payments on outstanding balances continue (D.4). "Close Term locks Fee Setup only" is superseded. Pointer notes were added to the Fee Setup design document, the build plan, and the to-be spec F8 |
| ISS-19 | Omission (reported) | The 2026-11-11 Fee Setup planning report has a term table with Open and Closed only | **OPEN** | Treat as superseded predecessor design |
| ISS-20 | Omission | No J5 API specification and no database-enforcement mechanisms. MariaDB has no native range-exclusion constraint | **OPEN** | Ownership now set by FS-06. Specify after schema inspection |
| ISS-21 | Omission | RBAC for non-Admin roles | **RESOLVED** | OR-11 |
| **ISS-22** | **Omission** | **Unused Upcoming term has no exit.** An Upcoming term that will never be used (for example, a Summer not offered) cannot be deleted (J5.36) or archived (J5.28, Closed only). It keeps its AY from ever becoming Completed or being archived (OR-04). | **RESOLVED** | OR-12 |
| **ISS-23** | **Omission** | **AY status between semesters.** With 1st Closed, 2nd Upcoming, and nothing Open, the AY is not Upcoming (a term was opened), not Completed (a term is Upcoming), and not Active (J5.18 needs an Open term). | **RESOLVED** | OR-13 |
| **ISS-24** | **Contradiction** | **Semester type vs AY correction.** OR-05 lets a wrong AY be fixed while Upcoming, but OR-10a fixes the semester type at creation. A term created as "1st" instead of "2nd" cannot be fixed, and archiving it (if ISS-22 allows) would block that AY + 1st combination forever (J5.9). | **RESOLVED** | OR-14 |
| **ISS-25** | **Contradiction** | **Fee Setup visibility vs OR-11.** FS-08 limits the Fee Setup screens to Accounting Admin, but OR-11 lets accounting_officer view terms. Proposed reading: accounting_officer sees term name and status inside Billing screens, but not the Fee Setup or Term Management screens. | **RESOLVED** | Owner, 2026-11-14: the proposed reading is confirmed. accounting_officer sees term name and status only inside Billing screens, never the Fee Setup tab or Term Management (FS-08, OR-11). Nothing to build now |
| **ISS-26** | **Operational gap (new)** | **Next-term fees could not be prepared in advance.** Under J5.7 rule 6 and OR-01, versions existed only in the Open term, and only one term can be Open. Fees for the next term could be prepared only after the current term closed, and closing a real term waits for ISS-15. Raised by the FS-T1 review (fix #2). | **RESOLVED** | OR-15 |

**Owner decisions C1–C3** (resolved 2026-11-13, all Option A → OR-12, OR-13, OR-14. Kept for history.)

| ID | Question | Options | Recommendation (PROPOSED — not adopted) |
|---|---|---|---|
| C1 (ISS-22) | What happens to an Upcoming term that will never be used? | A: Accounting Admin archives it with a reason. Its AY + Semester can never be reused. B: It may be deleted, because it was never opened and has no records. This is an exception to J5.36. | **A**, consistent with the no-deletion stance. The archive dialog warns that the combination is retired permanently. |
| C2 (ISS-23) | How is the AY status derived between semesters? | A: Active means at least one term has been opened and the AY is not Completed. B: Keep "Active = a term is Open" and add a fifth AY status. | **A**. No new status. Matches what Accounting would expect mid-year. |
| C3 (ISS-24) | Can the semester type be corrected while Upcoming? | A: Yes, like the AY (OR-05), with the J5.9 recheck. Fixed once opened. B: No. Keep OR-10a as written. | **A**. Mistakes are fixed without retiring a combination. |

---

# Part D — Specification Annexes

## D.1 Academic Term Lifecycle

**Lifecycle (S9 §3.1 extended by OR-01):** `UPCOMING → OPEN → CLOSED → ARCHIVED`. There are no reverse transitions, no reopening, no restoration, and no deletion. A never-opened Upcoming term may be archived directly (OR-12).

| Transition | Actor | Conditions | Source |
|---|---|---|---|
| Create → UPCOMING | Accounting Admin | Allowed at any time. AY + Semester unique (J5.9). Dates valid within AY (J5.20) and no overlap (J5.38, OR-08) | J5.12, OR-01 |
| UPCOMING → OPEN | Accounting Admin | Required fields complete (OR-10c). Overlap check passes. No other Open term. Confirmation summary shown. Specific errors on failure. No partial update. Drafts prepared while Upcoming stay Drafts (OR-15) | J5.41–J5.44, OR-15 |
| OPEN → CLOSED | Accounting Admin | Mandatory reason. J5.25 and J5.26 blockers resolved, including unassessed students (OR-07). Permanent | J5.24–J5.26, J5.31 |
| CLOSED → ARCHIVED | Accounting Admin | Mandatory reason. No non-critical pending activity remains (OR-06). Permanent | J5.28 |
| UPCOMING → ARCHIVED | Accounting Admin | Term never opened. Mandatory reason. The dialog warns that the AY + Semester is retired permanently (J5.9). Any Drafts of the term are archived with it (OR-15) | OR-12, OR-15 |

Every other transition is rejected server-side. Relevant rejected attempts are audited (S5 §6).

```mermaid
stateDiagram-v2
    direction LR
    [*] --> Upcoming : Create (Accounting Admin, any time)
    Upcoming --> Open : Open with confirmation (J5.41-J5.44)
    Upcoming --> Archived : Archive unused term with reason (OR-12)
    Open --> Closed : Close with reason after J5.24-J5.26 and OR-07 checks
    Closed --> Archived : Archive with reason when no pending activity remains (OR-06)
    note right of Upcoming : Draft fee versions may be prepared (OR-15).
    note right of Closed : Permanent and View-Only. No reopening.
    note right of Archived : Permanent and View-Only. No restoration.
```

## D.1b Academic Year Lifecycle

| AY status | How it arises | Allowed | Source |
|---|---|---|---|
| Upcoming | No term has ever been opened, including no terms at all | Edit label and dates. Add terms | J5.18, OR-04 |
| Active | At least one term has been opened and the AY is not Completed, including between semesters | Add terms. Edit dates if every term stays inside | J5.18, OR-04, OR-13 |
| Completed | At least one term, and all terms Closed or Archived | View-Only. No new terms. Eligible for archiving | J5.11, OR-04 |
| Archived | Archived explicitly by Accounting Admin with a reason | View-Only. Permanent. No restoration | J5.14, J5.16, OR-03 |

## D.2 Operations Permitted by Term Status

| Operation | Upcoming | Open | Closed | Archived |
|---|---|---|---|---|
| Edit Term Name and Description/Remarks | Yes (OR-01, OR-10) | Yes (J5.37, J5.40) | No | No |
| Edit Start and End Date | Yes (OR-01) | Only before any financial record exists (J5.39, OR-09) | No | No |
| Change AY association | Yes, with J5.9 recheck (OR-05) | No | No | No |
| Change semester type | Yes, with J5.9 recheck (OR-14) | No | No | No |
| Create or edit Draft Fee Group Versions; Copy Schedule target | **Yes (OR-15)** | Yes | No (J5.1) | No |
| Activate Fee Group Versions | No (J5.7 rule 6, OR-15) | Yes | No (J5.1) | No |
| Create new assessments or billing | No | Yes | No (J5.1, J5.32) | No (J5.32) |
| Collect payments on outstanding balances | Not applicable (no billing) | Yes | **Yes** (S2 §4) | **Yes** (S2 §4) |
| Allocate those payments to original billing | Not applicable | Yes | Yes (S9 §5.2) | Yes (S9 §5.2) |
| Controlled financial adjustments | Not applicable | Yes | Yes (J5.31) | Yes (S5 §5.D, OR-06) |
| Process non-critical pending activities | Not applicable | Yes | Yes (J5.27) | No. Must finish before archiving (OR-06) |
| View history and records | Yes | Yes | Yes | Yes |
| Open | Yes (J5.41) | — | No | No |
| Close | No | Yes (J5.24) | — | — |
| Archive | Yes, if never opened (OR-12) | No | Yes (J5.28) | — |
| Reopen, restore, delete | No | No | No | No |

## D.3 Immutable Records vs Operational Workflow Records (J5.27 × J5.32)

| Class | Contents | After Close | After Archive | Source |
|---|---|---|---|---|
| Immutable historical records | Term configuration, original AY and term associations, assessment snapshots, original billing and billed amounts, historical fee breakdowns, posted payments, accepted allocations, financial audit records | Never modified | Never modified | S9 §4.1, J5.32, J5.34 |
| Operational workflow records | Non-critical pending activities (J5.27). Types deferred (ISS-06) | May progress, keeping original term, date, and references | None remain, because archiving requires all to be finished (OR-06) | J5.27, OR-06 |

A workflow that would need a new assessment or billing record under a Closed or Archived term is blocked by J5.32 and must be raised to the owner.

## D.4 Historical Billing and Payment Collection

**Rule:** Collection for outstanding balances remains available for **both Closed and Archived** terms (S2 §4, J5.1). It is not an exception to View-Only, because a payment creates a new record and never edits the historical billing.

The flow, per S9 §5.2: `Original Billing → Payment Transaction → Payment Allocation → Outstanding Balance (derived)`.

1. The original billing record is unchanged: assessment, breakdown, billed amount, AY, term, identifier, and billing date.
2. A new payment transaction is created through the authorized collection process (cashier or accounting_officer, OR-11), dated with its actual transaction date.
3. The allocation references the original billing record.
4. The outstanding balance is derived from the original charge and accepted allocations. It is never written into the original billing.
5. The original term association does not change. No balance is moved to another term, and no duplicate billing is created.
6. The payment and allocation each carry their own audit history.

**Centralized visibility (J5.48 and J5.49, partial):** Balances are viewed across all terms, while each billing keeps its original term. Viewers per OR-11. TARGET, not ACTUAL (ISS-17). **Open:** as-is balance storage (ISS-16).

## D.5 Archiving Behaviour

| Requirement | Status | Source |
|---|---|---|
| Only Closed terms | Established | J5.28, S9 §6 |
| Accounting Admin only, mandatory reason, full audit | Established | J5.5, J5.28 |
| Readiness check: no non-critical pending activity remains | Established | OR-06 |
| Permanent; no restoration, reopening, or deletion | Established | J5.29, J5.32, J5.36 |
| Pending records are never erased, cancelled, or modified by archiving | Established | S9 §4.3 |
| Collection and adjustments continue after archiving | Established | S2 §4, S5 §5.D |
| Archiving a never-opened Upcoming term | Established. The dialog warns that the AY + Semester is retired permanently. Its Drafts are archived with it | OR-12, OR-15 |

## D.6 Date Rules

| Rule | Source |
|---|---|
| Dates are calendar dates without time, inclusive at both ends, in Asia/Manila | OR-08 |
| Two ranges overlap when each starts on or before the other's end. A next-day start is adjacent | OR-08 |
| AY Start and End mandatory, End later than Start, no AY overlap, all terms inside the AY | J5.19 |
| AY dates editable only while Upcoming or Active. While Active, every term must stay inside the new range | OR-04 |
| Term Start and End mandatory, within the AY, End later than Start | J5.20 |
| No term overlap across all terms in every status. Server-side validation | J5.38 |
| Term dates editable while Upcoming. While Open, only until any financial record exists | OR-01, J5.39, OR-09 |
| Draft Fee Group Versions do not lock term dates | OR-15 |
| A date change needs a reason, validation, no overlap, and audit | J5.21, OR-02 |
| Opening does not change the Start Date, and a term may open before it | J5.42 |
| Dates of Closed and Archived terms are preserved | J5.31, J5.38 |

**Date-lock trigger matrix (OR-09)**

| Associated record | Status | Consequence |
|---|---|---|
| Assessment | Any, including draft | Locks term dates |
| Billing statement | Any | Locks term dates |
| Payment transaction | Any, including pending, failed, voided, reversed | Locks term dates |
| Draft Fee Group Version | Draft | Does not lock term dates (OR-15) |

## D.7 Field Inventory

**Academic Term**

| Field | Purpose | Data type | Editable by | When editable | Locked by | Audit | Source |
|---|---|---|---|---|---|---|---|
| Academic Year | Parent AY | Reference | Accounting Admin | Upcoming | Opening | Reason, previous and new values | J5.10, OR-05 |
| Semester type | 1st, 2nd, or Summer | Fixed set of three | Accounting Admin | Upcoming | Opening | Reason, previous and new values | J5.12, OR-10a, OR-14 |
| Term Name | Display label | Text | Accounting Admin | Upcoming, Open | Close | Reason, previous and new values | J5.40, OR-10a |
| Description/Remarks | Descriptive note | Text | Accounting Admin | Upcoming, Open | Close | Reason, previous and new values | OR-10b |
| Start Date, End Date | Term period | Calendar date (OR-08) | Accounting Admin | Upcoming; Open until any financial record exists | Financial record (OR-09); Close | Reason, previous and new values | J5.20, J5.39 |
| Status | Lifecycle | Upcoming, Open, Closed, Archived | System, through Accounting Admin actions only | — | — | Status history | OR-01, J5.33 |
| Status history | Lifecycle trail | System-generated | Nobody | — | Immutable | — | J5.33 |

Required to open: AY, semester type, Term Name, Start Date, End Date (OR-10c).

**Academic Year**

| Field | Editable by | When editable | Source |
|---|---|---|---|
| Label (for example `2026–2027`) | Accounting Admin | Upcoming | OR-04 |
| Start Date, End Date | Accounting Admin | Upcoming; Active if every term stays inside the range | J5.19, OR-04 |
| Status | System (derived), except Archived | — | J5.18, OR-04 |

## D.8 Opening Readiness (J5.41–J5.44)

A term opens **from Upcoming** only. The checks are:
1. Actor is Accounting Admin.
2. Required fields are complete: AY, semester type, Term Name, Start Date, End Date.
3. Dates are valid and inside the AY.
4. The overlap check passes (OR-08 semantics).
5. No other term is Open.
6. The confirmation summary (J5.43) is shown and explicitly confirmed.
7. Any failure shows specific messages naming the conflicting terms and fields.
8. The status change is atomic, with no partial update.
9. Failed attempts are audited, and system errors never change the status.

Opening does not activate any Draft Fee Group Version (OR-15).

## D.9 Audit Structure

| Category | Events | Source |
|---|---|---|
| A. Lifecycle | AY creation and archive; term creation (Upcoming), opening, closure (including the OR-07 manual confirmation), archiving; failed openings; blocked closings and archivings | S4 §4, S5 §6, J5.44, OR-06, OR-07 |
| B. Configuration | AY label and date changes; term AY change while Upcoming; term name, remarks, and date changes | S4 §4, J5.37, J5.39, OR-04, OR-05 |
| C. Operational workflow | Processing of pending activities after closure | J5.27. Event fields not established |
| D. Financial | Adjustments affecting historical records; payments and allocations on historical billing | S5 §6, S9 §5.2 |
| E. Authorization failures | Rejected transitions and unauthorized attempts | S5 §6 |

**Established fields:** acting user, action, affected record, timestamp, reason where required, previous and new status, previous and new values.
**Candidate fields not established by J5:** event ID, actor role, request/correlation ID, outcome. The Project instructions (§3) require correlation IDs in logging.
**Removed:** AY restoration and term reopen or restore events (OR-03, J5.2, J5.29).
**Integrity:** never edited or deleted; permanent retention (J5.33, J5.34).

## D.10 RBAC Matrix

Legend: ✔ granted · ✘ not granted · own = own records only. Sources: S4 §2, J5.41, OR-11.

| Action | accounting_admin | accounting_officer | cashier | mis_admin | student |
|---|---|---|---|---|---|
| Create, edit, archive Academic Year | ✔ | ✘ | ✘ | ✘ | ✘ |
| Create and configure Academic Term | ✔ | ✘ | ✘ | ✘ | ✘ |
| Open, close, archive term | ✔ | ✘ | ✘ | ✘ | ✘ |
| View terms (all statuses) | ✔ | ✔ | ✘ | ✘ | ✘ |
| Process non-critical pending activities | ✘ | ✔ | ✘ | ✘ | ✘ |
| Collect payment against historical billing | ✘ | ✔ | ✔ | ✘ | ✘ |
| View centralized outstanding balances | ✔ | ✔ | ✔ | ✘ | own, through the Student Portal |

**ISS-25 resolved (owner, 2026-11-14):** The accounting_officer "View terms" right (OR-11) means seeing term name and status inside Billing screens only. The Fee Setup tab and Term Management screens are Accounting Admin only (FS-08). Nothing to build now.

**Server-side validation on every state-changing request:**
- authenticated identity and permission (Project §6);
- current status and permitted transition (S5 §5.B);
- date rules (J5.38, OR-08, OR-09);
- single Open term, including under concurrent requests (J5.7 rule 7);
- record immutability (S5 §5.B);
- financial ownership (Project §5);
- no partial updates (J5.44).

Hiding or disabling a UI control is never sufficient.

## D.11 API and Database Integrity

**Ownership (FS-06):** Academic Year and Term records belong to the AY & Term module of the Fee Catalogue & Policy service. Billing and other services read term status through a published contract and never write term data.

**API:** No approved J5 API specification exists (ISS-20). The required operations are: create AY; edit AY; archive AY; create term; update Upcoming or Open configuration; open; close; archive; retrieve terms and history; retrieve centralized balances; collect against original billing. **No endpoints are defined here.**

**Database integrity:**

| # | Requirement | Required by | Mechanism |
|---|---|---|---|
| 1 | One Open term, including under concurrency | J5.7 rule 7 | Not specified (ISS-20) |
| 2 | No overlapping dates (OR-08 semantics) | J5.38 | MariaDB has no range-exclusion constraint. Needs validation inside a transaction that serializes term writes. Not specified |
| 3 | Valid transitions, forward only | OR-01, S9 §3.1 | Not specified |
| 4 | Status domain: Upcoming, Open, Closed, Archived | OR-01 | Not specified |
| 5 | AY + Semester unique, including on AY change | J5.9, OR-05 | Not specified |
| 6 | Permanent retention; no cascade deletion; no manual deletion | J5.34, J5.36, S5 §5.C | Not specified |
| 7 | Original term association of billing; immutable billing | S9 §5.1, Project invariant 8 | Not specified |
| 8 | Allocations reference original billing; balance derived | S9 §5.2, Project invariant 5 | Not specified (ISS-16) |
| 9 | Date lock once any financial record exists | J5.39, OR-09 | Not specified |
| 10 | Audit-history retention | J5.33, J5.34 | Not specified |
| 11 | No partial updates | J5.44 | Transactions. Not specified in detail |

**ACTUAL, as reported by S8 and not independently verified:** the as-is system has no term entity, and stores AY and semester as fields.

## D.12 Cross-Document Consistency Check (S9 §14)

| Document area | Required consistency | Result |
|---|---|---|
| J5 decision register | Preserves all decisions and history | **PASS** for 41. **BLOCKED** for 9 (ISS-01) |
| Owner resolutions | Recorded with affected decisions | **PASS** (OR-01–OR-15) |
| Academic Year Management | Consistent with OR-03, OR-04, OR-13 | **PASS** |
| Academic Term Management | Lifecycle and date rules | **PASS** |
| Fee Setup | Term-based configuration restrictions | **PASS** (J5.1; ISS-18 resolved by the owner 2026-11-14) |
| Billing | Original snapshots immutable | **PASS** (S9 §5.1) |
| Payment Collection | Historical billing collectible through new transactions | **PASS** (S2 §4, D.4) |
| AR Management | Historical balances visible | **BLOCKED** (ISS-17) |
| BPMN/BPA | Matches approved behaviour | **BLOCKED**. Not accessible |
| RBAC | Correct authority | **PASS** (OR-11; ISS-25 resolved 2026-11-14) |
| API specification | Server-side enforcement | **BLOCKED** (ISS-20) |
| Database specification | Integrity and retention | **BLOCKED** (ISS-20) |
| Audit specification | Complete traceability | **PASS** for established fields |

All results are document-review results. Implementation status for every item is **NOT TESTED**.

---

## Revision History

| Revision | Date | Change |
|---|---|---|
| 1 | 2026-11-12 | Consolidated J5.1–J5.50, traceability matrix, issue register ISS-01–ISS-21, specification annexes |
| 2 | 2026-11-12 | Recorded owner resolutions OR-01–OR-11. Resolved ISS-02, -03, -07, -08, -09, -10, -11, -12, -13, -14, -21. Deferred ISS-06. Added ISS-22, -23, -24 with decisions C1–C3. Lifecycle now `UPCOMING → OPEN → CLOSED → ARCHIVED`. AY restoration removed |
| 3 | 2026-11-13 | Recorded OR-12–OR-14 (C1–C3, all Option A). Resolved ISS-22, -23, -24. Added ISS-25. Never-opened Upcoming terms are archivable; AY Active defined; semester type correctable while Upcoming |
| 4 | 2026-11-13 | Recorded OR-15: Draft Fee Group Versions may be prepared in an Upcoming term; activation and assessments stay Open-only. Added and resolved ISS-26. Amended J5.7 rule 6 and OR-01; clarified J5.39; updated D.1, D.2, D.5, D.6, D.8 |
| 5 | 2026-11-14 | Owner resolved ISS-18: J5.1 wins. Closing a term locks Fee Setup configuration and new assessments and billing for that term. Collection on outstanding balances continues (D.4). D.12 Fee Setup row changed from BLOCKED to PASS. Repository-only revision; the Project copy is not updated |
| 6 | 2026-11-14 | Owner resolved ISS-25 (accounting_officer: term name and status in Billing screens only, never the Fee Setup tab). Archive Academic Year placed in the Academic Terms tab (J5.16). ISS-06 stays deferred; archive readiness uses only confirmed checks, and the OR-06 gap is documented (J5.27, ISS-06). Repository-only revision |
