"""DG-06.1 to DG-06.3: To-Be BPMN for Fee Setup and Student Billing.

Sources (APPROVED unless the diagram says otherwise):
  J5 term lifecycle (rev 6 + J5.28-J5.32 revision), FS-01 to FS-09, SPEC-20 rev 3 (BD-1 to BD-13), SPEC-02 rev 4.
Writes: one draw.io file with three pages, one .bpmn file per page, link file. Previews come from bpmn_preview.py.
"""
import os
import sys
from bpmn_engine import Page, write_drawio, write_bpmn

E, G, M, T = 110, 110, 80, 170   # column widths: event, gateway, merge gateway, task
AA, OFF, SYS_FC, SYS_B, CASH = ("Accounting Admin", "Accounting Officer", "PMS · Fee Catalogue & Policy",
                                "PMS · Billing & Assessment", "Cashier")


# =====================================================================================  page 1: Fee Setup
def page_fee_setup():
    pg = Page("fee-setup", "DG-06.1 · Fee Setup (To-Be BPMN)",
              "Prepare and activate one term's fees, change a fee during the term, close the term. "
              "Sources: J5, FS-01 to FS-09, SPEC-20 rev 3. Status: DRAFT (TARGET). Dashed lines are messages to other parts of the PMS.",
              "1 · Fee Setup")

    # ---- A. prepare and activate
    pg.pool("A", "A · Prepare and activate the term's fees",
            [("A_AA", AA, 180, None), ("A_SYS", SYS_FC, 180, None)],
            [E, M, T, T, G, G, T, T, M, T, T, T, G, 130, T, T, G, T, T, E], notes_above=True)
    n = pg.node
    n("a_s", "start", "Next term\nneeds its fees", "A_AA", 0)
    n("a_m1", "xor", "", "A_AA", 1)
    n("a_t1", "user", "Create the academic year and term (Upcoming)", "A_AA", 2)
    n("a_t2", "service", "Check the term: dates inside the AY, no duplicate", "A_SYS", 3)
    n("a_g1", "xor", "Term valid?", "A_SYS", 4, lp="top")
    n("a_g2", "xor", "Reuse last\nyear's fees?", "A_AA", 5)
    n("a_t3", "user", "Pick the source term (default: same semester, previous AY)", "A_AA", 6)
    n("a_t4", "service", "Copy its Active versions as Drafts", "A_SYS", 7)
    n("a_m2", "xor", "", "A_AA", 8)
    n("a_t5", "user", "Prepare the Drafts: amounts, Standard or One-Time, who pays (program + year level)", "A_AA", 9)
    n("a_t6", "user", "Open the term (the previous term must be Closed)", "A_AA", 10)
    n("a_t7", "service", "Open checks: only one term Open", "A_SYS", 11)
    n("a_g3", "xor", "Checks pass?", "A_SYS", 12)
    n("a_m3", "xor", "", "A_AA", 13)
    n("a_e0", "end", "Term not opened\n(pop-up says why)", "A_SYS", 13)
    n("a_t8", "user", "Review the Drafts, fix if needed, activate (confirm 'Applies to ...')", "A_AA", 14)
    n("a_t9", "service", "Validate: amount above ₱0, applicability chosen, tuition rate set", "A_SYS", 15)
    n("a_g4", "xor", "Valid?", "A_SYS", 16)
    n("a_t10", "service", "Activate in one transaction; previous version Superseded; audit", "A_SYS", 17)
    n("a_t11", "send", "Publish the Active fee schedule", "A_SYS", 18)
    n("a_e1", "end", "Fees active.\nNobody billed yet", "A_SYS", 19)
    f = pg.flow
    f("a_s", "a_m1"); f("a_m1", "a_t1"); f("a_t1", "a_t2", r=("d", "R", "T")); f("a_t2", "a_g1")
    f("a_g1", "a_g2", "Yes", True, ("d", "R", "B")); f("a_g1", "a_m1", "No, fix it", True, ("c", "B", "B", ("bot", "A_SYS", -16)))
    f("a_g2", "a_t3", "Yes", True); f("a_g2", "a_m2", "No, start blank", True, ("c", "T", "T", ("top", "A_AA", 16)), lab=-0.2)
    f("a_t3", "a_t4", r=("d", "R", "T")); f("a_t4", "a_m2", r=("d", "R", "B")); f("a_m2", "a_t5"); f("a_t5", "a_t6")
    f("a_t6", "a_t7", r=("d", "R", "T")); f("a_t7", "a_g3")
    f("a_g3", "a_m3", "Yes", True, ("d", "T", "L")); f("a_g3", "a_e0", "No", True)
    f("a_m3", "a_t8"); f("a_t8", "a_t9", r=("d", "R", "T")); f("a_t9", "a_g4")
    f("a_g4", "a_t10", "Yes", True); f("a_g4", "a_m3", "No, fix the Draft", True, ("c", "T", "T", ("top", "A_AA", 16)), lab=-0.2)
    f("a_t10", "a_t11"); f("a_t11", "a_e1")
    pg.note("a_n1", "New fee group or fee? Accounting Admin adds it to the catalogue first, with a reason (FS-01). "
            "No ₱0 fees (FS-04). 'Who pays' has no default (FS-07).", "a_t5", w=330, h=48, where="above")
    pg.note("a_n2", "Default source is the same semester of the previous AY. Groups already in the term "
            "and archived fees are skipped and reported (FS-02).", "a_t4", w=300, h=48)
    pg.note("a_n3", "Activation never bills or reprices anyone (FS-02 rule 6). Billing starts on page 2.",
            "a_t10", w=300, h=34)

    # ---- B. change a fee while the term is Open
    pg.pool("B", "B · Change a fee while the term is Open",
            [("B_AA", AA, 180, None), ("B_SYS", SYS_FC, 180, None)],
            [E + 20, M, T, T, G, T, T, T, E])
    n("b_s", "startCond", "A fee must change,\nor a new fee is needed", "B_AA", 0)
    n("b_m1", "xor", "", "B_AA", 1)
    n("b_t1", "user", "Duplicate the Active version (or add the new fee) as a Draft and edit it", "B_AA", 2)
    n("b_t2", "service", "Validate for activation", "B_SYS", 3)
    n("b_g1", "xor", "Valid?", "B_SYS", 4, lp="top")
    n("b_t3", "user", "Activate the replacement", "B_AA", 5)
    n("b_t4", "service", "Previous version becomes Superseded (kept for history)", "B_SYS", 6)
    n("b_t5", "send", "Tell Billing: a new fee version is Active", "B_SYS", 7)
    n("b_e1", "end", "New price for\nnew billing", "B_SYS", 8)
    f("b_s", "b_m1"); f("b_m1", "b_t1"); f("b_t1", "b_t2", r=("d", "R", "T")); f("b_t2", "b_g1")
    f("b_g1", "b_t3", "Yes", True, ("d", "R", "B")); f("b_g1", "b_m1", "No, fix it", True, ("c", "B", "B", ("bot", "B_SYS", -16)))
    f("b_t3", "b_t4", r=("d", "R", "T")); f("b_t4", "b_t5"); f("b_t5", "b_e1")
    pg.note("b_n1", "Students already billed keep their frozen price; a fix for them is an adjustment (SPEC-21), "
            "never an edit. The Officer adds the new fee with 'add new fees' (page 3).", "b_t4", w=380, h=48)

    # ---- C. close the term
    pg.pool("C", "C · Close the term",
            [("C_AA", AA, 180, None), ("C_SYS", SYS_FC, 180, None)],
            [E + 30, T, T, G, T, 150])
    n("c_s", "startCond", "End of term: Accounting\ndecides to close it", "C_AA", 0)
    n("c_t1", "user", "Request close with a reason", "C_AA", 1)
    n("c_t2", "service", "Check close blockers (J5.24 to J5.26)", "C_SYS", 2)
    n("c_g1", "xor", "Any blocker?", "C_SYS", 3)
    n("c_t3", "user", "See the blocker list in a pop-up and fix them first", "C_AA", 4)
    n("c_e1", "end", "Close refused.\nTerm stays Open", "C_AA", 5)
    n("c_t4", "service", "Close the term permanently and audit (one transaction)", "C_SYS", 4)
    n("c_e2", "end", "Term Closed:\nview-only", "C_SYS", 5)
    f("c_s", "c_t1"); f("c_t1", "c_t2", r=("d", "R", "T")); f("c_t2", "c_g1")
    f("c_g1", "c_t3", "Yes", True, ("d", "T", "L")); f("c_g1", "c_t4", "No", True)
    f("c_t3", "c_e1"); f("c_t4", "c_e2")
    pg.note("c_n1", "Unpaid balances never block closing (ATL-BR-04). Whether students still waiting "
            "in Ready to bill block it is open (J5 U-2).", "c_t2", w=240, h=62)
    pg.note("c_n2", "No reopen. Archive later: Closed terms only, with a reason. Old balances stay payable.",
            "c_t4", w=260, h=48)

    # ---- the rest of the PMS
    pg.band("X_BILL", "Student Billing (pages 2 and 3)", ("ptop", "A", 0), ("pbot", "C", 0))
    pg.msg("a_t11", "X_BILL", "Active fee schedule", ("bot", "A_SYS", -16), "B")
    pg.msg("b_t5", "X_BILL", "New fee version Active", ("bot", "B_SYS", -16), "B")
    pg.msg("X_BILL", "c_t2", "Billing status for close checks", ("bot", "C_SYS", -16), "B")
    return pg


# =====================================================================================  page 2: Student Billing
def page_billing():
    pg = Page("student-billing", "DG-06.2 · Student Billing (To-Be BPMN)",
              "Students enter Ready to bill by themselves; the Accounting Officer bills them in bulk by course and year level. "
              "Source: SPEC-20 rev 3 (BD-6 to BD-13). Status: DRAFT (TARGET).",
              "2 · Student Billing")
    n, f = pg.node, pg.flow

    # ---- D. intake
    pg.pool("D", "D · Student intake (automatic)", [("D_SYS", SYS_B, 260, 100)],
            [120, T, 130, 120, T, G, T, T, 130], notes_above=True)
    n("d_s1", "startMsg", "Student record\nfrom the Registrar", "D_SYS", 0)
    n("d_t1", "service", "Create or update the student. No billing", "D_SYS", 1)
    n("d_e1", "end", "Student list\nup to date", "D_SYS", 2)
    n("d_s2", "startMsg", "Enrolled for\nthe Open term", "D_SYS", 3, lp="top")
    n("d_t2", "service", "Check the event: duplicate? Summer term? already billed this term?", "D_SYS", 4)
    n("d_g1", "xor", "Needs billing?", "D_SYS", 5, lp="top")
    n("d_e2", "end", "Nothing to do\n(acknowledged)", "D_SYS", 6, dy=85)
    n("d_t3", "rule", "Work out the student type: New, Transferee, Returning, Continuing", "D_SYS", 6)
    n("d_t4", "service", "Add to Ready to bill, in the course + year-level group", "D_SYS", 7)
    n("d_e3", "end", "Waiting in\nReady to bill", "D_SYS", 8)
    f("d_s1", "d_t1"); f("d_t1", "d_e1"); f("d_s2", "d_t2"); f("d_t2", "d_g1")
    f("d_g1", "d_t3", "Yes", True); f("d_g1", "d_e2", "No", True, ("d", "B", "L"))
    f("d_t3", "d_t4"); f("d_t4", "d_e3")
    pg.note("d_n1", "New / Transferee: admission type from the Registrar. Returning: no billing last regular "
            "semester. Continuing: billed last regular semester. Summer is not counted. The type sorts the list; "
            "it never changes the fees.", "d_t3", w=420, h=48, where="above")

    # ---- E. bulk billing
    pg.pool("E", "E · Bulk billing by course and year level",
            [("E_OFF", OFF, 180, None), ("E_SYS", SYS_B, 330, None)],
            [E, M, T, T, T, G, 680, T, 120, T], notes_above=True)
    n("e_s", "start", "Officer opens\nReady to bill", "E_OFF", 0)
    n("e_m1", "xor", "", "E_OFF", 1)
    n("e_t1", "user", "Choose one group, several groups, or all in the tab", "E_OFF", 2)
    n("e_t2", "service", "Build the preview: students, fees, total per student", "E_SYS", 3)
    n("e_t3", "user", "Check the preview; untick a student to hold (with a reason)", "E_OFF", 4)
    n("e_g1", "xor", "Generate?", "E_OFF", 5, lp="top")
    n("e_e0", "end", "Cancelled.\nNothing written", "E_OFF", 6, dx=-270)
    n("e_sub", "sub", "Bill each student (one transaction each)", "E_SYS", 6, w=620, h=280, mi="seq")
    pg.inner("e_i0", "start", "Next\nstudent", "e_sub", 40, 110)
    pg.inner("e_i1", "service", "Check data: course, year level, term Open", "e_sub", 150, 110)
    pg.inner("e_i2", "xor", "Data OK?", "e_sub", 280, 110, lp="top")
    pg.inner("e_i3", "service", "Create the billing, fees frozen; skip One-Time fees already charged", "e_sub", 420, 110)
    pg.inner("e_i4", "end", "Billed", "e_sub", 565, 110)
    pg.inner("e_i5", "service", "Move to Needs attention (with the reason)", "e_sub", 420, 215)
    pg.inner("e_i6", "end", "Needs\nattention", "e_sub", 565, 215)
    n("e_t4", "send", "Publish the SOAs to the Student Portal and send notices", "E_SYS", 7)
    n("e_g2", "xor", "Anyone in Needs\nattention?", "E_SYS", 8)
    n("e_t5", "user", "Fix the cause at the source (Registrar or Fee Setup)", "E_OFF", 9)
    n("e_e1", "end", "Group billed", "E_SYS", 9)
    f("e_s", "e_m1"); f("e_m1", "e_t1"); f("e_t1", "e_t2", r=("d", "R", "T")); f("e_t2", "e_t3", r=("d", "R", "B"))
    f("e_t3", "e_g1"); f("e_g1", "e_e0", "No", True); f("e_g1", "e_sub", "Yes", True, ("d", "B", "L"))
    f("e_i0", "e_i1"); f("e_i1", "e_i2"); f("e_i2", "e_i3", "Yes", True); f("e_i2", "e_i5", "No", True, ("d", "B", "L"))
    f("e_i3", "e_i4"); f("e_i5", "e_i6")
    f("e_sub", "e_t4"); f("e_t4", "e_g2")
    f("e_g2", "e_t5", "Yes", True, ("d", "T", "L")); f("e_g2", "e_e1", "No", True)
    f("e_t5", "e_m1", r=("c", "T", "T", ("top", "E_OFF", 16)))
    pg.note("e_n1", "Held students stay in Ready to bill with the Officer's reason (BD-12).", "e_t3",
            w=300, h=34, where="above")
    pg.note("e_n2", "Same per-student operation for every path (SPEC-20 §5.2). Generate twice and nobody is billed "
            "twice. A problem with one student never stops the others.", "e_sub", w=420, h=48, dx=-200)

    # ---- H. cashier check
    pg.pool("H", "H · Student at the Cashier before billing",
            [("H_CASH", CASH, 180, None), ("H_SYS", SYS_B, 180, None)],
            [E + 10, T, T, G, T, 140])
    n("h_s", "start", "Student comes\nto pay", "H_CASH", 0)
    n("h_t1", "user", "Search the student", "H_CASH", 1)
    n("h_t2", "service", "Look up the student's billing for the term", "H_SYS", 2)
    n("h_g1", "xor", "Billed?", "H_SYS", 3)
    n("h_t3", "call", "Collect the payment (allocation, SPEC-30)", "H_CASH", 4)
    n("h_e1", "end", "Payment\nposted", "H_CASH", 5)
    n("h_t4", "service", "Show pop-up: 'Not billed yet. Please ask Accounting.'", "H_SYS", 4)
    n("h_e2", "end", "No payment\ntaken", "H_SYS", 5)
    f("h_s", "h_t1"); f("h_t1", "h_t2", r=("d", "R", "T")); f("h_t2", "h_g1")
    f("h_g1", "h_t3", "Yes", True, ("d", "T", "L")); f("h_g1", "h_t4", "No", True)
    f("h_t3", "h_e1"); f("h_t4", "h_e2")
    pg.note("h_n1", "The Cashier cannot create billing (separation of duties, SPEC-02).", "h_t4", w=280, h=34)

    pg.band("X_REG", "Registrar", ("ptop", "D", 0), ("pmid", "D", -6))
    pg.band("X_ENR", "Enrollment Dept", ("pmid", "D", 6), ("pbot", "D", 0))
    pg.band("X_POR", "Student Portal", ("top", "E_SYS", 0), ("bot", "E_SYS", 0))
    pg.msg("X_REG", "d_s1", "New student number, course or year level", ("top", "D_SYS", 16), "T")
    pg.msg("X_ENR", "d_s2", "Enrolled for the Open term", ("bot", "D_SYS", -12), "B")
    pg.msg("e_t4", "X_POR", "SOA and balance", ("bot", "E_SYS", -12), "B")
    return pg


# =====================================================================================  page 3: during the term
def page_during_term():
    pg = Page("billing-during-term", "DG-06.3 · Billing during the term (To-Be BPMN)",
              "Add new fees mid-term, and tell Enrollment when the payment step is complete. "
              "Source: SPEC-20 rev 3 §6, §8, BD-4, BD-13. Status: DRAFT (TARGET).",
              "3 · During the term")
    n, f = pg.node, pg.flow

    # ---- F. add new fees
    pg.pool("F", "F · Add new fees during the term",
            [("F_OFF", OFF, 180, None), ("F_SYS", SYS_B, 180, None)],
            [130, T, T, T, G, T, T, E])
    n("f_s", "startMsg", "New fee version\nis Active", "F_OFF", 0)
    n("f_t1", "user", "Run 'add new fees' for a student, a group, or several groups", "F_OFF", 1)
    n("f_t2", "service", "Preview: only fees missing from each billing", "F_SYS", 2)
    n("f_t3", "user", "Check the preview", "F_OFF", 3)
    n("f_g1", "xor", "Add them?", "F_OFF", 4, lp="top")
    n("f_e0", "end", "Cancelled", "F_OFF", 5)
    n("f_t4", "service", "Add the missing fees to each billing (one transaction each)", "F_SYS", 5, mi="seq")
    n("f_t5", "send", "Update the SOA and notify the student", "F_SYS", 6)
    n("f_e1", "end", "Fees added", "F_SYS", 7)
    f("f_s", "f_t1"); f("f_t1", "f_t2", r=("d", "R", "T")); f("f_t2", "f_t3", r=("d", "R", "B")); f("f_t3", "f_g1")
    f("f_g1", "f_e0", "No", True); f("f_g1", "f_t4", "Yes", True, ("d", "B", "L"))
    f("f_t4", "f_t5"); f("f_t5", "f_e1")
    pg.note("f_n1", "Existing allocations never change; the new fees join the order for future payments "
            "(SPEC-20 B-15). Term must be Open; no Summer billing (B-21).", "f_t4", w=380, h=48)

    # ---- G. payment step complete
    pg.pool("G", "G · Enrollment payment step", [("G_SYS", SYS_B, 260, 100)],
            [130, T, 160, T, 140], notes_above=True)
    n("g_s", "startMsg", "Payment posted", "G_SYS", 0, lp="top")
    n("g_t1", "service", "Recompute the term balance from the entries", "G_SYS", 1)
    n("g_g1", "xor", "Rule met for the\nfirst time?", "G_SYS", 2, lp="top")
    n("g_t2", "send", "Send 'payment step complete' (once per student and term)", "G_SYS", 3)
    n("g_e1", "end", "Payment step\ncomplete", "G_SYS", 4)
    n("g_e2", "end", "Balance updated", "G_SYS", 4, dy=85)
    f("g_s", "g_t1"); f("g_t1", "g_g1")
    f("g_g1", "g_t2", "Yes", True); f("g_g1", "g_e2", "No", True, ("d", "B", "L"))
    f("g_t2", "g_e1")
    pg.note("g_n1", "Rule: ₱1,000 posted, or the whole enrollment balance if it is lower (BD-4). A later "
            "reversal never un-enrolls anyone; the Officer gets an exception.", "g_t1", w=380, h=48, where="above")

    pg.band("X_FEE", "Fee Setup (page 1)", ("top", "F_OFF", 0), ("bot", "F_OFF", -6))
    pg.band("X_POR", "Student Portal", ("top", "F_SYS", 6), ("bot", "F_SYS", 0))
    pg.band("X_ENR", "Enrollment Dept", ("ptop", "G", 0), ("pmid", "G", -6))
    pg.band("X_LED", "Payment & Ledger", ("pmid", "G", 6), ("pbot", "G", 0))
    pg.msg("X_FEE", "f_s", "New fee version Active", ("top", "F_OFF", 16), "T")
    pg.msg("f_t5", "X_POR", "Updated SOA", ("bot", "F_SYS", -14), "B")
    pg.msg("X_LED", "g_s", "payment.posted", ("bot", "G_SYS", -12), "B")
    pg.msg("g_t2", "X_ENR", "Payment step complete", ("top", "G_SYS", 14), "T")
    return pg


PAGES = [page_fee_setup(), page_billing(), page_during_term()]

if __name__ == "__main__":
    # Default: write straight into docs/sdd/diagrams next to this tools folder.
    out = sys.argv[1] if len(sys.argv) > 1 else os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "diagrams")
    os.makedirs(out, exist_ok=True)
    bad = 0
    for pg in PAGES:
        pg.layout()
        probs = pg.check()
        print(f"{pg.key}: {len(pg.nodes)} nodes, {len(pg.flows)} flows, {len(pg.msgs)} messages, "
              f"page {pg.width:.0f} x {pg.height:.0f}; layout: {'clean' if not probs else str(len(probs)) + ' problems'}")
        for p in probs:
            print("   -", p)
        bad += len(probs)
    names = {"fee-setup": "DG-06.1-bpmn-fee-setup", "student-billing": "DG-06.2-bpmn-student-billing",
             "billing-during-term": "DG-06.3-bpmn-billing-during-term"}
    for pg in PAGES:
        write_bpmn(pg, f"{out}/{names[pg.key]}.bpmn")
    link = write_drawio(PAGES, f"{out}/DG-06-bpmn-fee-setup-and-billing.drawio")
    open(f"{out}/DG-06-bpmn-link.txt", "w").write(link + "\n")
    print("link chars:", len(link))
    sys.exit(1 if bad else 0)
