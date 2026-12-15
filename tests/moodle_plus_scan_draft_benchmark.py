"""Score numbered cells on the original Persian scan's third PDF page.

Reference positions and values were read on the rendered page, before comparing
local OCR. A missing row stays in the denominator. This is a geometry and
numeric check, not an OCR qualification across the book.
"""
import json
import sys
from pathlib import Path

REFERENCE_ROWS = {
    "right": [(90,39),(143,44),(190,49),(240,50),(366,55),(415,61),(466,65),(518,72),(570,85),
              (618,86),(666,88),(713,92),(763,93),(894,108),(943,110),(993,116),(1042,118),
              (1092,124),(1145,132),(1190,133),(1240,136)],
    "left": [(92,138),(141,139),(259,151),(308,156),(358,160),(410,169),(460,172),(510,175),(559,193),
             (611,194),(713,206),(763,207),(812,213),(862,223),(912,233),(959,237),(1008,238),
             (1058,243),(1108,255),(1158,261),(1205,263),(1257,264)],
}

if __name__ == "__main__":
    draft = json.loads(Path(sys.argv[1]).read_text(encoding="utf-8-sig"))
    height = 1391
    page = next(p for p in draft["pages"] if p["pdf_page"] == 3)
    summary = {}
    for panel in page["panels"]:
        side = panel["side"]
        refs = REFERENCE_ROWS[side]
        proposals = panel.get("toc_rows", [])
        matches, errors = [], []
        for y, value in refs:
            choices = [(abs((r["number_region"][1] + r["number_region"][3]) / 2 - y / height),
                        r["printed_page_candidate"]) for r in proposals]
            distance, guess = min(choices, default=(1, None))
            if distance > .012:
                guess = None
            if guess == value:
                matches.append(value)
            else:
                errors.append({"expected": value, "draft": guess})
        summary[side] = {"expected": len(refs), "correct": len(matches), "detected_rows": len(proposals),
                         "incorrect_or_missing": errors}
    print(json.dumps({"sha256": draft["sha256"], "pdf_page": 3, "verified": False, "result": summary}, indent=2))
