"""Check arrowhead positions and directions against rendered electronics pages."""
import hashlib
import math
from contextlib import closing
from pathlib import Path
import subprocess
import sys

import pypdfium2 as pdfium

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "gateway"))
from moodle_pdf_ocr_draft import arrow_geometry, vector_arrows

# Approximate physical PDF points from the top left. Angle increases clockwise.
# This measures individual markers. Do not equate arrow direction with connectivity.
REFERENCE = {
    1: [], 54: [],
    28: [(78, 383, -90), (252, 383, -90), (426, 383, -90), (196, 557, 0), (371, 557, 0),
         (538, 557, 0), (226, 475, 0), (399, 475, 0)],
    55: [(230, 418, -90), (532, 670, 0)],
    61: [(181, 639, 0), (217, 644, 30), (224, 580, 90), (298, 457, -90),
         (530, 651, 0), (390, 640, 90), (390, 652, -90)],
    92: [(76, 101, -90), (362, 101, -90), (151, 168, 0), (436, 168, 0),
         (171, 152, 0), (337, 152, 0), (258, 164, 30), (138, 249, -90), (407, 431, 0),
         (140, 450, 180), (138, 450, 0), (245, 431, 90), (245, 431, -90)],
    95: [(216, 410, 90), (318, 410, 90), (216, 416, -90), (431, 545, 0),
         (216, 558, 0), (223, 558, 180), (223, 573, 0), (233, 573, 180),
         (216, 592, 0), (234, 592, 180), (318, 563, 0), (348, 563, 180),
         (348, 574, 0), (371, 574, 180), (318, 591, 0), (371, 591, 180)],
}


def check(page, expected):
    pending = list(expected)
    width, height = page.get_size()
    for item in vector_arrows(page):
        x, y = item["tip"]
        a, b = item["base"]
        angle = math.degrees(math.atan2((y-b)*height, (x-a)*width))
        matches = [(u, v, deg) for u, v, deg in pending if math.dist((u, v), (x*width, y*height)) <= 2
                   and abs(math.remainder(angle-deg, 360)) < 10]
        assert len(matches) == 1, (item, matches)
        pending.remove(matches[0])
    assert not pending, pending


if __name__ == "__main__":
    assert arrow_geometry([(0, 0), (1, 0), (1, 1), (0, 1)]) is None
    assert arrow_geometry([(0, 0), (0, 0), (0, 0)]) is None
    assert arrow_geometry([(0, 0), (3, 1), (6, 0), (3, -1)]) is None
    digest = "5e17de2c5e2b6c505ec6cd225ae3f7410b626ae1"
    content = subprocess.check_output(["docker", "exec", "moodleplus-entry-web", "cat",
                                        f"/var/www/moodledata/filedir/5e/17/{digest}"], timeout=20)
    assert hashlib.sha1(content).hexdigest() == digest
    with closing(pdfium.PdfDocument(content)) as doc:
        for index, expected in REFERENCE.items():
            with closing(doc[index-1]) as page:
                check(page, expected)
    print("Matched", sum(map(len, REFERENCE.values())), "arrowheads and two negative pages. Draft only.")
