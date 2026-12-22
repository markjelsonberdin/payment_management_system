# FS-T12 Review: Two Checks and One Accounting Item (Report)

| Field | Value |
|---|---|
| Date | 2026-11-17 |
| Authorization | Owner review of FS-T12, 2026-11-17. FS-T12 is **not approved yet**. This task is a report only: no schema change, no data change. |
| Branch | `fee-setup/fs-t12-migration-c` (on top of `58a557d`) |
| Approved as-is by the owner | Items 2, 3, and 4 of `FS-T12_MIGRATION_C_REPORT.md` §2: new rules cover new-schedule rows only; student and term copies on items; no FK to the AY & Term or Fee Catalogue tables |
| Still open | §2 item 1 (what counts as an "assessment billing"; see check 1) and item 5 (triggers) |
| Server used | MariaDB 10.4.32 (XAMPP), local `pms_payment_db` (read-only queries) and `pms_payment_db_test` (probe, rolled back) |

## Check 1: student-terms with both an Enrollment and an Assessment billing

### Count

| Database | Billings | Student-terms with both Enrollment and Assessment | Student-terms with 2 or more billings of any type |
|---|---|---|---|
| `pms_payment_db` (dev) | 3 (2 Enrollment, 1 Assessment), all 2026-2027 1st semester | **0** | **0** |
| `pms_payment_db_test` | 0 | **0** | **0** |

The 11.8.8 dev database holds the same rows. Its FS-T12 baseline count and checksum are identical to the 10.4 one.

### How the legacy flow worked

There was no "downpayment billing, then an assessment billing" flow. The legacy flow kept **one billing per student-term** and added later fees to it.

1. **Manual "Generate Billing" form.** This was `student-billing-invoicing.php` until commit `5d6b6cd` (2026-10-03), which removed it.
   - Staff picked a billing type (Enrollment, Assessment, or Adjustment) and the fees.
   - If the student already had **any** billing for that AY and semester, the fees were **appended** to it (`BillingService::appendFeesToBilling`). The chosen type only set each new item's `source_context`.
   - A new billing was created only when the term had none.
2. **Bulk fee campaigns** (`FeeBillingWorkflow::assign`) append to the student's latest billing of the same term, or create an `Assessment` billing if there is none.
3. **The managed assessment writer** (`ManagedStandardAssessmentWriter`) creates `Assessment` billings only. It refuses with `REVIEW_REQUIRED_LEGACY_TERM_BILLING` when the student-term already has a legacy billing.
4. **No code today creates an `Enrollment` billing.** The two Enrollment billings in dev came from the old manual form.

The dev data shows the same pattern:

| Billing | Header type | Items by `source_context` |
|---|---|---|
| 1 (student 850) | Enrollment | 24 Enrollment Assessment, 17 Assessment, 1 Enrollment |
| 3 (student 884) | Enrollment | 19 Enrollment Assessment, 9 Assessment, 1 Enrollment |
| 4 (student 909) | Assessment | 18 Enrollment Assessment, 4 Assessment |

The header type only records what was created first. Billing 4 is an "Assessment" billing that carries 18 enrollment-time items.

### What "Enrollment" really means in the code

The enrollment-priority payment (the downpayment-style payment that clears enrollment fees first) selects **items** by `source_context IN ('Enrollment Assessment', 'Enrollment')` (`PaymentAllocationService.php`, around line 238). It does not use the header type.

Only one check uses the header type: the cashier walk-in path (`PaymentSecurityService::validatePaymentContext`, line 108). It refuses enrollment priority unless `billing_type = 'Enrollment'`. The online QR path has no such check.

As a result, the cashier cannot use enrollment priority on billing 4, but the student can online. This is a **legacy inconsistency**. It is reported here and not changed.

### Proposal for rule 4

Both types in one student-term are **not** normal. Legacy never produced it: it kept one billing per student-term, whatever the type. Rule 4 as built (Enrollment or Assessment, one per student-term) matches that.

**Recommendation: keep rule 4 unchanged.**

For FS-T13, the "enrollment fees first" idea should live on the **item**, not in a second billing:
- The new snapshot column `excluded_from_enrollment_priority_snapshot` replaces the `source_context` test.
- The cashier check on `billing_type = 'Enrollment'` should move to the item flag in the same task. Otherwise, new `Assessment` billings can never take an enrollment-priority payment at the cashier.

If you want a separate downpayment billing later, the change is to narrow the key to `'Assessment'` only (FS-T12 §2 item 1). That changes the key and no data, and is not recommended.

## Check 2: price-change adjustments (FS-02 rule 6, ISS-15, Release 2)

### Answer

| Question | Answer |
|---|---|
| Does the one-charge rule apply to CHARGE rows only? | **Yes.** `uq_otfl_one_charge (student_id, fee_id, charge_no)` counts CHARGE rows only, because a REVERSAL has `charge_no` NULL and NULLs never collide in a unique key. |
| Is a REVERSAL that references the original item blocked? | **No.** The probe accepts it with a reason (P01). One REVERSAL per CHARGE is allowed (`uq_otfl_reverses`). |
| Is an ADJUSTMENT that references the original item blocked? | **Not if it is its own append-only record**, which is how FS-02 rule 6 describes it ("recorded beside the original billing"). A separate adjustment row with a `+` or `−` amount pointing at the original item is accepted (P08–P10). RESTRICT then protects the original billing from deletion (P11). **Migration C needs no change for this shape.** |
| What does C block? | Writing the adjustment as a **second billing item of the same breakdown in the same student-term**. A positive one is refused by `uq_billing_items_student_term_breakdown` (P05, error 1062). A negative one is refused by the CHECK and by the legacy `before_billing_items_insert` trigger (P06). Editing the original item's amount is refused by the snapshot trigger (P03). These blocks are intended: they are the rules that prevent a silent re-charge or repricing. |

### Probe

The probe is `03-tests/fs-t12-review-adjustment-probe.sql`.
- It runs on a `pms_payment_db..._test` database only. It refused `pms_payment_db`.
- Every row is written inside one rolled-back transaction.
- A throw-away table, `fs_t12_probe_item_adjustment`, stands in for a future adjustment table. It is **not a design**. It was created and dropped on the test database only.
- Afterwards, 0 probe billings, 0 probe students, and 0 probe tables were left.

| # | Case | Result |
|---|---|---|
| P00 | Setup: an Assessment billing, a Standard item, a One-Time item, and a One-Time CHARGE | accepted |
| P01 | Ledger REVERSAL with a reason, referencing the original item and its CHARGE | **accepted** |
| P02 | New CHARGE after the reversal (re-charge; ISS-15 open) | refused, 1062 (intended) |
| P03 | Price change by editing the original item's amount | refused, 1644 snapshot trigger (intended) |
| P04 | Adjustment billing for the same student-term | **accepted** |
| P05 | Price increase as a schedule item of the same breakdown on the Adjustment billing | refused, 1062 |
| P06 | Price decrease (negative amount) as a schedule item | refused, 1644 (legacy trigger "Paid amount cannot exceed billing item amount"; the C CHECK also requires amount > 0) |
| P07 | Price increase as a legacy-shaped item (no snapshot) | accepted, but **not acceptable as a design**: no link to the original, no snapshot, and the breakdown appears billed twice |
| P08 | Separate adjustment row, +20.00, referencing the original Standard item | **accepted** |
| P09 | Second separate adjustment row, −35.25, on the same item | **accepted** |
| P10 | Separate REVERSAL row referencing the original One-Time item | **accepted** |
| P11 | Delete the original billing while items and adjustments exist | refused, 1451 RESTRICT (intended) |

Result: **12/12 as expected.**

### Proposed minimal change: none to migration C

**Recommendation.** Release 2 adds its own append-only adjustment table that references the original `billing_item_id`.
- It holds a signed DECIMAL amount, a required reason, the actor, and the correlation id. It is designed with ISS-15 and not built now.
- The student's balance is then derived as the original amounts plus the adjustments (ISS-16).
- Nothing in migration C has to change.

Three things for that design to know:
1. **Negative amounts never fit in `billing_items`.** This was already true before C, because the legacy insert trigger refuses them. A price decrease therefore has to be an adjustment row.
2. **`before_billing_items_update` recomputes `remaining_amount` from `amount − paid_amount`.** An adjustment cannot lower an item's remaining amount without changing its amount, which the snapshot rule forbids. The balance must be derived (ISS-16), not stored on the item.
3. **Keep adjustments out of `one_time_fee_ledger`.** The ledger only records whether a One-Time breakdown is charged. A price change on a One-Time item is an adjustment of that item, not a new CHARGE.
   - If you ever want an ADJUSTMENT type in the ledger, three things must change: the ENUM, the `chk_otfl_shape` CHECK, and `uq_otfl_item_entry`. The last one allows one row per item and type, so it would allow only one adjustment per item.

**Only if you decide that adjustments must be `billing_items` rows** (not recommended), the smallest change to C would be:
- a new `adjusts_billing_item_id` column, with a self-FK to the original item;
- `term_breakdown_key` set to NULL on adjustment rows;
- the CHECK relaxed to `amount <> 0` for those rows;
- the legacy insert and update triggers changed to accept negative amounts.

That touches the allocation and status logic, which is why it is not recommended.

## Item 3: student 850, fee 42: possible double charge (for Accounting review)

**Recorded only. No data was changed.** This is local dev data.

| Item | Billing | Fee | `source_context` | Added | Amount | Paid | Paid by |
|---|---|---|---|---|---|---|---|
| 11 | 1 (Enrollment, 2026-2027 1st) | 42 Student Handbook | Enrollment Assessment | 2026-08-24 20:59 (by the system, `added_by` NULL) | ₱250.00 | ₱250.00 | payment 20: online, enrollment priority, ₱950.00, verified 2026-08-26 |
| 31 | 1 (same) | 42 Student Handbook | Assessment | 2026-08-26 20:08 (staff user 784) | ₱250.00 | ₱250.00 | payment 42: online, specific item 31, ₱250.00, verified 2026-08-29 |

**What it looks like:**
- The Student Handbook was billed twice in one term and **paid twice**, so this is a possible ₱250.00 overpayment.
- The current code cannot explain how the second copy got in: `appendFeesToBilling` skips a fee that is already on the billing. The row may predate that check or come from another path.
- **Correction to the FS-T12 report:** that report called this "the legacy L5 double charge". That was wrong. L5 is the `fee_version_id`-only duplicate check in the managed assessment, which this is not. FS-T12 report §5 is corrected.
- This is the only duplicate fee in a student-term in the dev data.

**Accounting decides** whether this is a real double charge. If it is, the correction goes through the approved adjustment workflow (ISS-15): a credit or refund decision, never an edit or delete of items 11 and 31 or of their allocations.

The item is added to the open owner and Accounting list in `ROADMAP_CHECKLIST_2026-11.md` section A. Migration C does not cover legacy rows, so it neither blocks nor fixes this case.

## Re-run on a recreated test DB (2026-11-17, MariaDB 11.8.8)

After S0-2a, both `pms_payment_db_test` databases had been rebuilt from the S0-2a branch, without migration C. The checks were run again on this branch:

1. **Backup first:** `D:\Payment-Rebuild-Lab\backups\pms_payment_db_test-11.8.8-pre-FS-T12-recreate-20261117.sql`.
2. **Recreate:** `tests/setup-academic-term-test-db.php --recreate` on `fee-setup/fs-t12-migration-c`, using the pre-FS-T6 schema-only file. Result: 50 legacy tables with no data; migration A 47/47, B 60/60, C 65/65; `READY` with 61 tables.
3. **Check 1 (read-only):**
   - Dev `pms_payment_db`: 3 billings (2 Enrollment, 1 Assessment), 0 student-terms with both types, 0 with 2 or more billings.
   - Test DB: 0 billings.
   - Same as above. Rule 4 recommendation unchanged.
4. **Check 2:**
   - The probe gives **12/12 PASS** on 11.8.8, with 0 probe billings, students or tables left. Before this, it had run on 10.4.32 only.
   - The key definition is confirmed: `uq_otfl_one_charge (student_id, fee_id, charge_no)`.
   - `chk_otfl_shape` requires `charge_no = 1` on CHARGE rows and `charge_no IS NULL` on REVERSAL rows, so only CHARGE rows can collide.
5. **Item 3 (read-only, dev):** the data is unchanged. Items 11 and 31 are both fee 42 at ₱250.00, fully paid.
   - Allocation 25 is payment 20 → item 11.
   - Allocation 48 is payment 42 → item 31.
   - This is still the only duplicate fee in a student-term.

**Not re-run:** 10.4.32. XAMPP MariaDB was stopped, and its test DB was not recreated. The 10.4 result above stays as recorded.

**Note:** the 11.8.8 test DB now has the FS-T12 shape (with C). Before running the S0-2a suites on it again, recreate it from that branch.

**Owner order (2026-11-17):**
- After the owner reviews PR #26, `rebuild/future-payment-system` is fast-forwarded to `ledger/s0-2a-posting-contract`.
- FS-T12 then merges with `--no-ff` from a new branch, once the owner answers the two checks above.

## Not done in this task

- No schema change, no migration change, no data change. The only writes were the rolled-back probe and its throw-away table on `pms_payment_db_test`.
- No billing code change. The cashier enrollment-priority check is noted for FS-T13, not changed.
- The probe ran on 10.4.32 only. It tests constraint and trigger behaviour, not concurrency. The same constraints passed 65/65 on 11.8.8 in FS-T12.
- Production and HostForge were not touched.

## Owner decisions (2026-11-17)

1. **Rule 4: APPROVED as built (option A).** "Enrollment or Assessment, one per student-term" stays.
   - Owner rule: a student has **one billing per term**, created at enrollment.
   - Fees assessed later in the same term are **added to that same billing** as regular items. No second billing is created.
   - This is the legacy rule (`BillingService::appendFeesToBilling`).
   - Each added item keeps its own behaviour from Fee Setup (Standard or One-Time). An added fee is **not** forced to Standard.
2. **Adjustments: APPROVED (option A).** Release 2 uses a separate append-only adjustment table that references the original item. Migration C stays as built.

**Requirement for FS-T13, from decision 1:**
- **What changes:** the managed assessment writer must add mid-term fees to the student-term's existing billing, of either type, Enrollment or Assessment.
- **What it does today:** it creates its own `Assessment` billing, and it refuses with `REVIEW_REQUIRED_LEGACY_TERM_BILLING` when the term already has a billing.
- **New test needed:** FS-T13 must also test adding a schedule item to an **Enrollment**-type billing under migration C. The probe above used an Assessment billing only.

**Earlier requests, kept for reference:**
- Rule 4: keep it (recommended), or narrow it to Assessment only.
- Adjustments: confirm the Release 2 direction.
3. **FS-T12 §2 item 5 (triggers):** the deploy question is answered. On 2026-11-17 the owner verified read-only on production that the Payment database user has `ALL PRIVILEGES`, including `TRIGGER`, and that `@@log_bin = 0`. The four triggers can be created at deploy. See FS-T12 report §2 item 5.
