"""Offline PDF diagram geometry. Candidates require visual confirmation."""
import ctypes
from collections import defaultdict
from contextlib import closing
import math

from pypdfium2 import raw


def paths(page):
    x0, _, _, top = page.get_bbox()
    budget = 32000
    for i, obj in enumerate(page.get_objects(filter=(raw.FPDF_PAGEOBJ_PATH,), max_depth=4)):
        n = raw.FPDFPath_CountSegments(obj.raw)
        if i >= 4096 or n > budget:
            return
        if not 2 <= n <= 256:
            continue
        budget -= n
        matrix = obj.get_matrix()
        parent = obj.container
        while parent:
            matrix = matrix.multiply(parent.get_matrix())
            parent = parent.container
        runs = []
        for j in range(n):
            segment = raw.FPDFPath_GetPathSegment(obj.raw, j)
            if not segment:
                break
            kind = raw.FPDFPathSegment_GetType(segment)
            if kind == raw.FPDF_SEGMENT_MOVETO:
                runs.append([])
            x, y = ctypes.c_float(), ctypes.c_float()
            if not runs or not raw.FPDFPathSegment_GetPoint(segment, x, y):
                break
            a, b = matrix.on_point(x.value, y.value)
            if not math.isfinite(a+b):
                break
            runs[-1].append((round(a-x0, 3), round(top-b, 3)))
        else:
            yield runs


def bounds(points):
    xs, ys = zip(*points)
    return min(xs), min(ys), max(xs), max(ys)


def compound_arrow(shaft, head):
    # Closed, narrow ribbon followed by a triangular or outlined head.
    if len(shaft) < 4 or len(head) < 4 or shaft[0] != shaft[-1] or head[0] != head[-1]:
        return
    a, tip, b = head[:3]
    base = ((a[0]+b[0])/2, (a[1]+b[1])/2)
    width, length = math.dist(a, b), math.dist(tip, base)
    if not (2 <= width <= 24 and .45*width <= length <= 2*width
            and abs(math.dist(a, tip)-math.dist(b, tip)) < width*.15):
        return
    if math.dist(shaft[0], shaft[-2]) > width*.6:
        return
    tail = tuple((x+y)/2 for x, y in zip(shaft[0], shaft[-2]))
    if (math.dist(tail, tip) > length and min(math.dist(p, tip) for p in shaft) < length*.9
            and all(math.dist(p, tip) <= width*1.6 for p in head)):
        return tail, tip


def network(nodes, lines, compound):
    # Use endpoint adjacency. Crossing lines alone do not form a junction.
    graph = defaultdict(set)
    fins = defaultdict(set)
    for a, b in lines:
        dx, dy = abs(a[0]-b[0]), abs(a[1]-b[1])
        if max(dx, dy) < .5 or any(l-.05 <= a[0] <= r+.05 and t-.05 <= a[1] <= btm+.05
                                     and l-.05 <= b[0] <= r+.05 and t-.05 <= b[1] <= btm+.05
                                     for l, t, r, btm in nodes):
            continue
        target = graph if min(dx, dy) < .15 else fins
        target[a].add(b)
        target[b].add(a)

    def at(point, margin=2):
        x, y = point
        matches = []
        for i, (l, t, r, b) in enumerate(nodes):
            if nodes[(l, t, r, b)] == "oval":
                radius = math.hypot((2*x-l-r)/(r-l), (2*y-t-b)/(b-t))
                if abs(radius-1)*min(r-l, b-t)/2 <= margin:
                    matches.append(i)
            elif (l-margin <= x <= r+margin and t-margin <= y <= b+margin
                    and min(abs(l-x), abs(r-x), abs(t-y), abs(b-y)) <= margin):
                matches.append(i)
        return matches

    # A bend may have a small overlap where two strokes meet.
    nearby = defaultdict(list)
    for p in graph:
        nearby[round(p[0]), round(p[1])].append(p)

    def sources(point):
        seen = {point}
        todo = [point]
        found = set()
        while todo:
            current = todo.pop()
            if len(seen) > 160:
                return set()
            if current != point and current in fins and len(fins[current]) == 2:
                continue
            if current != point and (hits := at(current)):
                found.update(hits)
                continue
            x, y = map(round, current)
            for i in range(x-1, x+2):
                for j in range(y-1, y+2):
                    for neighbor in nearby.get((i, j), ()):
                        if math.dist(current, neighbor) <= .95:
                            for q in graph[neighbor] - seen:
                                seen.add(q)
                                todo.append(q)
        return found

    for tip, wings in fins.items():
        if len(wings) != 2 or len(graph.get(tip, ())) != 1:
            continue
        a, b = wings
        if abs(math.dist(a, tip)-math.dist(b, tip)) > .3 or not 1 < math.dist(a, b) < 16:
            continue
        base = tuple((x+y)/2 for x, y in zip(a, b))
        stem, = graph[tip]
        if (math.dist(base, tip) < 1 or math.dist(base, stem) >= math.dist(tip, stem)
                or abs(math.dist(base, stem)+math.dist(base, tip)-math.dist(tip, stem)) > .15):
            continue
        hits = at(tip)
        if len(hits) == 1 and len(origins := sources(tip)) == 1:
            yield next(iter(origins)), hits[0]
    for tail, tip in compound:
        a, b = at(tail, 6), at(tip)
        if len(a) == len(b) == 1:
            yield a[0], b[0]


def directed_links(page):
    """Report only directed connections between distinct, enclosed nodes."""
    if page.get_rotation():
        return []
    width, height = page.get_size()
    nodes, lines, compound = {}, set(), set()
    for runs in paths(page):
        if len(runs) == 2:
            if edge := compound_arrow(*runs):
                compound.add(edge)
        elif len(runs) == 1:
            p = runs[0]
            if len(p) == 2:
                lines.add(tuple(p))
            elif len(p) >= 5 and math.dist(p[0], p[-1]) < .2:
                rect = bounds(p)
                x, y, r, b = rect
                w, h = r-x, b-y
                if not (0 <= x < r <= width and 0 <= y < b <= height):
                    continue
                if len(p) == 13 and 12 <= w <= .55*width and 9 <= h <= .28*height:
                    if all(abs(math.hypot((2*a-x-r)/w, (2*c-y-b)/h)-1) < .02 for a, c in p[::3]):
                        nodes[rect] = "oval"
                elif 12 <= w <= .55*width and 9 <= h <= .28*height and len(p) in (5, 17):
                    nodes[rect] = "block"
                elif len(p) >= 32 and 4 < w < 20 and abs(w-h) < .5:
                    nodes[rect] = "junction"
        if len(nodes) > 100 or len(lines) > 1600 or len(compound) > 128:
            return []
    if len(nodes) < 2:
        return []
    boxes = list(nodes)
    edges = sorted(set(network(nodes, lines, compound)))
    x0, _, _, top = page.get_bbox()
    with closing(page.get_textpage()) as text:
        def endpoint(index):
            x, y, r, b = boxes[index]
            inset = min(r-x, b-y)*.09 if nodes[boxes[index]] == "oval" else 1
            label = text.get_text_bounded(x0+x+inset, top-b+inset, x0+r-inset, top-y-inset).strip()
            label = " ".join(label.split())
            result = {"kind": nodes[boxes[index]], "region": [round(v, 6) for v in
                      (x/width, y/height, r/width, b/height)]}
            if label and "�" not in label and len(label) <= 64 and label.isprintable() and any(c.isalnum() for c in label):
                result["label_candidate"] = label
            return result
        return [{"source": endpoint(a), "target": endpoint(b)} for a, b in edges if a != b][:128]
