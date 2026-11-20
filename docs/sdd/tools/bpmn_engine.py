"""Small BPMN layout engine.

One model (pools, lanes, nodes, flows) is written three ways, so they can never disagree:
  1. draw.io pages using draw.io's own BPMN 2.0 shapes (one <diagram> per page),
  2. a standard BPMN 2.0 XML file per page (opens in bpmn.io / Camunda Modeler, checked with bpmnlint),
  3. a PNG preview per page (matplotlib), because the draw.io desktop renderer is not available here.

Geometry is computed once (absolute page coordinates) and reused by all three writers.
A checker reports overlapping shapes and flow lines that run through other shapes.
"""
import base64
import urllib.parse
import xml.etree.ElementTree as ET
import zlib

# ---------------------------------------------------------------- sizes and colours
POOL_HDR, LANE_HDR, PAD = 30, 30, 10
TASK_W, TASK_H, EV, GW = 140, 80, 36, 50
POOL_GAP = 120            # vertical space between pools (annotations live here)
BAND_W, BAND_GAP = 56, 70  # collapsed external pools, drawn as vertical bands on the right

# Plain black-and-white BPMN (owner preference 2026-11-20): white fills, dark outlines, no colour coding.
INK, MUTED, LINE = "#222222", "#666666", "#333333"
WHITE = "#FFFFFF"
C = {
    "task": (WHITE, LINE),
    "start": (WHITE, LINE),
    "end": (WHITE, LINE),
    "xor": (WHITE, LINE),
    "sub": (WHITE, LINE),
    "pool": (WHITE, LINE),
    "lane": (WHITE, "#999999"),
    "band": (WHITE, LINE),
}

KIND = {  # kind -> (family, bpmn tag, draw.io marker)
    "start": ("event", "startEvent", None),
    "startMsg": ("event", "startEvent", "message"),
    "startCond": ("event", "startEvent", "conditional"),
    "end": ("event", "endEvent", None),
    "user": ("task", "userTask", "user"),
    "service": ("task", "serviceTask", "service"),
    "send": ("task", "sendTask", "send"),
    "rule": ("task", "businessRuleTask", "businessRule"),
    "call": ("task", "callActivity", "abstract"),
    "xor": ("gateway", "exclusiveGateway", None),
    "sub": ("sub", "subProcess", None),
}


class Page:
    def __init__(self, key, title, subtitle, process_title):
        self.key, self.title, self.subtitle, self.process_title = key, title, subtitle, process_title
        self.pools, self.lanes, self.nodes, self.flows = [], {}, {}, []
        self.msgs, self.bands, self.notes = [], [], []
        self.x0, self.y0 = 40, 110

    # ------------------------------------------------------------ model building
    def pool(self, pid, name, lanes, cols, notes_above=False):
        """lanes: [(lane id, name, height, centre-y offset or None)]; cols: column widths."""
        p = dict(id=pid, name=name, lanes=[l[0] for l in lanes], cols=cols, notes_above=notes_above)
        self.pools.append(p)
        for lid, lname, h, cy in lanes:
            self.lanes[lid] = dict(id=lid, name=lname, h=h, cy=cy, pool=pid)
        return p

    def node(self, nid, kind, name, lane, col, dx=0, dy=0, lp="bottom", w=None, h=None, mi=None, parent=None, rx=None, ry=None):
        fam = KIND[kind][0]
        if w is None:
            w = {"event": EV, "task": TASK_W, "gateway": GW}.get(fam)
        if h is None:
            h = {"event": EV, "task": TASK_H, "gateway": GW}.get(fam)
        self.nodes[nid] = dict(id=nid, kind=kind, fam=fam, name=name, lane=lane, col=col, dx=dx, dy=dy,
                               lp=lp, w=w, h=h, mi=mi, parent=parent, rx=rx, ry=ry)

    def inner(self, nid, kind, name, sub, rx, ry, lp="bottom"):
        """Node inside an expanded sub-process; rx, ry = centre relative to the sub-process top-left."""
        self.node(nid, kind, name, None, None, lp=lp, parent=sub, rx=rx, ry=ry)

    def flow(self, src, tgt, name="", cond=False, r=("d", "R", "L"), lab=-0.55):
        self.flows.append(dict(id=f"f_{src}_{tgt}", src=src, tgt=tgt, name=name, cond=cond, r=r, lab=lab))

    def msg(self, src, tgt, name, ycor, side):
        """Message flow between a node and a band. ycor = corridor y spec; side = node side T or B."""
        self.msgs.append(dict(id=f"m_{src}_{tgt}", src=src, tgt=tgt, name=name, ycor=ycor, side=side))

    def band(self, bid, name, y1, y2):
        self.bands.append(dict(id=bid, name=name, y1=y1, y2=y2))

    def note(self, nid, text, target, w=260, h=48, dx=-8, where="below"):
        self.notes.append(dict(id=nid, text=text, target=target, w=w, h=h, dx=dx, where=where))

    # ------------------------------------------------------------ geometry
    def layout(self):
        width = max(POOL_HDR + LANE_HDR + PAD + sum(p["cols"]) + 20 for p in self.pools)
        y = self.y0
        for p in self.pools:
            if p["notes_above"]:
                y += 70
            p.update(x=self.x0, y=y, w=width)
            ly = y
            for lid in p["lanes"]:
                l = self.lanes[lid]
                l.update(x=self.x0 + POOL_HDR, y=ly, w=width - POOL_HDR)
                ly += l["h"]
            p["h"] = ly - y
            p["cx0"] = self.x0 + POOL_HDR + LANE_HDR + PAD
            y = ly + POOL_GAP
        self.height = y - POOL_GAP + 100
        for n in self.nodes.values():
            if n["parent"]:
                continue
            l = self.lanes[n["lane"]]
            p = self.pool_of(n)
            cx = p["cx0"] + sum(p["cols"][:n["col"]]) + p["cols"][n["col"]] / 2 + n["dx"]
            cy = l["y"] + (l["cy"] if l["cy"] is not None else l["h"] / 2) + n["dy"]
            n.update(x=cx - n["w"] / 2, y=cy - n["h"] / 2)
        for n in self.nodes.values():
            if n["parent"]:
                s = self.nodes[n["parent"]]
                n.update(x=s["x"] + n["rx"] - n["w"] / 2, y=s["y"] + n["ry"] - n["h"] / 2)
        bx = self.x0 + width + BAND_GAP
        for b in self.bands:
            b.update(x=bx, w=BAND_W, y=self.yspec(b["y1"]))
            b["h"] = self.yspec(b["y2"]) - b["y"]
        self.width = bx + BAND_W + 40
        for f in self.flows:
            f["pts"] = self.route(f)
        for m in self.msgs:
            m["pts"] = self.route_msg(m)
            node = self.nodes[m["src"] if m["src"] in self.nodes else m["tgt"]]
            p = self.pool_of(node)
            m["upper"] = self.yspec(m["ycor"]) < p["y"] + p["h"] / 2
        for a in self.notes:
            t = self.nodes[a["target"]]
            p = self.pool_of(t)
            a["x"] = t["x"] + t["w"] / 2 + a["dx"]
            if a["where"] == "below":
                a["y"] = p["y"] + p["h"] + 22
                a["line"] = [(t["x"] + t["w"] / 2, t["y"] + t["h"]), (t["x"] + t["w"] / 2, a["y"])]
            else:
                a["y"] = p["y"] - 22 - a["h"]
                a["line"] = [(t["x"] + t["w"] / 2, t["y"]), (t["x"] + t["w"] / 2, a["y"] + a["h"])]
            a["x"] = t["x"] + t["w"] / 2 + a["dx"]

    def pool_of(self, n):
        while n["parent"]:
            n = self.nodes[n["parent"]]
        return next(p for p in self.pools if p["id"] == self.lanes[n["lane"]]["pool"])

    def yspec(self, s):
        if isinstance(s, (int, float)):
            return s
        what, ref, off = s
        if what == "top":
            return self.lanes[ref]["y"] + off
        if what == "bot":
            l = self.lanes[ref]
            return l["y"] + l["h"] + off
        if what == "ptop":
            return next(p for p in self.pools if p["id"] == ref)["y"] + off
        if what == "pbot":
            p = next(p for p in self.pools if p["id"] == ref)
            return p["y"] + p["h"] + off
        if what == "pmid":
            p = next(p for p in self.pools if p["id"] == ref)
            return p["y"] + p["h"] / 2 + off
        raise ValueError(s)

    @staticmethod
    def port(n, side):
        x, y, w, h = n["x"], n["y"], n["w"], n["h"]
        return {"L": (x, y + h / 2), "R": (x + w, y + h / 2), "T": (x + w / 2, y), "B": (x + w / 2, y + h)}[side]

    def route(self, f):
        a, b = self.nodes[f["src"]], self.nodes[f["tgt"]]
        r = f["r"]
        s1, s2 = r[1], r[2]
        p0, pn = self.port(a, s1), self.port(b, s2)
        if r[0] == "d":
            if s1 in "LR" and s2 in "LR":
                if abs(p0[1] - pn[1]) < 0.5:
                    pts = [p0, pn]
                else:
                    mx = (p0[0] + pn[0]) / 2
                    pts = [p0, (mx, p0[1]), (mx, pn[1]), pn]
            elif s1 in "LR":
                pts = [p0, (pn[0], p0[1]), pn]
            elif s2 in "LR":
                pts = [p0, (p0[0], pn[1]), pn]
            else:
                my = (p0[1] + pn[1]) / 2
                pts = [p0, (p0[0], my), (pn[0], my), pn]
        else:  # corridor
            Y = self.yspec(r[3])
            pts = [p0]
            if s1 in "LR":
                x = p0[0] + (20 if s1 == "R" else -20)
                pts += [(x, p0[1]), (x, Y)]
            else:
                pts += [(p0[0], Y)]
            if s2 in "LR":
                x = pn[0] + (-20 if s2 == "L" else 20)
                pts += [(x, Y), (x, pn[1])]
            else:
                pts += [(pn[0], Y)]
            pts.append(pn)
        return simplify(pts)

    def route_msg(self, m):
        Y = self.yspec(m["ycor"])
        band = next((b for b in self.bands if b["id"] in (m["src"], m["tgt"])))
        node = self.nodes[m["tgt"] if m["src"] == band["id"] else m["src"]]
        p = self.port(node, m["side"])
        pts = [p, (p[0], Y), (band["x"], Y)]
        if m["src"] == band["id"]:
            pts = pts[::-1]
        return simplify(pts)

    # ------------------------------------------------------------ label boxes (events and gateways)
    def label_box(self, n):
        if n["fam"] not in ("event", "gateway"):
            return None
        lines = n["name"].split("\n")
        w = max(len(s) for s in lines) * 6.2 + 6
        h = len(lines) * 14
        cx = n["x"] + n["w"] / 2
        if n["lp"] == "top":
            return (cx - w / 2, n["y"] - 4 - h, w, h)
        return (cx - w / 2, n["y"] + n["h"] + 4, w, h)

    # ------------------------------------------------------------ checks
    def check(self):
        problems = []
        boxes = {}
        for n in self.nodes.values():
            boxes[n["id"]] = (n["x"], n["y"], n["w"], n["h"])
        labels = {nid: self.label_box(n) for nid, n in self.nodes.items() if self.label_box(n)}
        ids = list(boxes)
        for i, a in enumerate(ids):
            for b in ids[i + 1:]:
                na, nb = self.nodes[a], self.nodes[b]
                if na["parent"] == b or nb["parent"] == a:
                    continue
                if overlap(boxes[a], boxes[b], 4):
                    problems.append(f"shapes overlap: {a} / {b}")
        for a, lb in labels.items():
            for b, bx in boxes.items():
                if a != b and self.nodes[b]["fam"] != "sub" and overlap(lb, bx, 2):
                    problems.append(f"label of {a} overlaps shape {b}")
            for b, lb2 in labels.items():
                if a < b and overlap(lb, lb2, 2):
                    problems.append(f"labels overlap: {a} / {b}")
        # shapes stay inside their lane (or sub-process)
        for n in self.nodes.values():
            if n["parent"]:
                s = self.nodes[n["parent"]]
                inside = (s["x"], s["y"], s["w"], s["h"])
            else:
                l = self.lanes[n["lane"]]
                inside = (l["x"] + LANE_HDR, l["y"], l["w"] - LANE_HDR, l["h"])
            if not contains(inside, boxes[n["id"]], 6):
                problems.append(f"{n['id']} is not inside its lane or sub-process")
            lb = labels.get(n["id"])
            if lb and not n["parent"] and not contains(inside, lb, 0):
                problems.append(f"label of {n['id']} leaves its lane")
        # lines through shapes and labels
        for f in self.flows + self.msgs:
            ends = {f["src"], f["tgt"]}
            for seg in zip(f["pts"], f["pts"][1:]):
                for nid, bx in boxes.items():
                    if nid in ends or self.nodes[nid]["fam"] == "sub" and nid not in ends and self._inside_sub(f, nid):
                        continue
                    if seg_hits(seg, bx, 2):
                        problems.append(f"{f['id']} runs through {nid}")
                for nid, lb in labels.items():
                    if nid in ends:
                        continue
                    if seg_hits(seg, lb, 1):
                        problems.append(f"{f['id']} runs through the label of {nid}")
        return sorted(set(problems))

    def _inside_sub(self, f, sub_id):
        """A flow between two nodes inside a sub-process may cross the sub-process area."""
        a, b = self.nodes.get(f["src"]), self.nodes.get(f["tgt"])
        return (a and a["parent"] == sub_id) or (b and b["parent"] == sub_id)


# ---------------------------------------------------------------- geometry helpers
def simplify(pts):
    out = []
    for p in pts:
        p = (round(p[0], 1), round(p[1], 1))
        if out and abs(out[-1][0] - p[0]) < 0.5 and abs(out[-1][1] - p[1]) < 0.5:
            continue
        out.append(p)
    i = 1
    while i < len(out) - 1:  # drop middle points of straight runs
        a, b, c = out[i - 1], out[i], out[i + 1]
        if (abs(a[0] - b[0]) < 0.5 and abs(b[0] - c[0]) < 0.5) or (abs(a[1] - b[1]) < 0.5 and abs(b[1] - c[1]) < 0.5):
            out.pop(i)
        else:
            i += 1
    return out


def overlap(a, b, m=0):
    return a[0] < b[0] + b[2] + m and b[0] < a[0] + a[2] + m and a[1] < b[1] + b[3] + m and b[1] < a[1] + a[3] + m


def contains(outer, inner, m):
    return (inner[0] >= outer[0] + m and inner[1] >= outer[1] + m and
            inner[0] + inner[2] <= outer[0] + outer[2] - m and inner[1] + inner[3] <= outer[1] + outer[3] - m)


def seg_hits(seg, box, m):
    (x1, y1), (x2, y2) = seg
    bx, by, bw, bh = box[0] - m, box[1] - m, box[2] + 2 * m, box[3] + 2 * m
    if abs(y1 - y2) < 0.5:  # horizontal
        lo, hi = sorted((x1, x2))
        return by < y1 < by + bh and lo < bx + bw and hi > bx
    lo, hi = sorted((y1, y2))
    return bx < x1 < bx + bw and lo < by + bh and hi > by


# ---------------------------------------------------------------- draw.io writer
EVENT_BASE = ("points=[[0.145,0.145,0],[0.5,0,0],[0.855,0.145,0],[1,0.5,0],[0.855,0.855,0],[0.5,1,0],"
              "[0.145,0.855,0],[0,0.5,0]];shape=mxgraph.bpmn.event;html=1;labelBackgroundColor=none;"
              "align=center;perimeter=ellipsePerimeter;outlineConnect=0;aspect=fixed;fontSize=11;")
GW_BASE = ("points=[[0.25,0.25,0],[0.5,0,0],[0.75,0.25,0],[1,0.5,0],[0.75,0.75,0],[0.5,1,0],[0.25,0.75,0],"
           "[0,0.5,0]];shape=mxgraph.bpmn.gateway2;html=1;labelBackgroundColor=none;align=center;"
           "perimeter=rhombusPerimeter;outlineConnect=0;outline=none;symbol=none;gwType=exclusive;fontSize=11;")
TASK_BASE = ("points=[[0.25,0,0],[0.5,0,0],[0.75,0,0],[1,0.25,0],[1,0.5,0],[1,0.75,0],[0.75,1,0],[0.5,1,0],"
             "[0.25,1,0],[0,0.75,0],[0,0.5,0],[0,0.25,0]];shape=mxgraph.bpmn.task2;whiteSpace=wrap;rectStyle=rounded;"
             "size=10;html=1;expand=0;collapsible=0;fontSize=11;spacingTop=12;")


def label_pos(n):
    if n["lp"] == "top":
        return "verticalLabelPosition=top;verticalAlign=bottom;"
    return "verticalLabelPosition=bottom;verticalAlign=top;"


def drawio_style(n):
    k, fam = n["kind"], n["fam"]
    if fam == "event":
        fill, stroke = C["end"] if k == "end" else C["start"]
        outline = "end" if k == "end" else "standard"
        symbol = {"startMsg": "message", "startCond": "conditional"}.get(k, "general")
        return EVENT_BASE + label_pos(n) + f"outline={outline};symbol={symbol};fillColor={fill};strokeColor={stroke};"
    if fam == "gateway":
        fill, stroke = C["xor"]
        return GW_BASE + label_pos(n) + f"fillColor={fill};strokeColor={stroke};"
    if fam == "sub":
        fill, stroke = C["sub"]
        mi = "isLoopMultiSeq=1;" if n["mi"] == "seq" else ""
        return (TASK_BASE.replace("spacingTop=12;", "") + "taskMarker=abstract;container=1;verticalAlign=top;align=left;"
                f"spacingLeft=10;spacingTop=6;fontStyle=1;{mi}fillColor={fill};strokeColor={stroke};")
    fill, stroke = C["task"]
    marker = KIND[k][2]
    extra = "bpmnShapeType=call;strokeWidth=3;" if k == "call" else ""
    mi = "isLoopMultiSeq=1;" if n["mi"] == "seq" else ""
    return TASK_BASE + f"taskMarker={marker};{extra}{mi}fillColor={fill};strokeColor={stroke};"


def esc_html(s):
    return (s.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;").replace("\n", "<br>"))


def drawio_page(pg, page_id):
    model = ET.Element("mxGraphModel", dx="1600", dy="900", grid="1", gridSize="10", guides="1", tooltips="1",
                       connect="1", arrows="1", fold="1", page="1", pageScale="1", pageWidth=str(int(pg.width)),
                       pageHeight=str(int(pg.height)), math="0", shadow="0", background="#FFFFFF")
    root = ET.SubElement(model, "root")
    ET.SubElement(root, "mxCell", id="0")
    ET.SubElement(root, "mxCell", id="1", parent="0")

    def v(cid, value, style, x, y, w, h, parent="1"):
        c = ET.SubElement(root, "mxCell", id=cid, value=value, style=style, vertex="1", parent=parent)
        ET.SubElement(c, "mxGeometry", x=f"{x:.1f}", y=f"{y:.1f}", width=f"{w:.1f}", height=f"{h:.1f}", **{"as": "geometry"})
        return c

    v("title", f"<b style='font-size:18px'>{esc_html(pg.title)}</b><br><span style='color:{MUTED}'>{esc_html(pg.subtitle)}</span>",
      "text;html=1;align=left;verticalAlign=top;whiteSpace=wrap;fontSize=12;", pg.x0, 24, pg.width - 80, 56)
    abs_pos = {}
    for p in pg.pools:
        fill, stroke = C["pool"]
        v(p["id"], esc_html(p["name"]), f"swimlane;html=1;horizontal=0;startSize={POOL_HDR};fontStyle=1;fontSize=12;"
          f"collapsible=0;swimlaneFillColor=#FFFFFF;fillColor=#FFFFFF;strokeColor={stroke};strokeWidth=1.5;fontColor={INK};whiteSpace=wrap;",
          p["x"], p["y"], p["w"], p["h"])
        abs_pos[p["id"]] = (p["x"], p["y"])
        for lid in p["lanes"]:
            l = pg.lanes[lid]
            lf, ls = C["lane"]
            v(lid, esc_html(l["name"]), f"swimlane;html=1;horizontal=0;startSize={LANE_HDR};fontSize=11;fontStyle=1;"
              f"collapsible=0;fillColor={lf};strokeColor={ls};swimlaneFillColor=#FFFFFF;whiteSpace=wrap;fontColor={INK};",
              l["x"] - p["x"], l["y"] - p["y"], l["w"], l["h"], parent=p["id"])
            abs_pos[lid] = (l["x"], l["y"])
    # sub-processes first (they are containers), then other nodes
    order = sorted(pg.nodes.values(), key=lambda n: (n["fam"] != "sub", n["parent"] is not None))
    for n in order:
        parent = n["parent"] or n["lane"]
        ox, oy = abs_pos[parent]
        v(n["id"], esc_html(n["name"]), drawio_style(n), n["x"] - ox, n["y"] - oy, n["w"], n["h"], parent=parent)
        abs_pos[n["id"]] = (n["x"], n["y"])
    for b in pg.bands:
        fill, stroke = C["band"]
        v(b["id"], f"<b>{esc_html(b['name'])}</b>", f"rounded=0;whiteSpace=wrap;html=1;horizontal=0;fillColor={fill};"
          f"strokeColor={stroke};strokeWidth=1.5;fontSize=12;fontColor={INK};", b["x"], b["y"], b["w"], b["h"])
        abs_pos[b["id"]] = (b["x"], b["y"])

    def edge(eid, value, style, src, tgt, pts, parent, lab=None):
        c = ET.SubElement(root, "mxCell", id=eid, value=esc_html(value), style=style, edge="1", parent=parent,
                          source=src, target=tgt)
        g = ET.SubElement(c, "mxGeometry", relative="1", **{"as": "geometry"})
        if lab is not None and value:
            g.set("x", str(lab))
        ox, oy = abs_pos.get(parent, (0, 0))
        if len(pts) > 2:
            arr = ET.SubElement(g, "Array", **{"as": "points"})
            for x, y in pts[1:-1]:
                ET.SubElement(arr, "mxPoint", x=f"{x - ox:.1f}", y=f"{y - oy:.1f}")
        return c

    def anchor(nid, pt):
        if nid in pg.nodes:
            n = pg.nodes[nid]
        else:
            n = next(b for b in pg.bands if b["id"] == nid)
        return (pt[0] - n["x"]) / n["w"], (pt[1] - n["y"]) / n["h"]

    for f in pg.flows:
        a, b = pg.nodes[f["src"]], pg.nodes[f["tgt"]]
        parent = a["parent"] if a["parent"] and a["parent"] == b["parent"] else pg.pool_of(a)["id"]
        if parent not in abs_pos:
            p = pg.pool_of(a)
            abs_pos[parent] = (p["x"], p["y"])
        ex, ey = anchor(f["src"], f["pts"][0])
        nx, ny = anchor(f["tgt"], f["pts"][-1])
        style = (f"rounded=0;html=1;endArrow=blockThin;endFill=1;endSize=8;fontSize=11;labelBackgroundColor=#FFFFFF;"
                 f"strokeColor={INK};exitX={ex:.3f};exitY={ey:.3f};exitDx=0;exitDy=0;entryX={nx:.3f};entryY={ny:.3f};entryDx=0;entryDy=0;")
        edge(f["id"], f["name"], style, f["src"], f["tgt"], f["pts"], parent, f["lab"])
    for m in pg.msgs:
        ex, ey = anchor(m["src"], m["pts"][0])
        nx, ny = anchor(m["tgt"], m["pts"][-1])
        style = (f"dashed=1;dashPattern=8 4;endArrow=blockThin;endFill=0;startArrow=oval;startFill=0;endSize=8;startSize=6;"
                 f"html=1;rounded=0;fontSize=11;labelBackgroundColor=#FFFFFF;fontColor={MUTED};strokeColor={LINE};"
                 f"exitX={ex:.3f};exitY={ey:.3f};exitDx=0;exitDy=0;entryX={nx:.3f};entryY={ny:.3f};entryDx=0;entryDy=0;")
        c = edge(m["id"], m["name"], style, m["src"], m["tgt"], m["pts"], "1", 0)
        ET.SubElement(c.find("mxGeometry"), "mxPoint", x="0", y="11" if m["upper"] else "-11", **{"as": "offset"})
    for a in pg.notes:
        v(a["id"], "", f"html=1;shape=mxgraph.flowchart.annotation_1;align=left;verticalAlign=middle;"
          f"labelPosition=right;verticalLabelPosition=middle;whiteSpace=wrap;fontSize=11;fontColor={INK};strokeColor={MUTED};"
          "direction=east;", a["x"], a["y"], 14, a["h"])
        txt = v(a["id"] + "_t", esc_html(a["text"]), f"text;html=1;align=left;verticalAlign=middle;whiteSpace=wrap;fontSize=11;fontColor={INK};",
                a["x"] + 16, a["y"], a["w"], a["h"])
        below = a["where"] == "below"
        ent_x = (a["line"][0][0] - a["x"]) / 14
        c = ET.SubElement(root, "mxCell", id=a["id"] + "_as", value="", edge="1", parent="1", source=a["target"], target=a["id"],
                          style=f"html=1;endArrow=none;dashed=1;dashPattern=1 3;strokeColor={MUTED};rounded=0;"
                                f"exitX=0.5;exitY={1 if below else 0};exitDx=0;exitDy=0;entryX={ent_x:.3f};entryY={0 if below else 1};entryDx=0;entryDy=0;")
        ET.SubElement(c, "mxGeometry", relative="1", **{"as": "geometry"})
    return model


def compress(text):
    data = urllib.parse.quote(text, safe="~()*!.'-_")
    co = zlib.compressobj(9, zlib.DEFLATED, -15)
    return base64.b64encode(co.compress(data.encode()) + co.flush()).decode()


def decompress(b64):
    return urllib.parse.unquote(zlib.decompress(base64.b64decode(b64), -15).decode())


def write_drawio(pages, path):
    mx = ET.Element("mxfile", host="app.diagrams.net", agent="SDD BPMN generator", version="29.0.3")
    for i, pg in enumerate(pages):
        model_xml = ET.tostring(drawio_page(pg, i), encoding="unicode")
        packed = compress(model_xml)
        assert decompress(packed) == model_xml
        d = ET.SubElement(mx, "diagram", id=f"bpmn-{pg.key}", name=pg.process_title)
        d.text = packed
    ET.ElementTree(mx).write(path, encoding="utf-8", xml_declaration=False)
    full = open(path, encoding="utf-8").read()
    return "https://app.diagrams.net/#R" + urllib.parse.quote(compress(full), safe="")


# ---------------------------------------------------------------- BPMN 2.0 XML writer
NS = {
    "bpmn": "http://www.omg.org/spec/BPMN/20100524/MODEL",
    "bpmndi": "http://www.omg.org/spec/BPMN/20100524/DI",
    "dc": "http://www.omg.org/spec/DD/20100524/DC",
    "di": "http://www.omg.org/spec/DD/20100524/DI",
    "xsi": "http://www.w3.org/2001/XMLSchema-instance",
}
for k, v_ in NS.items():
    ET.register_namespace(k, v_)


def q(prefix, tag):
    return f"{{{NS[prefix]}}}{tag}"


def plain(s):
    return " ".join(s.split())


def write_bpmn(pg, path):
    defs = ET.Element(q("bpmn", "definitions"), {"id": f"Defs_{pg.key}", "targetNamespace": "https://bestlink.edu.ph/sms2/pms/bpmn",
                                                  "exporter": "SDD BPMN generator", "exporterVersion": "1"})
    messages = {}
    for m in pg.msgs:
        mid = "Msg_" + m["id"]
        messages[m["id"]] = mid
        ET.SubElement(defs, q("bpmn", "message"), id=mid, name=plain(m["name"]))
    collab = ET.SubElement(defs, q("bpmn", "collaboration"), id=f"Collab_{pg.key}")
    for p in pg.pools:
        ET.SubElement(collab, q("bpmn", "participant"), id=p["id"], name=plain(p["name"]), processRef="Proc_" + p["id"])
    for b in pg.bands:
        ET.SubElement(collab, q("bpmn", "participant"), id=b["id"], name=plain(b["name"]))
    for m in pg.msgs:
        ET.SubElement(collab, q("bpmn", "messageFlow"), id=m["id"], name=plain(m["name"]), sourceRef=m["src"],
                      targetRef=m["tgt"], messageRef=messages[m["id"]])
    for a in pg.notes:
        t = ET.SubElement(collab, q("bpmn", "textAnnotation"), id=a["id"])
        ET.SubElement(t, q("bpmn", "text")).text = plain(a["text"])
        ET.SubElement(collab, q("bpmn", "association"), id=a["id"] + "_as", sourceRef=a["target"], targetRef=a["id"],
                      associationDirection="None")
    msg_of_node = {}
    for m in pg.msgs:
        for end in (m["src"], m["tgt"]):
            if end in pg.nodes:
                msg_of_node[end] = messages[m["id"]]

    for p in pg.pools:
        proc = ET.SubElement(defs, q("bpmn", "process"), id="Proc_" + p["id"], name=plain(p["name"]), isExecutable="false")
        ls = ET.SubElement(proc, q("bpmn", "laneSet"), id="LS_" + p["id"])
        for lid in p["lanes"]:
            le = ET.SubElement(ls, q("bpmn", "lane"), id=lid, name=plain(pg.lanes[lid]["name"]))
            for n in pg.nodes.values():
                if n["lane"] == lid and not n["parent"]:
                    ET.SubElement(le, q("bpmn", "flowNodeRef")).text = n["id"]
        containers = {None: proc}
        top = [n for n in pg.nodes.values() if not n["parent"] and pg.lanes[n["lane"]]["pool"] == p["id"]]
        subs = [n for n in top if n["fam"] == "sub"]
        for n in top:
            _bpmn_node(pg, proc, n, msg_of_node)
        for s in subs:
            el = proc.find(f"*[@id='{s['id']}']")
            containers[s["id"]] = el
            for n in pg.nodes.values():
                if n["parent"] == s["id"]:
                    _bpmn_node(pg, el, n, msg_of_node)
            for f in pg.flows:
                if pg.nodes[f["src"]]["parent"] == s["id"]:
                    _bpmn_flow(el, f)
        for f in pg.flows:
            a = pg.nodes[f["src"]]
            if not a["parent"] and pg.lanes[a["lane"]]["pool"] == p["id"]:
                _bpmn_flow(proc, f)

    # ----- diagram interchange
    dia = ET.SubElement(defs, q("bpmndi", "BPMNDiagram"), id=f"Dia_{pg.key}", name=pg.process_title)
    plane = ET.SubElement(dia, q("bpmndi", "BPMNPlane"), id=f"Plane_{pg.key}", bpmnElement=f"Collab_{pg.key}")

    def shape(eid, x, y, w, h, **kw):
        s = ET.SubElement(plane, q("bpmndi", "BPMNShape"), id=eid + "_di", bpmnElement=eid, **kw)
        ET.SubElement(s, q("dc", "Bounds"), x=f"{x:.0f}", y=f"{y:.0f}", width=f"{w:.0f}", height=f"{h:.0f}")
        return s

    def edge(eid, pts, label=None):
        e = ET.SubElement(plane, q("bpmndi", "BPMNEdge"), id=eid + "_di", bpmnElement=eid)
        for x, y in pts:
            ET.SubElement(e, q("di", "waypoint"), x=f"{x:.0f}", y=f"{y:.0f}")
        if label:
            lab = ET.SubElement(e, q("bpmndi", "BPMNLabel"))
            ET.SubElement(lab, q("dc", "Bounds"), x=f"{label[0]:.0f}", y=f"{label[1]:.0f}", width=f"{label[2]:.0f}", height=f"{label[3]:.0f}")

    for p in pg.pools:
        shape(p["id"], p["x"], p["y"], p["w"], p["h"], isHorizontal="true")
        for lid in p["lanes"]:
            l = pg.lanes[lid]
            shape(lid, l["x"], l["y"], l["w"], l["h"], isHorizontal="true")
    for b in pg.bands:
        shape(b["id"], b["x"], b["y"], b["w"], b["h"], isHorizontal="false")
    for n in pg.nodes.values():
        kw = {"isExpanded": "true"} if n["fam"] == "sub" else {}
        s = shape(n["id"], n["x"], n["y"], n["w"], n["h"], **kw)
        lb = pg.label_box(n)
        if lb:
            lab = ET.SubElement(s, q("bpmndi", "BPMNLabel"))
            ET.SubElement(lab, q("dc", "Bounds"), x=f"{lb[0]:.0f}", y=f"{lb[1]:.0f}", width=f"{lb[2]:.0f}", height=f"{lb[3]:.0f}")
    for f in pg.flows:
        edge(f["id"], f["pts"], flow_label_box(f) if f["name"] else None)
    for m in pg.msgs:
        edge(m["id"], m["pts"], msg_label_box(m))
    for a in pg.notes:
        shape(a["id"], a["x"], a["y"], a["w"] + 16, a["h"])
        edge(a["id"] + "_as", a["line"])
    ET.ElementTree(defs).write(path, encoding="UTF-8", xml_declaration=True)


def _bpmn_node(pg, parent_el, n, msg_of_node):
    tag = KIND[n["kind"]][1]
    attrs = {"id": n["id"], "name": plain(n["name"])}
    if n["kind"] == "send" and n["id"] in msg_of_node:
        attrs["messageRef"] = msg_of_node[n["id"]]
    if n["kind"] == "call":
        attrs["calledElement"] = n.get("called", "SPEC-30")
    if n["fam"] == "gateway":
        pass
    el = ET.SubElement(parent_el, q("bpmn", tag), attrs)
    for f in pg.flows:
        if f["tgt"] == n["id"]:
            ET.SubElement(el, q("bpmn", "incoming")).text = f["id"]
    for f in pg.flows:
        if f["src"] == n["id"]:
            ET.SubElement(el, q("bpmn", "outgoing")).text = f["id"]
    if n["kind"] == "startMsg":
        ET.SubElement(el, q("bpmn", "messageEventDefinition"), id="MED_" + n["id"], messageRef=msg_of_node[n["id"]])
    if n["kind"] == "startCond":
        ced = ET.SubElement(el, q("bpmn", "conditionalEventDefinition"), id="CED_" + n["id"])
        c = ET.SubElement(ced, q("bpmn", "condition"), {q("xsi", "type"): "bpmn:tFormalExpression"})
        c.text = plain(n["name"])
    if n["mi"] == "seq":
        ET.SubElement(el, q("bpmn", "multiInstanceLoopCharacteristics"), isSequential="true")


def _bpmn_flow(parent_el, f):
    el = ET.SubElement(parent_el, q("bpmn", "sequenceFlow"), {"id": f["id"], "sourceRef": f["src"], "targetRef": f["tgt"],
                                                               **({"name": plain(f["name"])} if f["name"] else {})})
    if f["cond"]:
        c = ET.SubElement(el, q("bpmn", "conditionExpression"), {q("xsi", "type"): "bpmn:tFormalExpression"})
        c.text = plain(f["name"])


def flow_label_box(f):
    (x1, y1), (x2, y2) = f["pts"][0], f["pts"][1]
    w = len(f["name"]) * 6.2 + 8
    if abs(y1 - y2) < 0.5:   # horizontal first segment: label above it
        return (min(x1, x2) + 6, y1 - 18, w, 14)
    return (x1 + 6, min(y1, y2) + 6 if y2 > y1 else max(y1, y2) - 24, w, 14)


def msg_label_box(m):
    pts = m["pts"]
    longest = max(zip(pts, pts[1:]), key=lambda s: abs(s[0][0] - s[1][0]) + abs(s[0][1] - s[1][1]))
    (x1, y1), (x2, y2) = longest
    w = len(m["name"]) * 6.0 + 8
    y = (y1 + y2) / 2 + 4 if m.get("upper") else (y1 + y2) / 2 - 18
    return ((x1 + x2) / 2 - w / 2, y, w, 14)
