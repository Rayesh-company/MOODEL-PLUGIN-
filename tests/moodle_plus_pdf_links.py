"""Measure directed block-to-block edges against real, visually inspected PDF pages."""
from contextlib import closing
from hashlib import sha256
import math
from pathlib import Path
import sys

import pypdfium2 as pdfium

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "gateway"))
from moodle_pdf_diagrams import directed_links, network

# Centers in physical PDF points, from the top left. Only enclosed nodes count.
# Arrows entering or leaving the page diagram without an enclosed endpoint are excluded.
INTRO = [(87, 179), (162, 262), (258, 341), (360, 424), (456, 341), (540, 262), (633, 184)]
LIFE = [(74, 120), (168, 182), (261, 239), (359, 296), (455, 352), (547, 409), (646, 460)]
BRANCH = [(359, 34), (359, 121), (234, 195), (489, 184), (359, 252), (360, 334), (361, 416), (361, 495)]
CHAIN = [(i, i+1) for i in range(6)]
REFERENCES = {
    "ddd6b8911dc20bce89d481e49ef69dc6f2369855e380ea93f8b34ceec6002569": {
        10: (INTRO, CHAIN), 13: ([], []),
    },
    "3bc04950ed7ad6c68fab1b86de799d49ad36acc14b5cc9773ee184b527ba941c": {
        50: (BRANCH, [(0, 1), (1, 2), (1, 3), (2, 4), (3, 4), (4, 5), (5, 6), (6, 7)]),
        52: (LIFE, CHAIN + [(b, a) for a, b in CHAIN]),
        54: ([], []),
    },
    "cd53482eb84fe4030b76a7f448b90d5067c666805d55bd92429e2492fe93895e": {
        9: ([(117, 187), (247, 187)], [(0, 1)]),
        10: ([(175, 131), (175, 198), (225, 164)], [(0, 2), (1, 2)]),
        11: ([(135, 151), (188, 151), (188, 212)], [(0, 1), (1, 2), (2, 0)]),
        12: ([(65, 63), (65, 106), (131, 85), (196, 85), (284, 85), (65, 150),
              (174, 150), (284, 150), (328, 117)],
             [(0, 2), (1, 2), (2, 3), (3, 4), (4, 8), (5, 6), (6, 7), (7, 8)]),
        13: ([(59, 165), (122, 165), (185, 165), (290, 165), (290, 228), (185, 228)],
             [(0, 1), (1, 2), (2, 3), (3, 4), (4, 5), (5, 1)]),
        14: ([], []),
    },
}


def check(page, centers, expected):
    def locate(endpoint):
        x, y, r, b = endpoint["region"]
        assert 0 <= x < r <= 1 and 0 <= y < b <= 1
        pos = (x+r)*page.get_width()/2, (y+b)*page.get_height()/2
        matches = [i for i, center in enumerate(centers) if math.dist(pos, center) <= 2]
        assert len(matches) == 1, (pos, matches)
        return matches[0]
    found = [(locate(e["source"]), locate(e["target"])) for e in directed_links(page)]
    assert sorted(found) == sorted(expected), (found, expected)


if __name__ == "__main__":
    boxes = {(0, 0, 10, 10): "block", (50, 0, 60, 10): "block", (20, 25, 30, 35): "block"}
    strokes = {((10, 5), (50, 5)), ((50, 5), (46, 3)), ((50, 5), (46, 7))}
    assert list(network(boxes, strokes, [])) == [(0, 1)]
    assert list(network(boxes, strokes | {((25, 0), (25, 25))}, [])) == [(0, 1)]
    assert not list(network(boxes, strokes | {((25, 25), (50, 5))}, []))
    assert not list(network(boxes, {((10, 5), (50, 5))}, []))
    files = {sha256(p.read_bytes()).hexdigest(): p for p in map(Path, sys.argv[1:])}
    assert set(files) == set(REFERENCES), "Pass the three original PDFs."
    total = 0
    for digest, checks in REFERENCES.items():
        with closing(pdfium.PdfDocument(files[digest])) as doc:
            for n, (centers, expected) in checks.items():
                with closing(doc[n-1]) as page:
                    check(page, centers, expected)
                total += len(expected)
    print(f"{total} directed edges and three empty controls passed. Draft geometry only.")
