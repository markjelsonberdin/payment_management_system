"""
Build DG-04 (use cases per role) as a draw.io file plus a PNG preview.

Source of truth: SPEC-02 §5 (TARGET column). Only decided use cases are drawn;
open decisions (R-2 checker, R-3 shifts, R-5 officer collection) are left out.
Lines are UML associations (no arrowheads) between an actor and its use case.

Usage: python3 build_dg04.py <out.drawio> <preview.png>
"""
import re
import sys
import xml.etree.ElementTree as ET

PRIMARY, PRIMARY_DARK = "#1E40AF", "#1E3A8A"
PAGE_BG, TEXT, MUTED = "#F1F5FB", "#334155", "#64748B"
FONT = "fontFamily=Inter;"
STYLE = {
    "actor":    f"shape=umlActor;verticalLabelPosition=bottom;verticalAlign=top;html=1;strokeColor={PRIMARY};fillColor=#FFFFFF;fontColor={TEXT};fontSize=13;fontStyle=1;{FONT}",
    "usecase":  f"ellipse;whiteSpace=wrap;html=1;fillColor=#FFFFFF;strokeColor={PRIMARY};fontColor={TEXT};fontSize=12;{FONT}",
    "boundary": f"rounded=0;whiteSpace=wrap;html=1;fillColor={PAGE_BG};strokeColor={PRIMARY_DARK};verticalAlign=top;align=center;fontColor={PRIMARY_DARK};fontSize=14;fontStyle=1;spacingTop=6;{FONT}",
    "title":    f"text;html=1;align=left;verticalAlign=top;fontColor={TEXT};fontSize=18;fontStyle=1;{FONT}",
    "note":     f"text;html=1;align=left;verticalAlign=top;whiteSpace=wrap;fontColor={MUTED};fontSize=11;{FONT}",
}
UC_W, UC_H = 250, 54

# Use cases: id -> (label, x, y). Grouped in three columns inside the system boundary.
def col(x, ys, items):
    return {k: (label, x, y) for (k, label), y in zip(items, ys)}

USECASES = {}
USECASES |= col(300, [100, 162, 224, 286], [
    ("mis1", "Manage staff accounts"),
    ("mis2", "Assign roles and permissions"),
    ("mis3", "Configure PayMongo<br>and OCR settings"),
    ("mis4", "Monitor security events"),
])
USECASES |= col(300, [390, 452, 514, 576, 638], [
    ("aa1", "Manage academic years<br>and terms"),
    ("aa2", "Configure fee catalogue<br>and schedules"),
    ("aa3", "Activate fee versions"),
    ("aa4", "Manage school-item price list<br>(items, sizes, prices)"),
    ("aa5", "View dashboards, reports,<br>payment history and ORs"),
])
USECASES |= col(880, [100, 162, 224, 286, 348], [
    ("ao1", "Process billing and SOA"),
    ("ao2", "Review payment concerns<br>(bank-transfer evidence)"),
    ("ao3", "Reconcile AUB bank statements"),
    ("ao4", "Record billing adjustments"),
    ("ao5", "View ledger and reports"),
])
USECASES |= col(880, [470, 532, 594], [
    ("ca1", "Collect walk-in payment<br>and issue official receipt"),
    ("ca2", "Sell school items"),
    ("ca3", "View own collection history"),
])
for (k, label), x in zip([("st1", "View balance and SOA"), ("st2", "Pay online (QR Ph)"),
                          ("st3", "Submit payment concern")], [330, 590, 850]):
    USECASES[k] = (label, x, 730)

# Actors: id -> (label, x, y)  (stick figure 40x80; label underneath)
ACTORS = {
    "MIS": ("MIS Admin", 120, 150),
    "AA":  ("Accounting Admin", 120, 470),
    "AO":  ("Accounting Officer", 1250, 180),
    "CA":  ("Cashier", 1250, 490),
    "STU": ("Student<br><span style='font-weight:normal;font-size:11px'>(through the external<br>Student Portal)</span>", 695, 870),
}

LINKS = {
    "MIS": ["mis1", "mis2", "mis3", "mis4"],
    "AA":  ["aa1", "aa2", "aa3", "aa4", "aa5"],
    "AO":  ["ao1", "ao2", "ao3", "ao4", "ao5"],
    "CA":  ["ca1", "ca2", "ca3"],
    "STU": ["st1", "st2", "st3"],
}

BOUNDARY = ("SMS2 Payment Management System", 270, 50, 900, 770)
PAGE_W, PAGE_H = 1420, 1080
EXTRA = {
    "title": ("DG-04 · Use Cases by Role (TARGET, SPEC-02 §5)", "title", 40, 6, 900, 30),
    "legend": ("<b>Legend</b> · Stick figures: roles (SPEC-02 §3). Ovals: what each role does in the PMS. "
               "Decided in SPEC-02 (2026-11-19): collection is Cashier only (R-5); no cashier shifts for now (R-3). "
               "Reversals and refunds, confirmed by a second Accounting Officer (R-2), are added when SPEC-21 and SPEC-30 are written.", "note", 40, 1030, 1340, 40),
}


def side_point(actor_id, uc_id):
    """Where a line meets the actor and the use case (actor body centre, nearest oval edge)."""
    _, ax, ay = ACTORS[actor_id]
    _, ux, uy = USECASES[uc_id]
    acx, acy = ax + 20, ay + 40
    if actor_id == "STU":
        return (acx, ay), (ux + UC_W / 2, uy + UC_H)            # from head up to the oval bottom
    if ux > ax:
        return (ax + 40, acy), (ux, uy + UC_H / 2)               # actor on the left
    return (ax, acy), (ux + UC_W, uy + UC_H / 2)                  # actor on the right


def build_drawio(path):
    mxfile = ET.Element("mxfile", host="app.diagrams.net", agent="SDD-T02 generator", version="29.0.3")
    diagram = ET.SubElement(mxfile, "diagram", id="DG-04", name="DG-04 Use Cases")
    model = ET.SubElement(diagram, "mxGraphModel", dx="1400", dy="900", grid="1", gridSize="10", guides="1",
                          tooltips="1", connect="1", arrows="1", fold="1", page="1", pageScale="1",
                          pageWidth=str(PAGE_W), pageHeight=str(PAGE_H), math="0", shadow="0")
    root = ET.SubElement(model, "root")
    ET.SubElement(root, "mxCell", id="0")
    ET.SubElement(root, "mxCell", id="1", parent="0")

    def vertex(cid, value, style, x, y, w, h):
        c = ET.SubElement(root, "mxCell", id=cid, value=value, style=style, vertex="1", parent="1")
        ET.SubElement(c, "mxGeometry", x=str(x), y=str(y), width=str(w), height=str(h), **{"as": "geometry"})

    for cid, (label, kind, x, y, w, h) in EXTRA.items():
        vertex(cid, label, STYLE[kind], x, y, w, h)
    label, bx, by, bw, bh = BOUNDARY
    vertex("boundary", label, STYLE["boundary"], bx, by, bw, bh)
    for uid, (label, x, y) in USECASES.items():
        vertex(uid, label, STYLE["usecase"], x, y, UC_W, UC_H)
    for aid, (label, x, y) in ACTORS.items():
        vertex(aid, label, STYLE["actor"], x, y, 40, 80)

    n = 0
    for aid, ucs in LINKS.items():
        for uid in ucs:
            n += 1
            (sx, sy), (tx, ty) = side_point(aid, uid)
            _, ax, ay = ACTORS[aid]; _, ux, uy = USECASES[uid]
            ex, ey = (sx - ax) / 40, (sy - ay) / 80                  # port on the actor, as a fraction
            nx, ny = (tx - ux) / UC_W, (ty - uy) / UC_H               # port on the oval, as a fraction
            style = (f"edgeStyle=none;html=1;endArrow=none;strokeColor={MUTED};"
                     f"exitX={ex:.3f};exitY={ey:.3f};exitDx=0;exitDy=0;"
                     f"entryX={nx:.3f};entryY={ny:.3f};entryDx=0;entryDy=0;")
            c = ET.SubElement(root, "mxCell", id=f"l{n}", value="", style=style, edge="1", parent="1",
                              source=aid, target=uid)
            ET.SubElement(c, "mxGeometry", relative="1", **{"as": "geometry"})
    ET.ElementTree(mxfile).write(path, encoding="utf-8", xml_declaration=False)
    return n


def build_preview(path):
    import matplotlib
    matplotlib.use("Agg")
    import matplotlib.pyplot as plt
    from matplotlib.patches import Ellipse, Rectangle

    fig, ax = plt.subplots(figsize=(PAGE_W / 100, PAGE_H / 100), dpi=150)
    ax.set_xlim(0, PAGE_W); ax.set_ylim(PAGE_H, 0); ax.axis("off")
    plain = lambda s: re.sub(r"<[^>]+>", "\n", s.replace("<br>", "\n")).replace("\n\n", "\n").strip()

    t = EXTRA["title"]; ax.text(t[2], t[3], t[0], fontsize=12, fontweight="bold", color=TEXT, va="top")
    lg = EXTRA["legend"]; ax.text(lg[2], lg[3], re.sub(r"<[^>]+>", "", lg[0]), fontsize=7, color=MUTED, va="top", wrap=True)
    label, bx, by, bw, bh = BOUNDARY
    ax.add_patch(Rectangle((bx, by), bw, bh, fc=PAGE_BG, ec=PRIMARY_DARK, lw=1.2, zorder=0))
    ax.text(bx + bw / 2, by + 10, label, ha="center", va="top", fontsize=10, fontweight="bold", color=PRIMARY_DARK)

    for aid, ucs in LINKS.items():
        for uid in ucs:
            (sx, sy), (tx, ty) = side_point(aid, uid)
            ax.plot([sx, tx], [sy, ty], color=MUTED, lw=0.8, zorder=1)
    for uid, (label, x, y) in USECASES.items():
        ax.add_patch(Ellipse((x + UC_W / 2, y + UC_H / 2), UC_W, UC_H, fc="#FFFFFF", ec=PRIMARY, lw=1.1, zorder=2))
        ax.text(x + UC_W / 2, y + UC_H / 2, plain(label), ha="center", va="center", fontsize=7.5, color=TEXT, zorder=3)
    for aid, (label, x, y) in ACTORS.items():
        cx = x + 20
        ax.add_patch(plt.Circle((cx, y + 10), 9, fc="#FFFFFF", ec=PRIMARY, lw=1.2, zorder=3))
        for xs, ys in (([cx, cx], [y + 19, y + 50]), ([x + 2, x + 38], [y + 30, y + 30]),
                       ([cx, x + 4], [y + 50, y + 80]), ([cx, x + 36], [y + 50, y + 80])):
            ax.plot(xs, ys, color=PRIMARY, lw=1.2, zorder=3)
        ax.text(cx, y + 86, plain(label), ha="center", va="top", fontsize=8.5, color=TEXT, fontweight="bold", zorder=3)
    fig.savefig(path, bbox_inches="tight", facecolor="#FFFFFF")


def check():
    """Ovals must not overlap; every oval must sit inside the boundary; every oval has exactly one actor."""
    problems = []
    items = list(USECASES.items())
    for i, (a, (_, ax_, ay)) in enumerate(items):
        for b, (_, bx_, by_) in items[i + 1:]:
            if ax_ < bx_ + UC_W and bx_ < ax_ + UC_W and ay < by_ + UC_H and by_ < ay + UC_H:
                problems.append(("overlap", a, b))
        _, bx, by, bw, bh = BOUNDARY
        if not (bx < ax_ and ax_ + UC_W < bx + bw and by + 30 < ay and ay + UC_H < by + bh):
            problems.append(("outside boundary", a))
    linked = [u for ucs in LINKS.values() for u in ucs]
    if sorted(linked) != sorted(USECASES):
        problems.append(("link mismatch", set(linked) ^ set(USECASES)))
    return problems


if __name__ == "__main__":
    out, preview = sys.argv[1], sys.argv[2]
    n = build_drawio(out)
    ET.parse(out)
    print("checks:", check() or "all pass")
    build_preview(preview)
    print("actors:", len(ACTORS), "use cases:", len(USECASES), "links:", n)
