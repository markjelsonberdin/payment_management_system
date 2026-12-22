> **2026-12-20 Business Rules Alignment Notice:** This file is preserved as the historical technical decision register for `FS-01` through `FS-09`. For authoritative business rules, hierarchy terminology (`Academic Year + Semester -> Fee Category -> Fee Group -> Fee Type -> Fee Version`), Non-Academic Fee Groups (`Miscellaneous`, `Supplementary`, `Laboratory Fee`, `RFID Fee`, `SSC Membership`), and role boundaries (Accounting Admin exclusively manages and activates Fee Versions; `accounting_manager` approves Bulk Billing under OR-05), refer to [`docs/sms2-fee-setup-specification.md`](../../sms2-fee-setup-specification.md) and [`docs/accounting-authority-and-rbac-decisions.md`](../../accounting-authority-and-rbac-decisions.md). Where earlier wording in this file conflicts with the 2026-12-20 Master Specification, the Master Specification governs.

# SMS2 Payment Management System
# Fee Setup Decisions (FS-01 to FS-09)

| Field | Value |
|---|---|
| Document type | Decision record |
| Date | 2026-11-12 (FS-09 added 2026-11-13; reconciled with earlier repository decisions 2026-11-13; FS-02 amended by J5 OR-15 2026-11-13; FS-09 rule 3 revised 2026-11-13: units out of Payment scope) |
| Decision authority | Project owner. FS-01 to FS-06 answer decision-list items 13–18 (2026-11-12). FS-07 and FS-08 answer two UI questions (2026-11-13). FS-09 records owner answers to FS-T1 OD-12 and OD-13, the client's tuition statement, and the owner's clarification of payment channels and cashier overpayment (2026-11-13). The reconciliation section records the owner's choices on six conflicts with earlier repository decisions (2026-11-13). All are **APPROVED** except the items marked open. |
| Scope | Fee Setup configuration: catalogue, versions, behaviour, amounts, allocation, ownership. Documentation only; nothing implemented. |
| Current build focus | **Fee Setup only (FS-T2 to FS-T10).** Billing and Registrar hand-off (FS-T11 onward) are set aside by the owner (2026-11-13). Billing-side rules below are recorded so Fee Setup does not block them later. |
| Governance | G0: NO-GO, P1: UNAUTHORIZED. Unchanged. |
| Source of truth | **This repository file** (`docs/payment-rebuild/01-decisions/`). The Project copy (`decisions/Fee_Setup_Decisions_FS-01_FS-06.md`) mirrors it. Where the two differ, the repository wins after owner review. |
| Related | `J5_Master_Register_J5.1-J5.50.md` in this folder, Revision 6 (Academic Year and Term rules, including OR-01–OR-15) |

## Established Context

These earlier decisions frame FS-01 to FS-06 and are not changed by them:

- **J1 (hierarchy):**
  - Fee Category (fixed: Academic, Non-Academic) → Fee Group → Fee Breakdown.
  - There is no category CRUD.
  - The group total is system-computed.
- **J2 (applicability):**
  - Group-level setting.
  - A breakdown may narrow it but never expand it.
  - Inapplicable breakdowns are excluded at assessment.
  - The dimensions are program and year level (FS-07).
- **J3 (pricing):** One amount per breakdown per Fee Group Version. No program-specific pricing. (Refined for rate-based tuition by FS-09.)
- **J4 (behaviour):** All breakdowns are mandatory. Behaviour is Standard (default) or One-Time. **J4 supersedes fee-setup-r1 D1 (2026-11-08, Required/Optional)**; see the reconciliation section.
- **J5.7 rule 6, as amended by OR-15:** Draft Fee Group Versions may be prepared in an Upcoming or Open term. Activation of versions, and assessments, happen in the Open term only.

---

## FS-01 — Fee Group and Fee Breakdown Lifecycle

**Decision:** Option A. Groups and breakdowns may be created, renamed, archived, and restored by Accounting Admin, with limits. Categories stay fixed (J1). **Supersedes the 2026-11-04 rule that groups are fixed and changeable only by a developer or MIS.**

**Why:** the client confirmed that groups change over time (earlier terms used only "Misc." and "Other fees"; Supplementary and Departmental are newer). Group changes are fee policy, which Accounting Admin owns (FS-08).

**Rules:**
1. Only Accounting Admin performs these actions, including **creating a new Fee Group** under one of the two fixed categories. Each action needs a mandatory reason and is fully audited.
2. **Rename** affects future versions only. Historical versions and billing keep their snapshot names.
3. **Archive** removes the item from use in new Draft versions. Existing versions and billing are untouched.
4. **Restore** makes the item available again in future Draft versions only. It is never re-added automatically to any Active or historical version.
5. Restore is blocked if another non-archived item already uses the same name.
6. No historical version or billing record changes as a result of any of these actions.

**Why restore is allowed here, unlike Academic Terms:** a catalogue identity (for example "RFID Validation") is not a historical record. History lives in versions and billing snapshots. Restoring keeps the same identity, so reports can follow the item across years.

## FS-02 — Fee Group Version Lifecycle and Copy Schedule

**Decision:** Option A. The proposed lifecycle and copy rules are approved. **Amended 2026-11-13 by J5 OR-15** (Drafts may be prepared in an Upcoming term).

**Version lifecycle:** `Draft → Active → Superseded / Archived`

1. **Draft versions may be created and edited for an Upcoming or Open term. A version is activated only in the Open term** (J5.7 rule 6 as amended by OR-15). This lets Accounting Admin prepare next-term fees while the current term is still running.
2. A Draft can be edited. An Active version is immutable.
3. To change an Active version, duplicate it into a new Draft and activate that Draft. Activation makes the previous version Superseded.
4. Superseded and Archived versions are terminal. There is no restoration.
5. No version is ever hard-deleted.
6. **Activation never generates or reprices student billing.** Already-billed students keep the amounts in their snapshots. Moving an already-billed student to a new price is a **separate, explicit, append-only adjustment** (Release 2, ISS-15), recorded beside the original billing; the snapshot is never edited. This is compatible with the 2026-11-04 decision that billed students follow a new price through immutable adjustments.
7. A Closed term's versions are locked (J5.1).
8. **Drafts in an Upcoming term** (OR-15): they generate no billing and do not lock term dates; they stay attached to the term if its AY or semester type is corrected; they are archived with the term if the term is archived unused (OR-12); and they stay Drafts when the term opens, until Accounting Admin activates them.

**Copy Schedule:**
1. The source may be any Closed or Archived term, read View-Only. **The default source offered is the same semester of the previous academic year** (for example, 2nd Sem 2025-2026 → 2nd Sem 2026-2027), so that fees charged only in one semester (FS-03 rule 3) are not copied into the wrong semester. Accounting Admin may pick another source.
2. **The target is an Upcoming or Open term** (OR-15).
3. The Active versions of the source are copied as **Drafts**, including breakdowns, amounts, behaviour, and applicability.
4. Nothing is activated automatically.
5. A group that already has a version in the target term is skipped and reported.
6. A breakdown that is archived in the catalogue (FS-01) is skipped, with a warning.
7. The source term is never modified.

Copy Schedule is how fee configuration from earlier terms is reused (see OR-03).

## FS-03 — One-Time Fee Scope

**Decision:** Option A. A One-Time breakdown is charged **once per student, over the student's whole time at the school**.

**Rules:**
1. "Already charged" is determined by breakdown identity (catalogue ID), never by fee name.
2. Assessment retries are idempotent per student and breakdown, so a retry never produces a second charge.
3. A fee that recurs every academic year is not One-Time. It is configured as a Standard breakdown in the 1st Semester schedule only.

**Open details:**
- Whether a One-Time charge that was later reversed may be assessed again. To be defined with the adjustment workflow (ISS-15).
- **Mid-year transferees:** a student who first enrolls in a 2nd Semester never meets the 1st-Semester-only annual fee under rule 3. How the client charges annual fees to these students is to be asked.

## FS-04 — Zero-Amount Breakdowns

**Decision:** Option A. A ₱0 breakdown is **not allowed**. Every configured breakdown amount must be greater than zero.

**How the cases that might seem to need ₱0 are handled instead:**
- **Not applicable to a student:** excluded through applicability (J2).
- **Waived for a student:** handled at student level in Billing.
- **Covered by a sponsor such as EJA Foundation:** handled by the Billing grant line (FS-09).

Fee configuration and student-specific financial treatment stay separate.

## FS-05 — Allocation Priority for Partial Payments

**Decision:** Option A.

**Rules:**
1. Outstanding balances of the **oldest term are paid first**.
2. Within a term, payment goes by **Fee Group priority**.
3. Within a group, it goes by **breakdown order**.
4. Both the priority and the order are configured in the catalogue.

**Pending data:** the actual group priority and breakdown order must come from Accounting. The legacy sequence "Miscellaneous → RFID → SSC" can be expressed as the Miscellaneous group ahead of the Supplementary group, with RFID before SSC inside Supplementary.

**Note:** Every breakdown always belongs to a group (J1), so a breakdown can never be left without an allocation priority. This addresses the legacy NULL-category defect found in the 2026-11-04 audit.

**See FS-09** for when this priority order is used, and how tuition is excluded from it.

## FS-06 — Ownership

**Decision:** Option A. One **Fee Catalogue & Policy service**, with three internally separated modules:

| Module | Owns |
|---|---|
| Academic Year & Term | AY and term records, lifecycle, and status history (J5) |
| Fee Catalogue | Fixed categories, Fee Groups, Fee Breakdowns, priorities and order (FS-01, FS-05) |
| Fee Schedule Versions | Term-specific Fee Group Versions, applicability, amounts, behaviour, and Copy Schedule (FS-02 to FS-04) |

**Rules:**
1. Each module owns its own tables. One module writes to another only through that module's service layer.
2. Billing & Assessment reads the published Active schedule and the term status through a contract, and keeps its own billing snapshots.
3. Billing never writes back to Fee Setup.
4. Payment Management owns payments and allocations.

**Rationale:** All three modules have the same owner (Accounting Admin). Versions reference breakdowns directly, and activation must be one transaction. Splitting them into separate services would add distributed complexity with no benefit.

## FS-07 — Applicability Dimensions

**Decision:** Option A. Applicability has **two dimensions: program and year level**. This extends J2, which named program only.

**Rules:**
1. Each Fee Group Version sets its applicability on both dimensions. **There is no default.** Accounting Admin must choose explicitly for each dimension, either specific values or "All". A blank selection never means All. (Revised 2026-11-13; restores the 2026-11-04 rule, because a forgotten setting could overcharge the whole school.)
2. The activation confirmation shows the applicability in plain words, for example "Applies to: All programs, All year levels".
3. A breakdown may narrow either dimension, but never beyond its group (J2).
4. At assessment, a breakdown is excluded when the student's program or year level does not match.
5. Applicability is saved per version, and Copy Schedule carries it over (FS-02).

## FS-08 — Fee Setup Visibility

**Decision:** Option B. The Fee Setup screens are visible to **Accounting Admin only**.

**Rules:**
1. AY & Term Management, Fee Catalogue, and Fee Schedule screens are Accounting Admin only. No read-only mode is needed in the UI.
2. Other roles see fee information only inside their own modules, for example billing snapshots in Billing.
3. **Resolved 2026-11-14 (J5 ISS-25):** accounting_officer sees term name and status only inside Billing screens, never the Fee Setup tab (OR-11 read with FS-08). Nothing to build now.

## FS-09 — Tuition Computation, EJA Foundation Coverage, Enrollment Priority, and Payment Channels

**Decision date:** 2026-11-13. **Sources:** project owner answers to FS-T1 OD-12 and OD-13, the client's statement on tuition computation (Accounting, shared by the owner the same day), the owner's clarification of payment channels and cashier overpayment, the reconciliation with earlier repository decisions (2026-11-06 and 2026-11-08 on EJA), and the owner's scope ruling that units belong to curriculum, outside the Payment system.

**Client statement (summary):** tuition is ₱529 per unit but is not normally visible because the EJA Foundation offsets it. On the latest COR, when the computed tuition exceeds ₱10,500, the student pays the excess. That excess is the only tuition the student pays. Earlier terms used only "Misc." and "Other fees"; Supplementary and Departmental are newer groupings.

**Tuition and EJA:**
1. **Computation.** Tuition = billable units × tuition rate per unit. The rate (currently ₱529) is entered by Accounting Admin in Fee Setup; it is never hardcoded or seeded.
2. **Units are whole numbers.** No fractional units, so no rounding rule is needed.
3. **Units are outside the Payment system's scope.** Units come from curriculum and enrollment, which the Registrar owns. The Payment system never creates, encodes, edits, or decides which units count (lecture, lab, or both); it only **consumes** the billable units the Registrar provides through an approved contract (DEF-11). **Until that contract exists, tuition is not assessed.** Other fees are assessed normally. *(Revised 2026-11-13. Replaces the earlier "Accounting Officer encodes units from the COR" rule and supersedes FS-T1 OD-5's "Fixed amount for now". Consistent with CLAUDE.md §9.)*
4. **EJA coverage.** EJA Foundation covers **tuition only**, up to **₱10,500 per student per semester**, for all students. The cap is configuration, not code.
5. **Where coverage lives.** EJA is a **built-in Tuition rule** that produces an **automatic grant line in Billing** for each student's tuition, equal to the smaller of the tuition amount and the cap. This follows the earlier repository decisions (2026-11-06, 2026-11-08). Scholarship/Discount stays out of scope.
6. **Cap snapshot.** The cap in force is snapshotted on each billing, so a later change to the cap never changes an existing billing.
7. **Student share.** The student pays only the tuition above the cap. Example: 21 units × ₱529 = ₱11,109 → EJA grant ₱10,500, student ₱609.
8. **Release together.** Tuition billing and the EJA grant line ship in the same release. Tuition must never be billed without the grant line.
9. **J3 refinement.** For tuition, the breakdown amount is a rate per unit, not a fixed amount.

**Consequence of rule 3:** until the Registrar provides units, the system does not bill tuition excess. Most students owe no tuition (EJA covers up to ₱10,500, about 19 units); only students above the cap are affected.

**Allocation and payment channels:**
10. **Enrollment priority excludes tuition.** A Fee Group flag, `excluded_from_enrollment_priority`, is set on the Tuition group and snapshotted on each billing item. It replaces the legacy `category_id = 1` checks. Enrollment-priority allocation never reaches tuition.
    **Superseded by TU-1 (2026-12-03).** Schedule tuition participates in enrollment priority and its minimum-payment scope, in Fee Group order. TU-2 keeps the exclusion for legacy category-1 items only. TU-3 leaves the flag as a billing-writer marker until FS-T16; allocation never reads it. See [TU decision record](TU_Tuition_Enrollment_Priority_2026-12-03.md).
11. **Enrollment payments are face to face at the Cashier only.** At enrollment, the amount the student pays is allocated by enrollment priority (FS-05 order, tuition excluded).
12. **Cashier overpayment.** This rule covers only **cash handed to the cashier beyond what the student wants to pay**. The cashier accepts only the amount the student wants to pay. Only when the cash handed over is more than that does the cashier ask the student: **credit or change**. The student always decides.
    - **Credit** means the excess is applied **immediately, in the same transaction**, to other outstanding items the student chooses (usually Miscellaneous; tuition excess is also allowed). Nothing is held for a later transaction; there is **no stored credit balance from cashier overpayment**.
    - **Change** means the excess is returned to the student.
    - The accepted payment always equals the total allocated in that transaction and never exceeds the student's outstanding balance. The Payment backend enforces this.
13. **Cashier payments after enrollment.** The student chooses which items to pay.
14. **Online payment (PayMongo) is post-enrollment only.** It is available only through the Student Portal account, which the school issues after official enrollment. There the student sees the SOA, payment history and payment concerns, and chooses which items to pay, including the tuition excess.
15. **Online amount is exact.** An online payment must equal the outstanding balance of the selected items: never more, never less, and never enrollment-priority allocation. A student who can pay only part selects fewer items. The Payment backend enforces this; the Student Portal's UI is not trusted.

**Credit from price corrections (not cashier overpayment):** the 2026-11-04 rule, under which a student who overpaid because a fee price was later lowered gets a credit toward the next billing, **remains approved but is deferred to the adjustment workflow (ISS-15)**. It is not built with Fee Setup. When built, it is the only source of a stored student credit.

**CLOSED by TU-4 (2026-12-03): lecture + lab units both count.** Use the student's actual enrolled units from the Registrar; no assumed curriculum total. The earlier rule-3 wording about which units count is superseded on this point only. The total-versus-subject-list contract shape remains with DEF-11 / SPEC-90.

**Open:**
- Whether the EJA cap also applies to a Summer term, and at what amount (client).
- Where the EJA cap value is configured: on the Fee Setup screen (with the tuition rate) or in Billing. To be decided with the Billing work (FS-T11 onward).

---

## Reconciliation with Earlier Repository Decisions (2026-11-13)

Six conflicts were found between this record and earlier approved decisions in the repository. The owner chose:

| # | Conflict | Owner choice | Where recorded |
|---|---|---|---|
| 1 | J4 "all mandatory" vs 2026-11-08 fee-setup-r1 D1 (Required/Optional, already in code) | **J4 wins.** Optional is removed from the new editor (FS-T10). Legacy Optional data stays frozen (OD-1). | Established Context (J4) |
| 2 | FS-09 "no stored credit" vs 2026-11-04 credit when a fee price is lowered | **Both stand; they cover different cases.** FS-09 covers cashier overpayment only. The 2026-11-04 rule is deferred to ISS-15. | FS-09 rule 12 and the price-correction note |
| 3 | FS-02 "keep snapshots" vs 2026-11-04 repricing through immutable adjustments (Release 2) | **Compatible.** Activation never reprices; repricing is a separate append-only adjustment. | FS-02 rule 6 |
| 4 | FS-09 EJA in Scholarship/Discount vs 2026-11-06 built-in Tuition rule and 2026-11-08 automatic grant line in Billing | **The earlier decisions win.** EJA is a built-in Tuition rule with an automatic Billing grant line. | FS-09 rule 5 |
| 5 | FS-07 default All vs 2026-11-04 required choice, no default | **No default.** Explicit choice required. | FS-07 rule 1 |
| 6 | FS-01 Accounting Admin manages groups vs 2026-11-04 fixed groups, developer or MIS only | **Accounting Admin manages groups, including creating new ones.** Categories stay fixed. | FS-01 |

Additional owner choices from the same review: tuition and EJA released together (rule 8); cap snapshotted (rule 6); online amount exact (rule 15); Copy Schedule default source is the same semester of the previous AY (FS-02).

**Also on 2026-11-13:**
- **J5 OR-15:** Draft Fee Group Versions may be prepared in an Upcoming term; activation stays Open-only (FS-02 rules 1 and 8, Copy Schedule rule 2).
- **Units out of scope:** the Payment system only consumes Registrar units; tuition is not assessed until they are available (FS-09 rule 3). This withdraws the same-day choice of Accounting Officer COR encoding.

**Where the earlier decisions are recorded** (each now carries a 2026-11-13 pointer note to this file; none was deleted or rewritten):

| Earlier record | Location |
|---|---|
| Fee Setup build plan v3 (decision register; row 7 is the Required/Optional decision called "fee-setup-r1 D1" above) | `C:\Users\Jay\.claude\plans\create-a-proper-plan-typed-summit.md` (outside the repository) |
| Fee Setup rework design v3.5 (2026-11-04 rules on groups, applicability, credit, payment order) | `D:\SMS2_Work\fee-setup-rework-design.md` (outside the repository) |
| Fee Setup and Student Billing to-be specification v1 (2026-11-08 Required/Optional, EJA grant line) | `D:\SMS2_Work\fee-setup-student-billing-to-be-spec.md` (outside the repository) |
| Project instructions §8 (Required Status) | `CLAUDE.md` |

---

## Still Pending for Fee Setup

| Item | Needed from |
|---|---|
| Actual Fee Group priority and breakdown order (FS-05) | Accounting |
| Fee data for the real groups and breakdowns: names, amounts, applicability | Accounting |
| EJA cap for Summer terms (FS-09) | Client |
| How annual fees are charged to mid-year transferees (FS-03) | Client |
| Reversal semantics for One-Time charges (FS-03) | To be decided with the adjustment workflow (ISS-15) |
| List of non-critical pending activities (J5 ISS-06) | Owner, deferred to last |
| ~~Confirm the reading of term visibility for accounting_officer (J5 ISS-25)~~ **Resolved 2026-11-14** | Owner |
