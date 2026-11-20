"""
Build DG-01 (system context) as a draw.io file, plus a PNG preview.

The node and edge lists below are the single source for the draw.io diagram and
mirror the Mermaid version in SPEC-00 §8. Change them here and re-run.

Edges are straight lines between fixed connection points ("ports") on each box,
so the PNG preview is drawn the same way draw.io will draw the diagram.

Usage: python3 build_dg01.py <out.drawio> <preview.png>
"""
import re
import sys
import math
import xml.etree.ElementTree as ET

# Palette from the project's theme.css (no new colours).
PRIMARY, PRIMARY_DARK = "#1E40AF", "#1E3A8A"
PAGE_BG, TEXT, MUTED = "#F1F5FB", "#334155", "#64748B"
FONT = "fontFamily=Inter;"

STYLE = {
    "pms":   f"rounded=1;arcSize=6;whiteSpace=wrap;html=1;fillColor={PRIMARY};strokeColor={PRIMARY_DARK};fontColor=#FFFFFF;fontSize=15;fontStyle=1;{FONT}",
    "staff": f"rounded=1;arcSize=12;whiteSpace=wrap;html=1;fillColor=#FFFFFF;strokeColor={PRIMARY};fontColor={TEXT};fontSize=13;{FONT}",
    "ext":   f"rounded=1;arcSize=12;whiteSpace=wrap;html=1;fillColor={PAGE_BG};strokeColor={MUTED};dashed=1;fontColor={TEXT};fontSize=13;{FONT}",
    "actor": f"shape=umlActor;verticalLabelPosition=bottom;verticalAlign=top;html=1;strokeColor={PRIMARY};fillColor=#FFFFFF;fontColor={TEXT};fontSize=13;{FONT}",
    "group": f"rounded=1;arcSize=4;whiteSpace=wrap;html=1;fillColor=none;strokeColor={MUTED};dashed=1;verticalAlign=top;align=left;spacingLeft=10;spacingTop=4;fontColor={MUTED};fontSize=12;fontStyle=1;{FONT}",
    "title": f"text;html=1;align=left;verticalAlign=top;fontColor={TEXT};fontSize=18;fontStyle=1;{FONT}",
    "note":  f"text;html=1;align=left;verticalAlign=top;whiteSpace=wrap;fontColor={MUTED};fontSize=11;{FONT}",
}

# id: (label, kind, x, y, w, h)
NODES = {
    "title": ("DG-01 · System Context: SMS2 Payment Management System (TARGET)", "title", 40, 10, 900, 30),
    "grp":   ("PMS STAFF", "group", 120, 300, 260, 430),
    "AA":    ("Accounting Admin", "staff", 150, 340, 200, 60),
    "AO":    ("Accounting Officer", "staff", 150, 435, 200, 60),
    "CA":    ("Cashier", "staff", 150, 530, 200, 60),
    "MA":    ("MIS Admin", "staff", 150, 625, 200, 60),
    "STU":   ("Student", "actor", 70, 60, 40, 80),
    "SP":    ("Student Portal<br>(other department)", "ext", 400, 70, 220, 70),
    "ENR":   ("Enrollment Department", "ext", 700, 70, 220, 70),
    "REG":   ("Registrar", "ext", 1000, 70, 220, 70),
    "CUR":   ("Curriculum Department", "ext", 1300, 70, 220, 70),
    "PMS":   ("SMS2 Payment Management System<br><span style='font-weight:normal;font-size:12px'>10 services + API gateway (TARGET)</span>", "pms", 780, 440, 420, 170),
    "PM":    ("PayMongo<br>(QR Ph)", "ext", 1440, 330, 220, 70),
    "GCV":   ("Google Cloud Vision<br>(OCR, paused)", "ext", 1440, 450, 220, 70),
    "AUB":   ("AUB Bank", "ext", 1440, 570, 220, 70),
    "SMTP":  ("Email (SMTP)", "ext", 1440, 690, 220, 70),
    "CORE":  ("Core / SMS2", "ext", 880, 800, 220, 70),
    "legend": ("<b>Legend</b> · Blue: the PMS · White: people · Dashed grey boxes: external systems owned by others. "
               "Arrows show the direction data moves; a two-headed arrow means both ways. "
               "All flows are TARGET unless SPEC-00 §5 marks them ACTUAL. Source: SPEC-00 §4, §5, §8.",
               "note", 40, 900, 1100, 40),
}

# (source, target, label, both_ways, dashed, source_port, target_port, label_t, waypoints)
#  port    = (fx, fy) as a fraction of the box: (0,0) top-left .. (1,1) bottom-right
#  label_t = where the label sits along the line: 0 = source end, 1 = target end
EDGES = [
    ("AA", "PMS", "terms, fee setup, school-item prices,<br>financial dashboards", False, False, (1, .5), (0, .15), .5, None),
    ("AO", "PMS", "billing exceptions, concern review,<br>reconciliation, adjustments", False, False, (1, .5), (0, .38), .5, None),
    ("CA", "PMS", "walk-in collection, receipts,<br>school sales", False, False, (1, .5), (0, .62), .5, None),
    ("MA", "PMS", "staff accounts, roles,<br>integration settings", False, False, (1, .5), (0, .85), .5, None),
    ("STU", "SP", "views balance, pays online,<br>uploads evidence", False, False, (1, .5), (0, .5), .5, None),
    ("STU", "CA", "pays in person", False, True, (0, .5), (0, .5), .5, [(40, 100), (40, 560)]),
    ("SP", "PMS", "/api/v1: balances, SOA, history,<br>pay requests, concerns", True, False, (.5, 1), (.12, 0), .35, None),
    ("ENR", "PMS", "in: student at Payment step<br>out: payment step complete", True, False, (.5, 1), (.37, 0), .62, None),
    ("REG", "PMS", "student info,<br>program, year level", False, False, (.5, 1), (.63, 0), .35, None),
    ("CUR", "PMS", "units per program<br>and term", False, False, (.5, 1), (.88, 0), .62, None),
    ("CORE", "PMS", "staff identity (today)", True, False, (.5, 0), (.5, 1), .5, None),
    ("PMS", "PM", "QR Ph request /<br>signed webhook", True, False, (1, .15), (0, .5), .55, None),
    ("PMS", "GCV", "receipt image /<br>extracted text", True, False, (1, .38), (0, .5), .55, None),
    ("AUB", "PMS", "bank statement file", False, False, (0, .5), (1, .62), .45, None),
    ("PMS", "SMTP", "confirmations, receipts", False, False, (1, .85), (0, .5), .55, None),
]
PAGE_W, PAGE_H = 1700, 960


def port_xy(node_id, port):
    _, _, x, y, w, h = NODES[node_id]
    return x + port[0] * w, y + port[1] * h


def path_points(edge):
    s, t, _, _, _, sp, tp, _, wps = edge
    return [port_xy(s, sp)] + list(wps or []) + [port_xy(t, tp)]


def point_at(points, frac):
    """Point at a fraction of the total polyline length (draw.io places edge labels the same way)."""
    segs = [math.dist(a, b) for a, b in zip(points, points[1:])]
    remaining = sum(segs) * frac
    for (a, b), length in zip(zip(points, points[1:]), segs):
        if remaining <= length:
            r = remaining / length if length else 0
            return a[0] + (b[0] - a[0]) * r, a[1] + (b[1] - a[1]) * r
        remaining -= length
    return points[-1]


def build_drawio(path):
    mxfile = ET.Element("mxfile", host="app.diagrams.net", agent="SDD-T01 generator", version="29.0.3")
    diagram = ET.SubElement(mxfile, "diagram", id="DG-01", name="DG-01 System Context")
    model = ET.SubElement(diagram, "mxGraphModel", dx="1400", dy="900", grid="1", gridSize="10",
                          guides="1", tooltips="1", connect="1", arrows="1", fold="1", page="1",
                          pageScale="1", pageWidth=str(PAGE_W), pageHeight=str(PAGE_H), math="0", shadow="0")
    root = ET.SubElement(model, "root")
    ET.SubElement(root, "mxCell", id="0")
    ET.SubElement(root, "mxCell", id="1", parent="0")

    for nid, (label, kind, x, y, w, h) in NODES.items():
        cell = ET.SubElement(root, "mxCell", id=nid, value=label, style=STYLE[kind], vertex="1", parent="1")
        ET.SubElement(cell, "mxGeometry", x=str(x), y=str(y), width=str(w), height=str(h), **{"as": "geometry"})

    for i, e in enumerate(EDGES, start=1):
        s, t, label, both, dashed, sp, tp, lt, wps = e
        style = (f"edgeStyle=none;html=1;strokeColor={MUTED};fontColor={TEXT};fontSize=11;{FONT}"
                 "labelBackgroundColor=#FFFFFF;endArrow=classic;endFill=1;"
                 f"exitX={sp[0]};exitY={sp[1]};exitDx=0;exitDy=0;entryX={tp[0]};entryY={tp[1]};entryDx=0;entryDy=0;"
                 + ("startArrow=classic;startFill=1;" if both else "startArrow=none;")
                 + ("dashed=1;" if dashed else ""))
        cell = ET.SubElement(root, "mxCell", id=f"e{i}", value=label, style=style, edge="1",
                             parent="1", source=s, target=t)
        # For edges, geometry x is the label position along the edge: -1 = source, 0 = middle, 1 = target.
        geo = ET.SubElement(cell, "mxGeometry", x=f"{2 * lt - 1:.2f}", relative="1", **{"as": "geometry"})
        if wps:
            arr = ET.SubElement(geo, "Array", **{"as": "points"})
            for px, py in wps:
                ET.SubElement(arr, "mxPoint", x=str(px), y=str(py))

    ET.ElementTree(mxfile).write(path, encoding="utf-8", xml_declaration=False)


def build_preview(path):
    import matplotlib
    matplotlib.use("Agg")
    import matplotlib.pyplot as plt
    from matplotlib.patches import FancyBboxPatch, FancyArrowPatch

    fig, ax = plt.subplots(figsize=(PAGE_W / 100, PAGE_H / 100), dpi=150)
    ax.set_xlim(0, PAGE_W); ax.set_ylim(PAGE_H, 0); ax.axis("off")

    def plain(s):
        return re.sub(r"<[^>]+>", "\n", s.replace("<br>", "\n")).replace("\n\n", "\n").strip()

    for nid, (label, kind, x, y, w, h) in NODES.items():
        if kind == "title":
            ax.text(x, y, plain(label), fontsize=12, fontweight="bold", color=TEXT, va="top"); continue
        if kind == "note":
            ax.text(x, y, re.sub(r"<[^>]+>", "", label), fontsize=7, color=MUTED, va="top", wrap=True); continue
        if kind == "actor":  # stick figure, label underneath (like draw.io's umlActor)
            cx = x + w / 2
            ax.add_patch(plt.Circle((cx, y + 10), 9, fc="#FFFFFF", ec=PRIMARY, lw=1.2))
            ax.plot([cx, cx], [y + 19, y + 50], color=PRIMARY, lw=1.2)
            ax.plot([x + 2, x + w - 2], [y + 30, y + 30], color=PRIMARY, lw=1.2)
            ax.plot([cx, x + 4], [y + 50, y + h], color=PRIMARY, lw=1.2)
            ax.plot([cx, x + w - 4], [y + 50, y + h], color=PRIMARY, lw=1.2)
            ax.text(cx, y + h + 6, label, ha="center", va="top", fontsize=9, color=TEXT); continue
        fc = {"pms": PRIMARY, "staff": "#FFFFFF", "ext": PAGE_BG, "group": "none"}[kind]
        ec = PRIMARY_DARK if kind == "pms" else (PRIMARY if kind == "staff" else MUTED)
        ax.add_patch(FancyBboxPatch((x, y), w, h, boxstyle="round,pad=0,rounding_size=8", fc=fc, ec=ec,
                                    ls="--" if kind in ("ext", "group") else "-", lw=1.2, zorder=1))
        if kind == "group":
            ax.text(x + 10, y + 8, label, fontsize=8, fontweight="bold", color=MUTED, va="top")
        else:
            ax.text(x + w / 2, y + h / 2, plain(label), ha="center", va="center", fontsize=9, zorder=3,
                    color="#FFFFFF" if kind == "pms" else TEXT, fontweight="bold" if kind == "pms" else "normal")

    for e in EDGES:
        s, t, label, both, dashed, sp, tp, lt, wps = e
        pts = path_points(e)
        ls = (0, (4, 3)) if dashed else "-"
        for a, b in zip(pts[:-2], pts[1:-1]):          # every segment except the last
            ax.plot([a[0], b[0]], [a[1], b[1]], color=MUTED, lw=0.9, ls=ls, zorder=0)
        ax.add_patch(FancyArrowPatch(pts[-2], pts[-1], arrowstyle="<|-|>" if both else "-|>",
                                     mutation_scale=9, color=MUTED, lw=0.9, ls=ls, zorder=0))
        lx, ly = point_at(pts, lt)
        ax.text(lx, ly, plain(label), ha="center", va="center", fontsize=7, color=TEXT,
                bbox=dict(fc="#FFFFFF", ec="none", pad=1.0), zorder=2)
    fig.savefig(path, bbox_inches="tight", facecolor="#FFFFFF")


def check_overlaps():
    """Boxes must not overlap each other (the group box is meant to contain the staff boxes)."""
    boxes = {k: v for k, v in NODES.items() if v[1] not in ("group", "note", "title")}
    keys, problems = list(boxes), []
    for i, a in enumerate(keys):
        for b in keys[i + 1:]:
            _, _, ax_, ay, aw, ah = boxes[a]
            _, _, bx, by, bw, bh = boxes[b]
            if ax_ < bx + bw and bx < ax_ + aw and ay < by + bh and by < ay + ah:
                problems.append((a, b))
    return problems


if __name__ == "__main__":
    out, preview = sys.argv[1], sys.argv[2]
    build_drawio(out)
    ET.parse(out)  # proves the XML is well formed
    print("overlaps:", check_overlaps() or "none")
    build_preview(preview)
    print("boxes:", len([n for n in NODES if NODES[n][1] not in ("group", "note", "title")]), "edges:", len(EDGES))
