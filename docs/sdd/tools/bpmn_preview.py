"""PNG previews of the BPMN pages, drawn from the same geometry as the draw.io and .bpmn files."""
import os
import sys
import textwrap

import matplotlib
matplotlib.use("Agg")
import matplotlib.pyplot as plt
from matplotlib.patches import Circle, FancyBboxPatch, Polygon, Rectangle

from bpmn_engine import C, INK, LINE, MUTED, POOL_HDR, LANE_HDR
from build_bpmn import PAGES

SCALE = 100  # pixels per inch at dpi 100


def draw(pg, path):
    fig = plt.figure(figsize=(pg.width / SCALE, pg.height / SCALE), dpi=110)
    ax = fig.add_axes([0, 0, 1, 1])
    ax.set_xlim(0, pg.width)
    ax.set_ylim(pg.height, 0)
    ax.axis("off")
    ax.text(pg.x0, 30, pg.title, fontsize=15, fontweight="bold", color=INK, va="top")
    ax.text(pg.x0, 58, pg.subtitle, fontsize=9, color=MUTED, va="top")

    for p in pg.pools:
        ax.add_patch(Rectangle((p["x"], p["y"]), p["w"], p["h"], fc="#FFFFFF", ec=C["pool"][1], lw=1.5))
        ax.add_patch(Rectangle((p["x"], p["y"]), POOL_HDR, p["h"], fc="#FFFFFF", ec=C["pool"][1], lw=1.5))
        ax.text(p["x"] + POOL_HDR / 2, p["y"] + p["h"] / 2, p["name"], rotation=90, ha="center", va="center",
                fontsize=9, fontweight="bold", color=INK)
        for lid in p["lanes"]:
            l = pg.lanes[lid]
            ax.add_patch(Rectangle((l["x"], l["y"]), l["w"], l["h"], fc="none", ec=C["lane"][1], lw=1))
            ax.add_patch(Rectangle((l["x"], l["y"]), LANE_HDR, l["h"], fc=C["lane"][0], ec=C["lane"][1], lw=1))
            ax.text(l["x"] + LANE_HDR / 2, l["y"] + l["h"] / 2, "\n".join(textwrap.wrap(l["name"], 26)), rotation=90,
                    ha="center", va="center", fontsize=7.5, fontweight="bold", color=INK)
    for b in pg.bands:
        ax.add_patch(Rectangle((b["x"], b["y"]), b["w"], b["h"], fc=C["band"][0], ec=C["band"][1], lw=1.5))
        ax.text(b["x"] + b["w"] / 2, b["y"] + b["h"] / 2, b["name"], rotation=90, ha="center", va="center",
                fontsize=9, fontweight="bold", color=INK)

    # sub-processes first so their children sit on top
    for n in sorted(pg.nodes.values(), key=lambda n: n["fam"] != "sub"):
        x, y, w, h = n["x"], n["y"], n["w"], n["h"]
        fam, kind = n["fam"], n["kind"]
        if fam == "sub":
            ax.add_patch(FancyBboxPatch((x, y), w, h, boxstyle="round,pad=0,rounding_size=10", fc="#FFFFFF",
                                        ec=C["sub"][1], lw=1.5))
            ax.text(x + 10, y + 8, n["name"], fontsize=8.5, fontweight="bold", va="top", color=INK)
            mi(ax, x + w / 2, y + h - 12)
        elif fam == "task":
            ax.add_patch(FancyBboxPatch((x, y), w, h, boxstyle="round,pad=0,rounding_size=10", fc=C["task"][0],
                                        ec=C["task"][1], lw=3 if kind == "call" else 1.2, zorder=3))
            ax.text(x + w / 2, y + h / 2 + 5, "\n".join(textwrap.wrap(n["name"], 24)), ha="center", va="center",
                    fontsize=7.2, color=INK, zorder=4)
            marker(ax, kind, x + 7, y + 6)
            if n["mi"] == "seq":
                mi(ax, x + w / 2, y + h - 10)
        elif fam == "event":
            fill, stroke = C["end"] if kind == "end" else C["start"]
            ax.add_patch(Circle((x + w / 2, y + h / 2), w / 2, fc=fill, ec=stroke, lw=3 if kind == "end" else 1.3, zorder=3))
            if kind == "startMsg":
                ax.add_patch(Rectangle((x + w / 2 - 9, y + h / 2 - 6), 18, 12, fc="#FFFFFF", ec=stroke, lw=1, zorder=4))
                ax.plot([x + w / 2 - 9, x + w / 2, x + w / 2 + 9], [y + h / 2 - 6, y + h / 2 + 1, y + h / 2 - 6], color=stroke, lw=1, zorder=5)
            if kind == "startCond":
                ax.add_patch(Rectangle((x + w / 2 - 8, y + h / 2 - 9), 16, 18, fc="#FFFFFF", ec=stroke, lw=1, zorder=4))
                for k in range(4):
                    ax.plot([x + w / 2 - 5, x + w / 2 + 5], [y + h / 2 - 5 + k * 3.5] * 2, color=stroke, lw=0.8, zorder=5)
            label(ax, pg, n)
        elif fam == "gateway":
            cx, cy = x + w / 2, y + h / 2
            ax.add_patch(Polygon([(cx, y), (x + w, cy), (cx, y + h), (x, cy)], closed=True, fc=C["xor"][0], ec=C["xor"][1], lw=1.3, zorder=3))
            ax.plot([cx - 8, cx + 8], [cy - 8, cy + 8], color=C["xor"][1], lw=2.2, zorder=4)
            ax.plot([cx - 8, cx + 8], [cy + 8, cy - 8], color=C["xor"][1], lw=2.2, zorder=4)
            label(ax, pg, n)

    for f in pg.flows:
        xs, ys = zip(*f["pts"])
        ax.plot(xs, ys, color=INK, lw=1.1, zorder=2)
        arrow(ax, f["pts"][-2], f["pts"][-1], INK, True)
        if f["name"]:
            (x1, y1), (x2, y2) = f["pts"][0], f["pts"][1]
            if abs(y1 - y2) < 0.5:
                ax.text(min(x1, x2) + 6, y1 - 4, f["name"], fontsize=7, color=INK, va="bottom", zorder=6,
                        bbox=dict(fc="#FFFFFF", ec="none", pad=0.6))
            else:
                ax.text(x1 + 5, (y1 + y2) / 2, f["name"], fontsize=7, color=INK, va="center", zorder=6,
                        bbox=dict(fc="#FFFFFF", ec="none", pad=0.6))
    for m in pg.msgs:
        xs, ys = zip(*m["pts"])
        ax.plot(xs, ys, color=LINE, lw=1.1, ls=(0, (6, 3)), zorder=2)
        ax.add_patch(Circle(m["pts"][0], 3.5, fc="#FFFFFF", ec=LINE, lw=1, zorder=5))
        arrow(ax, m["pts"][-2], m["pts"][-1], LINE, False)
        pts = m["pts"]
        (x1, y1), (x2, y2) = max(zip(pts, pts[1:]), key=lambda s: abs(s[0][0] - s[1][0]) + abs(s[0][1] - s[1][1]))
        ax.text((x1 + x2) / 2, y1 + (4 if m["upper"] else -3), m["name"], fontsize=7, color=MUTED, ha="center",
                va="top" if m["upper"] else "bottom", style="italic",
                zorder=6, bbox=dict(fc="#FFFFFF", ec="none", pad=0.6))
    for a in pg.notes:
        (x1, y1), (x2, y2) = a["line"]
        ax.plot([x1, x2], [y1, y2], color=MUTED, lw=1, ls=(0, (1, 2)), zorder=1)
        ax.plot([a["x"] + 10, a["x"], a["x"], a["x"] + 10], [a["y"], a["y"], a["y"] + a["h"], a["y"] + a["h"]],
                color=MUTED, lw=1.2)
        ax.text(a["x"] + 16, a["y"] + a["h"] / 2, "\n".join(textwrap.wrap(a["text"], int(a["w"] / 5.6))), fontsize=7.2,
                color=INK, va="center")
    fig.savefig(path, dpi=110)
    plt.close(fig)


def label(ax, pg, n):
    lb = pg.label_box(n)
    if not lb or not n["name"]:
        return
    ax.text(lb[0] + lb[2] / 2, lb[1] + lb[3] / 2, n["name"], ha="center", va="center", fontsize=7, color=INK, zorder=6)


def arrow(ax, a, b, color, filled):
    ax.annotate("", xy=b, xytext=a, arrowprops=dict(arrowstyle="-|>" if filled else "-|>", color=color, lw=1.1,
                                                    mutation_scale=10, fc=color if filled else "#FFFFFF",
                                                    shrinkA=0, shrinkB=0), zorder=6)


def mi(ax, cx, y):
    for k in (-4, 0, 4):
        ax.plot([cx - 6, cx + 6], [y + k, y + k], color=INK, lw=1.4, zorder=5)


def marker(ax, kind, x, y):
    s = {"user": "user", "service": "service", "send": "send", "rule": "rule", "call": "call"}.get(kind)
    if s:
        ax.text(x, y, s, fontsize=5.5, color=C["task"][1], va="top", ha="left", zorder=5, fontweight="bold")


if __name__ == "__main__":
    # Default: write straight into docs/sdd/diagrams next to this tools folder.
    out = sys.argv[1] if len(sys.argv) > 1 else os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "diagrams")
    names = {"fee-setup": "DG-06.1-bpmn-fee-setup", "student-billing": "DG-06.2-bpmn-student-billing",
             "billing-during-term": "DG-06.3-bpmn-billing-during-term"}
    for pg in PAGES:
        pg.layout()
        draw(pg, f"{out}/{names[pg.key]}-preview.png")
        print("preview", names[pg.key])
