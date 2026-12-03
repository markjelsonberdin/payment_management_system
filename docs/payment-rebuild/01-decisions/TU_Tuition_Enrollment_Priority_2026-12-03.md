# Decision Record TU — Tuition in Enrollment Priority and Units Source

| Field | Value |
|---|---|
| Date | 2026-12-03 |
| Decided by | Owner (Jay), from the school's current practice (tuition per unit; Miscellaneous paid first) |
| Supersedes | **FS-09 rule 10** ("Enrollment priority excludes tuition"), **SPEC-20 B-10**, **SPEC-30 L-9** (tuition-excluded part) and **AC-30.10**, the SPEC-20 §5.3 note "this ₱609 is paid later through selected items" |
| Unchanged | FS-09 rules 1–9 (tuition = billable units × rate; rate set by Accounting Admin; EJA grant line up to ₱10,500, student pays only the excess; tuition and EJA ship together); rule 11 (enrollment payments at the Cashier only); the ₱1,000 enrollment minimum (B2-4); online amount exact (rule 15) |
| Status | TU-1 to TU-4 **APPROVED** (TU-2 = A, 10:45). Units = lecture + lab (owner, 2026-12-03) |

## TU-1 — Tuition is part of enrollment priority (APPROVED)

At enrollment (Cashier), the payment fills the enrollment items in **Fee Group priority order** (FS-05), then breakdown order. Miscellaneous is paid first because Accounting Admin gives it the highest priority. Tuition (the student's share after EJA) comes after it, with the other pending enrollment fees, in priority order. There is **no exclusion**: tuition is an ordinary group with a lower priority. The ₱1,000 enrollment minimum scope includes the tuition share.

## TU-2 — Billings made by the old system (APPROVED: A)

Question: do enrollment-priority payments on **old-system billings** (items with a legacy `fee_categories` id, no schedule snapshot) also include tuition?

- Past allocations never change in either option (posted records are append-only).
- Old-system tuition items may hold the **full** tuition with **no EJA grant line**. Including them could direct a student's money to tuition that EJA should cover.
- **Decision A (APPROVED 2026-12-03):** keep the old exclusion (legacy tuition category) for old-system items only; every billing made by the new system follows TU-1. The exception ends by itself as old terms are settled.

## TU-3 — How tuition is identified (APPROVED)

- Allocation no longer uses the "Not included in enrollment priority" flag (TU-1).
- Until FS-T16, the flag stays **checked on the Tuition group** and is used only as the tuition marker by the billing writer (it skips tuition until units exist). Accounting Admin must not uncheck it.
- FS-T16 adds a proper **"Per unit"** calculation basis for the tuition breakdown (CLAUDE.md §8 "Calculation Basis"), replaces the marker, and removes or renames the flag.
- Tuition is billed only after the units integration exists (FS-09 rule 3, DEF-11).

## TU-4 — Units come per student from the Registrar's enrollment record (APPROVED)

- Billable units are the **student's actual enrolled units for the term**, including back subjects, as listed in the Registrar's enrollment record (the subjects the student is enrolled in). The curriculum defines each subject's units per program and year level; it is not used as an assumed total for a student (CLAUDE.md §9).
- The PMS consumes the units through an approved Registrar contract (DEF-11); it never encodes or edits units.
- **Lecture + lab units both count** (owner, 2026-12-03). This closes the FS-09 open item "lecture + lab vs lab only".
- Still open: whether the Registrar contract sends a total per student-term or the subject list (decided with SPEC-90).

## Effect on tasks

| Task | Change |
|---|---|
| FS-T14 | Enrollment priority includes schedule tuition (TU-1); allocation stops using the flag; old-system items keep the legacy exclusion (TU-2 = A). Scope rev 3, handoff rev 2 |
| FS-T16 | Per-unit basis, units contract (TU-4), EJA line, removal of the flag (TU-3) |
| Specs | FS-09 rule 10, SPEC-20 B-10 and §5.3, SPEC-30 L-9 and AC-30.10 get a "superseded by TU-1 (2026-12-03)" note |
| CRAD / Registrar contract | Add "enrolled units per student per term (with subjects)" to the inbound Registrar contract (SPEC-90) |
