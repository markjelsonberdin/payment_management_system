"""DG-07 and DG-08: To-Be BPMN for SPEC-21 (adjustments, credit, refunds) and SPEC-31 (cashier, receipts, day close).

Same engine and style as DG-06 (bpmn_engine.py): black and white, one model written as
draw.io pages, standard BPMN 2.0 files, and PNG previews.

Sources (all APPROVED): SPEC-21 rev 5 (A-1 to A-18, AD-1 to AD-9, CR-a to CR-e, RF-1 to RF-6, PC-1 to PC-5),
SPEC-31 rev 3 (K-1 to K-17, WK-1 to WK-7, RC-1 to RC-7, DY-1 to DY-6), SPEC-30 rev 4, SPEC-20 rev 5.
"""
import os
import sys

from bpmn_engine import Page, write_bpmn, write_drawio

E, G, M, T = 110, 110, 80, 170   # column widths: event, gateway, merge gateway, task
OFF, CASH = "Accounting Officer", "Cashier"
BIL, LED, COL = "PMS · Billing & Assessment", "PMS · Payment & Ledger", "PMS · Collections & Cashier"


# =====================================================================================  DG-07.1 adjustments
def page_adjustments():
    pg = Page("adjustments", "DG-07.1 · Billing adjustments (To-Be BPMN)",
              "Correct one billing item, or apply a price change to students already billed. The item is never edited: "
              "an adjustment row is added beside it. Source: SPEC-21 rev 5. Status: DRAFT (TARGET).",
              "1 · Adjustments")
    n, f = pg.node, pg.flow

    # ---- A. adjust one item
    pg.pool("A", "A · Adjust one billing item",
            [("A_OFF", OFF, 180, None), ("A_BIL", BIL, 180, None), ("A_LED", LED, 180, None)],
            [E, T, T, G, 130, T, G, T, T, G, T, M, T, E], notes_above=True)
    n("a_s", "start", "Officer finds a\nwrong amount", "A_OFF", 0)
    n("a_t1", "user", "Open the item on the SOA: increase or decrease, reason, explanation", "A_OFF", 1)
    n("a_t2", "service", "Check: not below ₱0.00; no increase on a fully paid item or a Closed term", "A_BIL", 2)
    n("a_g1", "xor", "Allowed?", "A_BIL", 3)
    n("a_e0", "end", "Refused\n(pop-up says why)", "A_OFF", 4)
    n("a_t3", "service", "Preview: old and new amount, paid, outstanding or credit", "A_BIL", 4)
    n("a_t4", "user", "Check the preview", "A_OFF", 5)
    n("a_g2", "xor", "Confirm?", "A_OFF", 6, lp="top")
    n("a_e1", "end", "Nothing saved", "A_OFF", 7)
    n("a_t5", "service", "Save the adjustment and an outbox event (one transaction); One-Time at ₱0.00 writes a REVERSAL; tuition moves the EJA line", "A_BIL", 7, h=96)
    n("a_t6", "service", "Read the event (idempotency key: never twice)", "A_LED", 8)
    n("a_g3", "xor", "Paid above the\nnew amount?", "A_LED", 9, lp="top")
    n("a_t7", "service", "Release the excess from the item and add it as credit", "A_LED", 10)
    n("a_m1", "xor", "", "A_LED", 11)
    n("a_t8", "send", "Notify the student; update the SOA (₱0.00 items hidden from the student)", "A_BIL", 12)
    n("a_e2", "end", "Adjusted", "A_BIL", 13)
    f("a_s", "a_t1"); f("a_t1", "a_t2", r=("d", "R", "T")); f("a_t2", "a_g1")
    f("a_g1", "a_e0", "No", True, ("d", "T", "L")); f("a_g1", "a_t3", "Yes", True)
    f("a_t3", "a_t4", r=("d", "R", "B")); f("a_t4", "a_g2")
    f("a_g2", "a_e1", "No", True); f("a_g2", "a_t5", "Yes", True, ("d", "B", "L"))
    f("a_t5", "a_t6", r=("d", "R", "T")); f("a_t6", "a_g3")
    f("a_g3", "a_t7", "Yes", True); f("a_g3", "a_m1", "No", True, ("c", "B", "B", ("bot", "A_LED", -16)))
    f("a_t7", "a_m1"); f("a_m1", "a_t8", r=("d", "R", "B")); f("a_t8", "a_e2")
    pg.note("a_n1", "Reasons: Fee price corrected · Wrong course or year level · Units changed · Billed by mistake · "
            "Other (explanation required). A fee billed by mistake is decreased to ₱0.00 (A-5).", "a_t1",
            w=360, h=48, where="above")
    pg.note("a_n2", "The item and its snapshot are never edited: one adjustment row beside it (A-1). "
            "Closed terms: decreases only (AJ-8).", "a_t6", w=330, h=48, dx=-190)

    # ---- B. apply a price change
    pg.pool("B", "B · Apply a price change to students already billed",
            [("B_OFF", OFF, 180, None), ("B_BIL", BIL, 180, None)],
            [130, T, T, T, G, T, T, E])
    n("b_s", "startMsg", "Fee version\nreplaced", "B_OFF", 0)
    n("b_t1", "user", "Open 'Apply a price change'; choose one group, several, or all", "B_OFF", 1)
    n("b_t2", "service", "Preview per student: decrease, increase, or skipped (fully paid, not charged)", "B_BIL", 2)
    n("b_t3", "user", "Check the preview", "B_OFF", 3)
    n("b_g1", "xor", "Apply?", "B_OFF", 4, lp="top")
    n("b_e0", "end", "Nothing saved", "B_OFF", 5)
    n("b_t4", "service", "Adjust each student as in pool A", "B_BIL", 5, mi="seq")
    n("b_t5", "service", "Show the result: adjusted, skipped (fully paid), needs attention", "B_BIL", 6)
    n("b_e1", "end", "Price change\napplied", "B_BIL", 7)
    f("b_s", "b_t1"); f("b_t1", "b_t2", r=("d", "R", "T")); f("b_t2", "b_t3", r=("d", "R", "B")); f("b_t3", "b_g1")
    f("b_g1", "b_e0", "No", True); f("b_g1", "b_t4", "Yes", True, ("d", "B", "L"))
    f("b_t4", "b_t5"); f("b_t5", "b_e1")
    pg.note("b_n1", "Price down: less to pay, or credit if already paid. Price up: only unpaid and partially paid "
            "items; fully paid items are skipped (AJ-2).", "b_t4", w=360, h=48)

    pg.band("X_POR", "Student Portal", ("top", "A_BIL", 0), ("bot", "A_BIL", 0))
    pg.band("X_FEE", "Fee Setup", ("top", "B_OFF", 0), ("bot", "B_OFF", 0))
    pg.msg("a_t8", "X_POR", "Notice and updated SOA", ("top", "A_BIL", 16), "T")
    pg.msg("X_FEE", "b_s", "Replacement version Active", ("top", "B_OFF", 16), "T")
    return pg


# =====================================================================================  DG-07.2 credit and refunds
def page_credit():
    pg = Page("credit-refunds", "DG-07.2 · Student credit and refunds (To-Be BPMN)",
              "Credit only comes from a correction (the school's mistake). It is used on request and refunded by "
              "Accounting Officers, never at the Cashier. Source: SPEC-21 rev 5. Status: DRAFT (TARGET).",
              "2 · Credit and refunds")
    n, f = pg.node, pg.flow

    # ---- C. use credit
    pg.pool("C", "C · Use credit (on the student's request)",
            [("C_STAFF", "Accounting Officer or Cashier", 180, None), ("C_LED", LED, 180, None)],
            [E + 10, T, T, G, T, T, E], notes_above=True)
    n("c_s", "start", "Student asks to\nuse the credit", "C_STAFF", 0)
    n("c_t1", "user", "Choose the unpaid items to pay with credit", "C_STAFF", 1)
    n("c_t2", "service", "Check: not above the credit balance or the outstanding amount", "C_LED", 2)
    n("c_g1", "xor", "OK?", "C_LED", 3)
    n("c_e0", "end", "Refused\n(pop-up says why)", "C_STAFF", 4)
    n("c_t3", "service", "Write the APPLY entry and the allocations (one transaction)", "C_LED", 4)
    n("c_t4", "send", "Update the SOA and notify the student", "C_LED", 5)
    n("c_e1", "end", "Credit used", "C_LED", 6)
    f("c_s", "c_t1"); f("c_t1", "c_t2", r=("d", "R", "T")); f("c_t2", "c_g1")
    f("c_g1", "c_e0", "No", True, ("d", "T", "L")); f("c_g1", "c_t3", "Yes", True)
    f("c_t3", "c_t4"); f("c_t4", "c_e1")
    pg.note("c_n1", "Never automatic (AJ-4). During enrollment the credit follows enrollment priority, "
            "Miscellaneous first (SPEC-30 LD-7). Credit never expires (AJ-5).", "c_t1", w=360, h=48, where="above")

    # ---- D. refund
    pg.pool("D", "D · Refund of credit",
            [("D_A", "Accounting Officer A (requester)", 180, None), ("D_B", "Accounting Officer B (not A)", 180, None),
             ("D_LED", LED, 230, None)],
            [170, T, T, G, T, T, G, T, T, T, T, E], notes_above=True)
    n("d_s", "startCond", "Student asks for a refund,\nor is on 'Credit to refund'", "D_A", 0)
    n("d_t1", "user", "Prepare the refund: reason and amount", "D_A", 1)
    n("d_t2", "service", "Use the credit on any unpaid balance first; only the rest can be refunded", "D_LED", 2)
    n("d_g1", "xor", "Anything left\nto refund?", "D_LED", 3, lp="top")
    n("d_e0", "end", "No refund: credit\npaid the balance", "D_LED", 4, dy=55)
    n("d_t3", "service", "Save the request as Requested", "D_LED", 4, dy=-25)
    n("d_t4", "user", "Review: confirm or reject with a reason", "D_B", 5)
    n("d_g2", "xor", "Confirmed?", "D_B", 6, lp="top")
    n("d_e1", "end", "Rejected\n(reason recorded)", "D_B", 7)
    n("d_t5", "service", "Write the REFUND entry and the audit event (one transaction)", "D_LED", 7)
    n("d_t6", "user", "Hand over the money; record method (cash or bank transfer) and reference", "D_A", 8)
    n("d_t7", "service", "Mark the refund Released", "D_LED", 9)
    n("d_t8", "send", "Notify the student", "D_LED", 10)
    n("d_e2", "end", "Refund\nreleased", "D_LED", 11)
    f("d_s", "d_t1"); f("d_t1", "d_t2", r=("d", "R", "T")); f("d_t2", "d_g1")
    f("d_g1", "d_t3", "Yes", True, ("d", "R", "L")); f("d_g1", "d_e0", "No", True, ("d", "B", "L"))
    f("d_t3", "d_t4", r=("d", "R", "B")); f("d_t4", "d_g2")
    f("d_g2", "d_e1", "No", True); f("d_g2", "d_t5", "Yes", True, ("d", "B", "T"))
    f("d_t5", "d_t6", r=("d", "R", "B")); f("d_t6", "d_t7", r=("d", "R", "T")); f("d_t7", "d_t8"); f("d_t8", "d_e2")
    pg.note("d_n1", "Officer B must be a different user (A-10). The Cashier is never involved (RF-4). "
            "Officer A may withdraw while the request is Requested.", "d_t4", w=360, h=48, where="above")
    pg.note("d_n2", "Example: credit ₱500.00, unpaid ₱300.00 → ₱300.00 used on the balance, refund at most "
            "₱200.00 (RF-6). No refund of fees for dropping (A-15).", "d_t2", w=380, h=48)

    pg.band("X_POR", "Student Portal", ("ptop", "C", 0), ("pbot", "D", 0))
    pg.msg("c_t4", "X_POR", "Updated SOA and notice", ("bot", "C_LED", -14), "B")
    pg.msg("d_t8", "X_POR", "Refund notice", ("bot", "D_LED", -14), "B")
    return pg


# =====================================================================================  DG-08.1 walk-in and receipts
def page_walkin():
    pg = Page("walk-in-receipts", "DG-08.1 · Walk-in payment and receipts (To-Be BPMN)",
              "Cash only, Cashier only. One posting = one payment = one receipt from one series. Walk-in gets a printed "
              "receipt; online and bank transfer get a digital one. Source: SPEC-31 rev 3. Status: DRAFT (TARGET).",
              "1 · Walk-in and receipts")
    n, f = pg.node, pg.flow

    # ---- E. walk-in
    pg.pool("E", "E · Walk-in payment at the Cashier",
            [("E_CASH", CASH, 180, None), ("E_COL", COL, 180, None), ("E_LED", LED, 180, None)],
            [E, T, T, G, T, G, T, M, T, T, G, T, T, E], notes_above=True)
    n("e_s", "start", "Student comes\nto pay", "E_CASH", 0)
    n("e_t1", "user", "Search the student", "E_CASH", 1)
    n("e_t2", "service", "Load the term billing, balance, credit balance, enrollment step", "E_COL", 2)
    n("e_g1", "xor", "Billed?", "E_COL", 3)
    n("e_t3", "user", "Enter the amount (at least ₱1,000 at enrollment, or tick the fees) and the cash handed over", "E_CASH", 4, h=96)
    n("e_t4", "service", "Pop-up: 'Not billed yet. Please ask Accounting.'", "E_COL", 4)
    n("e_e0", "end", "No payment", "E_COL", 5)
    n("e_g2", "xor", "Cash more than\nthe amount?", "E_CASH", 5)
    n("e_t5", "user", "Ask the student: change or credit?", "E_CASH", 6)
    n("e_m1", "xor", "", "E_CASH", 7)
    n("e_t6", "user", "Confirm (the button locks while saving)", "E_CASH", 8)
    n("e_t7", "service", "Post in one transaction: receipt number, payment, allocation (idempotency key)", "E_LED", 9)
    n("e_g3", "xor", "Posted?", "E_LED", 10)
    n("e_e1", "end", "Nothing saved\n(pop-up: try again)", "E_LED", 11)
    n("e_t8", "send", "Create the receipt: printed copy and digital copy", "E_COL", 11)
    n("e_t9", "user", "Print the student copy; give the change", "E_CASH", 12)
    n("e_e2", "end", "Paid", "E_CASH", 13)
    f("e_s", "e_t1"); f("e_t1", "e_t2", r=("d", "R", "T")); f("e_t2", "e_g1")
    f("e_g1", "e_t3", "Yes", True, ("d", "T", "L")); f("e_g1", "e_t4", "No", True)
    f("e_t4", "e_e0"); f("e_t3", "e_g2")
    f("e_g2", "e_t5", "Yes", True); f("e_g2", "e_m1", "No", True, ("c", "T", "T", ("top", "E_CASH", 16)), lab=-0.2)
    f("e_t5", "e_m1"); f("e_m1", "e_t6"); f("e_t6", "e_t7", r=("d", "R", "T")); f("e_t7", "e_g3")
    f("e_g3", "e_t8", "Yes", True, ("d", "T", "L")); f("e_g3", "e_e1", "No", True)
    f("e_t8", "e_t9", r=("d", "R", "B")); f("e_t9", "e_e2")
    pg.note("e_n1", "Cash only (K-16). The Cashier never voids; a mistake is an Officer reversal, "
            "reason 'Cashier error' (K-15). Fees and school items get separate receipts (K-17).", "e_t1",
            w=380, h=48, where="above")
    pg.note("e_n2", "Number OR-YYYY-NNNNNN, unique and gapless; a failed posting uses no number (RC-1).",
            "e_t7", w=300, h=34)

    # ---- F. online and bank transfer
    pg.pool("F", "F · Online receipts",
            [("F_COL", COL, 280, 120)],
            [130, T, T, T, E])
    n("f_s", "startMsg", "Payment posted\nas Verified", "F_COL", 0, lp="top")
    n("f_t1", "service", "Take the next number from the same series", "F_COL", 1)
    n("f_t2", "service", "Create the digital receipt (PDF)", "F_COL", 2)
    n("f_t3", "send", "Show it in the Student Portal and email it", "F_COL", 3)
    n("f_e1", "end", "Receipt\nissued", "F_COL", 4)
    f("f_s", "f_t1"); f("f_t1", "f_t2"); f("f_t2", "f_t3"); f("f_t3", "f_e1")
    pg.note("f_n1", "An email failure never affects the payment or the receipt (RC-4).", "f_t2", w=280, h=34)

    pg.band("X_POR", "Student Portal", ("top", "E_COL", 0), ("pmid", "F", -6))
    pg.band("X_LED", "Payment & Ledger", ("pmid", "F", 6), ("pbot", "F", 0))
    pg.msg("e_t8", "X_POR", "Digital copy", ("bot", "E_COL", -14), "B")
    pg.msg("f_t3", "X_POR", "Digital receipt", ("top", "F_COL", 14), "T")
    pg.msg("X_LED", "f_s", "PayMongo or bank-transfer payment posted", ("bot", "F_COL", -12), "B")
    return pg


# =====================================================================================  DG-08.2 close my day
def page_close_day():
    pg = Page("close-my-day", "DG-08.2 · Close my day (To-Be BPMN)",
              "No full shifts: each Cashier counts the cash at the end of the day and an Accounting Officer acknowledges it. "
              "Source: SPEC-31 rev 3 §6. Status: DRAFT (TARGET).",
              "2 · Close my day")
    n, f = pg.node, pg.flow
    pg.pool("G", "G · Close my day",
            [("G_CASH", CASH, 180, None), ("G_COL", COL, 180, None), ("G_OFF", OFF, 180, None)],
            [150, T, T, T, G, T, M, T, T, T, E], notes_above=True)
    n("g_s", "startCond", "End of the\nCashier's day", "G_CASH", 0)
    n("g_t1", "user", "Open 'Close my day'; enter the cash counted (without the starting change fund)", "G_CASH", 1)
    n("g_t2", "service", "Expected cash = today's cash payments and school-item sales by this Cashier (credit uses are not cash)", "G_COL", 2, h=96)
    n("g_t3", "service", "Show the difference: over, short, or none", "G_COL", 3)
    n("g_g1", "xor", "Any\ndifference?", "G_COL", 4)
    n("g_t4", "user", "Add a note explaining the difference", "G_CASH", 5)
    n("g_m1", "xor", "", "G_CASH", 6)
    n("g_t5", "user", "Close the day", "G_CASH", 7)
    n("g_t6", "service", "Save the day close; block new postings today ('Your day is closed')", "G_COL", 8)
    n("g_t7", "user", "Acknowledge the closed day with a remark (never the same person)", "G_OFF", 9)
    n("g_e1", "end", "Day\nacknowledged", "G_OFF", 10)
    f("g_s", "g_t1"); f("g_t1", "g_t2", r=("d", "R", "T")); f("g_t2", "g_t3"); f("g_t3", "g_g1")
    f("g_g1", "g_t4", "Yes", True, ("d", "T", "L")); f("g_g1", "g_m1", "No", True, ("d", "R", "B"))
    f("g_t4", "g_m1"); f("g_m1", "g_t5"); f("g_t5", "g_t6", r=("d", "R", "T")); f("g_t6", "g_t7", r=("d", "R", "T"))
    f("g_t7", "g_e1")
    pg.note("g_n1", "Example: cash payments ₱3,000.00 + school items ₱450.00 = ₱3,450.00 expected; "
            "₱3,400.00 counted → short ₱50.00 (AC-31.19).", "g_t1", w=380, h=48, where="above")
    pg.note("g_n2", "A closed day never reopens; corrections are Officer reversals (DY-4). A day not closed shows "
            "as 'not closed' for the Officer the next morning (DY-6).", "g_t7", w=380, h=48, dx=-200)
    return pg


GROUPS = {
    "DG-07-bpmn-adjustments-credit-refunds.drawio": [page_adjustments(), page_credit()],
    "DG-08-bpmn-cashier-receipts-day-close.drawio": [page_walkin(), page_close_day()],
}
NAMES = {
    "adjustments": "DG-07.1-bpmn-adjustments",
    "credit-refunds": "DG-07.2-bpmn-credit-refunds",
    "walk-in-receipts": "DG-08.1-bpmn-walk-in-receipts",
    "close-my-day": "DG-08.2-bpmn-close-my-day",
}

if __name__ == "__main__":
    out = sys.argv[1] if len(sys.argv) > 1 else os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "diagrams")
    os.makedirs(out, exist_ok=True)
    bad = 0
    for drawio, pages in GROUPS.items():
        for pg in pages:
            pg.layout()
            probs = pg.check()
            print(f"{pg.key}: {len(pg.nodes)} nodes, {len(pg.flows)} flows, {len(pg.msgs)} messages, "
                  f"page {pg.width:.0f} x {pg.height:.0f}; layout: {'clean' if not probs else str(len(probs)) + ' problems'}")
            for p in probs:
                print("   -", p)
            bad += len(probs)
            write_bpmn(pg, os.path.join(out, NAMES[pg.key] + ".bpmn"))
        link = write_drawio(pages, os.path.join(out, drawio))
        open(os.path.join(out, drawio.replace(".drawio", "-link.txt")), "w").write(link + "\n")
    if "--preview" in sys.argv:
        from bpmn_preview import draw
        for pages in GROUPS.values():
            for pg in pages:
                draw(pg, os.path.join(out, NAMES[pg.key] + "-preview.png"))
    sys.exit(1 if bad else 0)
