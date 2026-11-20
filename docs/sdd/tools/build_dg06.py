"""
Build DG-06: Fee Setup → Billing integrated workflow (swimlanes) as draw.io + PNG preview.

Every step uses an APPROVED rule (J5, FS-01..FS-09, FS-T12/FS-T13, SPEC-20, SPEC-30).
Edges are straight lines between fixed ports, so the preview matches draw.io.
A layout check fails if any edge passes through a box that is not its source or target.

Usage: python3 build_dg06.py <out.drawio> <preview.png>
"""
import re
import sys
import math
import xml.etree.ElementTree as ET

PRIMARY, PRIMARY_DARK = "#1E40AF", "#1E3A8A"
PAGE_BG, TEXT, MUTED = "#F1F5FB", "#334155", "#64748B"
WARN_BG, WARN = "#FEF3C7", "#D97706"
FONT = "fontFamily=Inter;"

# Lanes (top to bottom): id, label, fill
LANES = [
    ("L0", "Accounting Admin", "#FFFFFF"),
    ("L1", "PMS (automatic)", PAGE_BG),
    ("L2", "Accounting Officer", "#FFFFFF"),
    ("L3", "Enrollment Dept /\nRegistrar", PAGE_BG),
    ("L4", "Student and Cashier", "#FFFFFF"),
]
LANE_X, LANE_LABEL_W, LANE_TOP, LANE_H = 20, 150, 110, 150
COL_X0, COL_W, BOX_W, BOX_H = 200, 215, 190, 82
N_COLS = 13

# Phases across the top: label, first column, last column
PHASES = [
    ("A · Prepare (term is Upcoming)", 0, 2),
    ("B · Open the term", 3, 4),
    ("C · Enrollment billing (bulk, by course and year level)", 5, 9),
    ("D · During the term", 10, 11),
    ("E · Close", 12, 12),
]

# Steps: id -> (label, column, lane index, kind)   kind: step | system | ext | decision
STEPS = {
    "a1": ("1. Create academic year\nand term (Upcoming)", 0, 0, "step"),
    "a2": ("2. Copy last year's same\nsemester → Draft fees", 1, 0, "step"),
    "a3": ("3. Review Drafts\n(amounts, who pays)", 2, 0, "step"),
    "b1": ("4. Open the term\n(only one term Open)", 3, 0, "step"),
    "b2": ("5. Activate fee versions\n(all checks must pass)", 4, 0, "step"),
    "b3": ("Active fee schedule\npublished. No billing yet", 4, 1, "system"),
    "c1": ("6. Student enrolled for the\nterm (student no., course,\nyear level from Registrar)", 5, 3, "ext"),
    "c2": ("7. Ready to bill\n(New, Transferee,\nReturning, Continuing)", 5, 1, "system"),
    "c3": ("8. Officer previews a\ngroup, then Generate", 6, 2, "step"),
    "c4": ("9. Bill each student\n(fees frozen)", 6, 1, "system"),
    "cx": ("Needs attention:\nfix data, generate again", 7, 2, "step"),
    "c5": ("10. SOA ready\n(Student Portal, Cashier)", 7, 1, "system"),
    "c6": ("11. Pays at Cashier\n(Misc first, min ₱1,000)", 8, 4, "ext"),
    "c7": ("12. ₱1,000\nreached?", 9, 1, "decision"),
    "c8": ("13. Gets 'payment step\ncomplete' (once)", 9, 3, "ext"),
    "c9": ("Pays the rest anytime\n(chooses the fees)", 9, 4, "ext"),
    "d1": ("14. New fee mid-term:\ncreate + activate version", 10, 0, "step"),
    "d2": ("15. Run 'add new fees'\n(one student or a group)", 10, 2, "step"),
    "d3": ("16. Add only the\nmissing fees", 11, 1, "system"),
    "e1": ("17. Close the term\n(blocker checks)", 12, 0, "step"),
    "e2": ("Closed: no new billing.\nOld balances payable", 12, 1, "system"),
}

# Edges: source, target, label
EDGES = [
    ("a1", "a2", ""), ("a2", "a3", ""), ("a3", "b1", ""), ("b1", "b2", ""), ("b2", "b3", ""),
    ("c1", "c2", "joins the list"), ("c2", "c3", ""), ("c3", "c4", "generate"), ("c4", "cx", "problem"),
    ("c4", "c5", ""), ("c5", "c6", ""), ("c6", "c7", "", (1, .2), (0, .5)), ("c7", "c8", "yes"),
    ("c6", "c9", "later", (1, .75), (0, .75)),
    ("d1", "d2", ""), ("d2", "d3", ""), ("e1", "e2", ""),
]

NOTES = {
    # id: (text, x, y, w, h)
    "n1": ("Rules that keep it simple:\n• Activating fees never bills or reprices anyone.\n"
           "• One billing per student per term; later fees are added to it.\n"
           "• A billed fee is frozen. Price fixes = adjustment (SPEC-21).\n"
           "• Tuition is billed only when the Registrar sends enrolled units.\n"
           "• Students join the Ready-to-bill list by themselves; Accounting bills a group in one click.\n"
           "• Not billed yet at the Cashier? A pop-up says: ask Accounting.\n"
           "• Billing never asks for payment; the student decides when to pay.",
           2010, 880, 700, 168),
}

PAGE_W = COL_X0 + N_COLS * COL_W + 40
PAGE_H = LANE_TOP + len(LANES) * LANE_H + 190


def box_xy(step_id):
    _, col, lane, _ = STEPS[step_id]
    x = COL_X0 + col * COL_W + (COL_W - BOX_W) / 2
    y = LANE_TOP + lane * LANE_H + (LANE_H - BOX_H) / 2
    return x, y


def edge_ports(edge):
    """Use the edge's own ports when given, otherwise the default rule."""
    if len(edge) == 5:
        return edge[3], edge[4]
    return ports(edge[0], edge[1])


def ports(src, dst):
    """Pick straight-line ports: same lane → right/left; same column → bottom/top; else right/left."""
    _, sc, sl, _ = STEPS[src]
    _, dc, dl, _ = STEPS[dst]
    if sl == dl:
        return (1, .5), (0, .5)
    if sc == dc:
        return ((.5, 1), (.5, 0)) if dl > sl else ((.5, 0), (.5, 1))
    return (1, .5), (0, .5)


def point(step_id, port):
    x, y = box_xy(step_id)
    return x + port[0] * BOX_W, y + port[1] * BOX_H


STYLE = {
    "step":     f"rounded=1;arcSize=14;whiteSpace=wrap;html=1;fillColor=#FFFFFF;strokeColor={PRIMARY};fontColor={TEXT};fontSize=12;{FONT}",
    "system":   f"rounded=1;arcSize=14;whiteSpace=wrap;html=1;fillColor={PRIMARY};strokeColor={PRIMARY_DARK};fontColor=#FFFFFF;fontSize=12;{FONT}",
    "ext":      f"rounded=1;arcSize=14;whiteSpace=wrap;html=1;fillColor={PAGE_BG};strokeColor={MUTED};dashed=1;fontColor={TEXT};fontSize=12;{FONT}",
    "decision": f"rhombus;whiteSpace=wrap;html=1;fillColor={PRIMARY};strokeColor={PRIMARY_DARK};fontColor=#FFFFFF;fontSize=11;{FONT}",
}


def build_drawio(path):
    mxfile = ET.Element("mxfile", host="app.diagrams.net", agent="SDD-T05 generator", version="29.0.3")
    diagram = ET.SubElement(mxfile, "diagram", id="DG-06", name="DG-06 Fee Setup to Billing")
    model = ET.SubElement(diagram, "mxGraphModel", dx="1600", dy="900", grid="1", gridSize="10", guides="1",
                          tooltips="1", connect="1", arrows="1", fold="1", page="1", pageScale="1",
                          pageWidth=str(int(PAGE_W)), pageHeight=str(int(PAGE_H)), math="0", shadow="0")
    root = ET.SubElement(model, "root")
    ET.SubElement(root, "mxCell", id="0")
    ET.SubElement(root, "mxCell", id="1", parent="0")

    def vertex(cid, value, style, x, y, w, h):
        c = ET.SubElement(root, "mxCell", id=cid, value=value, style=style, vertex="1", parent="1")
        ET.SubElement(c, "mxGeometry", x=str(round(x, 1)), y=str(round(y, 1)), width=str(w), height=str(h), **{"as": "geometry"})

    html = lambda t: t.replace("\n", "<br>")
    vertex("title", "DG-06 · Fee Setup → Billing: one term from start to close (TARGET)",
           f"text;html=1;align=left;verticalAlign=top;fontColor={TEXT};fontSize=20;fontStyle=1;{FONT}", 20, 10, 1200, 34)
    for i, (label, c0, c1) in enumerate(PHASES):
        x = COL_X0 + c0 * COL_W + 4
        w = (c1 - c0 + 1) * COL_W - 8
        vertex(f"ph{i}", label, f"rounded=1;arcSize=20;whiteSpace=wrap;html=1;fillColor={PRIMARY_DARK};strokeColor=none;fontColor=#FFFFFF;fontSize=13;fontStyle=1;{FONT}", x, 62, w, 34)
    lane_w = COL_X0 + N_COLS * COL_W - LANE_X
    for i, (lid, label, fill) in enumerate(LANES):
        y = LANE_TOP + i * LANE_H
        vertex(lid, "", f"rounded=0;whiteSpace=wrap;html=1;fillColor={fill};strokeColor=#CBD5E1;{FONT}", LANE_X, y, lane_w, LANE_H)
        vertex(lid + "h", html(label), f"rounded=0;whiteSpace=wrap;html=1;fillColor=#E2E8F0;strokeColor=#CBD5E1;fontColor={TEXT};fontSize=13;fontStyle=1;{FONT}", LANE_X, y, LANE_LABEL_W, LANE_H)
    for sid, (label, col, lane, kind) in STEPS.items():
        x, y = box_xy(sid)
        vertex(sid, html(label), STYLE[kind], x, y, BOX_W, BOX_H)
    for nid, (text, x, y, w, h) in NOTES.items():
        vertex(nid, html(text), f"rounded=1;arcSize=6;whiteSpace=wrap;html=1;align=left;spacingLeft=10;fillColor={WARN_BG};strokeColor={WARN};fontColor={TEXT};fontSize=12;{FONT}", x, y, w, h)
    vertex("legend", "Legend · White box: a person does it · Blue box: the PMS does it automatically · "
           "Dashed box: outside the PMS (Enrollment, Registrar, student). Numbers give the order. Sources: SPEC-20, SPEC-30, J5, FS-01 to FS-09.",
           f"text;html=1;align=left;verticalAlign=top;whiteSpace=wrap;fontColor={MUTED};fontSize=11;{FONT}", 20, 880, 1800, 40)

    for i, e in enumerate(EDGES, start=1):
        s, t, label = e[0], e[1], e[2]
        sp, tp = edge_ports(e)
        style = (f"edgeStyle=none;html=1;strokeColor={MUTED};strokeWidth=1.5;endArrow=classic;endFill=1;fontColor={TEXT};"
                 f"fontSize=11;labelBackgroundColor=#FFFFFF;{FONT}"
                 f"exitX={sp[0]};exitY={sp[1]};exitDx=0;exitDy=0;entryX={tp[0]};entryY={tp[1]};entryDx=0;entryDy=0;")
        c = ET.SubElement(root, "mxCell", id=f"e{i}", value=label, style=style, edge="1", parent="1", source=s, target=t)
        ET.SubElement(c, "mxGeometry", relative="1", **{"as": "geometry"})
    ET.ElementTree(mxfile).write(path, encoding="utf-8", xml_declaration=False)


def check_layout():
    """Edges must not pass through any box other than their own ends; boxes must not overlap."""
    problems = []
    rects = {sid: (*box_xy(sid), BOX_W, BOX_H) for sid in STEPS}
    for nid, (_, x, y, w, h) in NOTES.items():
        rects[nid] = (x, y, w, h)
    for e in EDGES:
        s, t = e[0], e[1]
        sp, tp = edge_ports(e)
        (x1, y1), (x2, y2) = point(s, sp), point(t, tp)
        for k in range(1, 100):
            px, py = x1 + (x2 - x1) * k / 100, y1 + (y2 - y1) * k / 100
            for rid, (rx, ry, rw, rh) in rects.items():
                if rid in (s, t):
                    continue
                if rx + 2 < px < rx + rw - 2 and ry + 2 < py < ry + rh - 2:
                    problems.append(f"edge {s}->{t} crosses {rid}")
                    break
    keys = list(rects)
    for i, a in enumerate(keys):
        ax, ay, aw, ah = rects[a]
        for b in keys[i + 1:]:
            bx, by, bw, bh = rects[b]
            if ax < bx + bw and bx < ax + aw and ay < by + bh and by < ay + ah:
                problems.append(f"overlap {a} {b}")
    return sorted(set(problems))


def build_preview(path):
    import matplotlib
    matplotlib.use("Agg")
    import matplotlib.pyplot as plt
    from matplotlib.patches import FancyBboxPatch, Rectangle, Polygon, FancyArrowPatch

    fig, ax = plt.subplots(figsize=(PAGE_W / 110, PAGE_H / 110), dpi=130)
    ax.set_xlim(0, PAGE_W); ax.set_ylim(PAGE_H, 0); ax.axis("off")
    ax.text(20, 14, "DG-06 · Fee Setup → Billing: one term from start to close (TARGET)", fontsize=13, fontweight="bold", color=TEXT, va="top")
    for label, c0, c1 in PHASES:
        x = COL_X0 + c0 * COL_W + 4; w = (c1 - c0 + 1) * COL_W - 8
        ax.add_patch(FancyBboxPatch((x, 62), w, 34, boxstyle="round,pad=0,rounding_size=8", fc=PRIMARY_DARK, ec="none"))
        ax.text(x + w / 2, 79, label, ha="center", va="center", color="#FFFFFF", fontsize=8.5, fontweight="bold")
    lane_w = COL_X0 + N_COLS * COL_W - LANE_X
    for i, (lid, label, fill) in enumerate(LANES):
        y = LANE_TOP + i * LANE_H
        ax.add_patch(Rectangle((LANE_X, y), lane_w, LANE_H, fc=fill, ec="#CBD5E1", lw=0.8, zorder=0))
        ax.add_patch(Rectangle((LANE_X, y), LANE_LABEL_W, LANE_H, fc="#E2E8F0", ec="#CBD5E1", lw=0.8, zorder=0))
        ax.text(LANE_X + LANE_LABEL_W / 2, y + LANE_H / 2, label, ha="center", va="center", fontsize=8.5, fontweight="bold", color=TEXT)
    for e in EDGES:
        s, t, label = e[0], e[1], e[2]
        sp, tp = edge_ports(e)
        a, b = point(s, sp), point(t, tp)
        ax.add_patch(FancyArrowPatch(a, b, arrowstyle="-|>", mutation_scale=10, color=MUTED, lw=1.2, zorder=1))
        if label:
            ax.text((a[0] + b[0]) / 2, (a[1] + b[1]) / 2, label, ha="center", va="center", fontsize=7, color=TEXT,
                    bbox=dict(fc="#FFFFFF", ec="none", pad=1), zorder=3)
    for sid, (label, col, lane, kind) in STEPS.items():
        x, y = box_xy(sid)
        if kind == "decision":
            ax.add_patch(Polygon([(x + BOX_W / 2, y - 6), (x + BOX_W + 6, y + BOX_H / 2), (x + BOX_W / 2, y + BOX_H + 6), (x - 6, y + BOX_H / 2)],
                                 closed=True, fc=PRIMARY, ec=PRIMARY_DARK, zorder=2))
        else:
            fc = {"step": "#FFFFFF", "system": PRIMARY, "ext": PAGE_BG}[kind]
            ec = {"step": PRIMARY, "system": PRIMARY_DARK, "ext": MUTED}[kind]
            ax.add_patch(FancyBboxPatch((x, y), BOX_W, BOX_H, boxstyle="round,pad=0,rounding_size=9", fc=fc, ec=ec,
                                        ls="--" if kind == "ext" else "-", lw=1.1, zorder=2))
        ax.text(x + BOX_W / 2, y + BOX_H / 2, label, ha="center", va="center", fontsize=7.2, zorder=3,
                color="#FFFFFF" if kind in ("system", "decision") else TEXT)
    for nid, (text, x, y, w, h) in NOTES.items():
        ax.add_patch(FancyBboxPatch((x, y), w, h, boxstyle="round,pad=0,rounding_size=6", fc=WARN_BG, ec=WARN, lw=1, zorder=2))
        ax.text(x + 10, y + 8, text, ha="left", va="top", fontsize=7.4, color=TEXT, zorder=3)
    ax.text(20, 880, "Legend · White box: a person does it · Blue box: the PMS does it automatically · Dashed box: outside the PMS "
            "(Enrollment, Registrar, student). Numbers give the order. Sources: SPEC-20, SPEC-30, J5, FS-01 to FS-09.",
            fontsize=7, color=MUTED, va="top")
    fig.savefig(path, bbox_inches="tight", facecolor="#FFFFFF")


if __name__ == "__main__":
    out, preview = sys.argv[1], sys.argv[2]
    problems = check_layout()
    print("layout:", problems or "clean")
    build_drawio(out)
    ET.parse(out)
    build_preview(preview)
    print("steps:", len(STEPS), "edges:", len(EDGES), "page:", int(PAGE_W), "x", int(PAGE_H))
