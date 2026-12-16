"""Verify ambiguous Latin labels in two panels of a real Persian scan."""
from pathlib import Path
import sys
from unittest.mock import patch

from PIL import Image

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "gateway"))
import moodle_pdf_ocr_draft as draft


def controls():
    with Image.new("L", (1000, 700), 255) as image:
        image.paste(0, (25, 100, 440, 220))
        image.paste(0, (540, 100, 975, 220))
        assert len(draft.page_panels(image, True)) == 1
        left, right = draft.page_panels(image, False, spread=True)
        assert left[0] == "left" and right[0] == "right" and left[1][2] == right[1][0]
        image.paste(0, (400, 150, 600, 180))
        assert len(draft.page_panels(image, True, spread=True)) == 1
    for second, confidence in [("N", 95), ("P", 65), ("3", 99)]:
        line = {"text": "در این نمونه عدد ۳ مشاهده شده است",
                "isolated_digits": [{"index": 4, "digit": "۳", "confidence": 80,
                                     "region": (.2, .2, .4, .5)}]}
        readings = [[{"text": "P", "lowest_word_confidence": 96}],
                    [{"text": second, "lowest_word_confidence": confidence}]]
        with Image.new("L", (100, 100)) as image, patch.object(draft, "ocr_panel", side_effect=readings) as read:
            draft.check_latin_symbols(image, [line], [], 5)
        assert read.call_count == 2 and "alternative_text" not in line


def benchmark(pdf, command):
    with patch.object(draft, "ocr_panel", return_value=[]):
        layout = draft.scan(pdf, list(range(1, 41)), command, "fas", 60)
    missed = [p["pdf_page"] for p in layout["pages"] if
              [panel["side"] for panel in p["panels"]] != ["right", "left"]]
    assert not missed, missed
    result = draft.scan(pdf, [16, 17], command, "fas", 60, check_latin=True)
    assert result["sha256"] == "5c841fe183ced529089dd2304e4515bc40edc86014e4603d8414c59bed54c032"
    page, unruled = result["pages"]
    assert unruled["status"] == "needs_review"
    right, left = unruled["panels"]
    assert "پتانسیل قطب مثبت" in " ".join(line["text"] for line in right["lines"])
    assert "جریان اشباع معکوس" in " ".join(line["text"] for line in left["lines"])
    assert all(line["region"][0] > .48 for line in right["lines"])
    assert all(line["region"][2] < .51 for line in left["lines"])
    assert not result["verified"] and page["status"] == "needs_review"
    assert [p["side"] for p in page["panels"]] == ["right", "left"]
    # Read manually from the last line of printed page 24 and first line of 25.
    for panel, low, high, expected in zip(page["panels"], (.87, .08), (.91, .11), ("PN", "NP")):
        row, = [line for line in panel["lines"] if low < line["region"][1] < high]
        assert any(c.isdecimal() for c in row["text"])
        suggestion = row.get("alternative_text", "")
        assert "".join(c for c in suggestion if c.isascii() and c.isalpha()) == expected, panel["side"]
        assert not any(c.isdecimal() for c in suggestion)
        assert row["review_reason"] == "digit-or-latin-letter"
    print("40 spreads, 4 Latin suggestions, page 17 panel order checked. Original OCR preserved.")


if __name__ == "__main__":
    benchmark(Path(sys.argv[1]), sys.argv[2:] or ["tesseract"])
    controls()
