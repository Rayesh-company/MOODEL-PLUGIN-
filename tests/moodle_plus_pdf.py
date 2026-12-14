"""Exercise the Open Notebook PDF worker with the versioned Moodle Plus corpus."""

import json
import re
import subprocess
import sys
import unittest
from contextlib import closing
from io import BytesIO
from pathlib import Path
from unittest.mock import Mock, patch

import pypdfium2 as pdfium
from PIL import Image, ImageDraw


ROOT = Path(__file__).resolve().parents[1]
WORKER = ROOT / "gateway" / "overlay" / "moodle_pdf_worker.py"
CORPUS = ".scratch/rayesh-architecture-audit/materials/pdf"
sys.path.insert(0, str(WORKER.parent))
import moodle_pdf_worker as worker


def historical(path):
    return subprocess.check_output(["git", "show", f"c9585ba:{path}"], cwd=ROOT)


def prepare(content):
    stdout = subprocess.check_output([sys.executable, str(WORKER)], input=content)
    header, *pages = (json.loads(row) for row in stdout.splitlines())
    return header, pages


def words(text):
    return re.sub(r"\s+", " ", text.replace("\u200c", "")).strip()


class MoodlePdfTest(unittest.TestCase):
    def test_damaged_line_is_a_gap_without_losing_surrounding_text(self):
        page = Mock()
        with patch.object(worker, "native_text", return_value=("پیش\n3\ufffd8\nبعد", {})):
            self.assertEqual(worker.inspect_page(page), {
                "status": "unprocessed", "reason": "ocr-required", "text": "پیش\n\nبعد"})

    def test_shared_ligature_requires_direction_and_coincident_boxes(self):
        layer = Mock()
        for boxes, expected in [
            ([(6, 0, 9, 4), (6, 0, 9, 4), (3, 0, 5, 4)], [(0, "ال", "لا")]),
            ([(6, 0, 9, 4), (5, 0, 6, 4), (3, 0, 5, 4)], []),
            ([(6, 0, 9, 4), (6, 0, 9, 4), (10, 0, 12, 4)], []),
        ]:
            layer.get_charbox.side_effect = boxes.__getitem__
            self.assertEqual(worker.rtl_order("الیه", layer), expected)
        self.assertEqual(worker.rtl_order("لایه", layer), [])

    def test_visual_comparison_does_not_accept_other_digits_or_operators(self):
        # A shape veto only, not a recognizer for arbitrary OCR substitutions.
        layer = Mock()
        layer.get_charbox.side_effect = lambda i: (0, 0, 8, 8)

        def glyph(value):
            with Image.new("L", (40, 40), 255) as image:
                ImageDraw.Draw(image).text((4, 0), value, fill=0, font_size=32)
                return worker.glyph_sample(image, layer, 0, 8)

        for first, second in [("3", "8"), ("+", "-")]:
            a, b = glyph(first), glyph(second)
            self.assertLess(sum(x*y for x, y in zip(a, b)), .98)
            self.assertGreater(sum(x*x for x in a), .98)
        layer.get_charbox.side_effect = [(0, 0, 8, 8), (1, 0, 9, 8)]
        self.assertIsNone(glyph("3"))

    def test_native_frozen_revisions(self):
        gold = json.loads(historical(f"{CORPUS}/gold.json"))
        for name in ("digital.pdf", "digital-v2.pdf"):
            with self.subTest(name=name):
                header, pages = prepare(historical(f"{CORPUS}/{name}"))
                self.assertEqual(header["pageCount"], len(pages))
                self.assertTrue(all(page["status"] == "readable" for page in pages))
                extracted = words("\n".join(page["text"] for page in pages))
                phrases = [page["expected"] for page in gold["pages"]]
                if name == "digital-v2.pdf":
                    phrases[1] = phrases[1].replace("۴۷", "۵۳")
                for phrase in [*phrases, *gold["table"].values(), gold["formula"]]:
                    self.assertIn(words(phrase), extracted)

    def test_native_columns_rows_and_latin_digits(self):
        path = ".scratch/rayesh-architecture-audit/extraction/confirmation"
        gold = json.loads(historical(f"{path}-gold.json"))
        _, pages = prepare(historical(f"{path}.pdf"))
        extracted = words(pages[0]["text"])
        for phrase in [*gold["sentences"], *gold["rows"], gold["formula"]]:
            self.assertIn(words(phrase), extracted)
        positions = [extracted.index(words(phrase)) for phrase in gold["column_order"]]
        self.assertEqual(positions, sorted(positions))

    def test_mixed_and_scanned_have_explicit_coverage(self):
        header, pages = prepare(historical(f"{CORPUS}/mixed.pdf"))
        self.assertEqual(header["pageCount"], 3)
        self.assertEqual([page["number"] for page in pages], [1, 2, 3])
        self.assertEqual([page["status"] for page in pages], ["readable", "unprocessed", "blank"])
        self.assertEqual(pages[1]["reason"], "ocr-required")
        self.assertNotIn("text", pages[1])
        header, pages = prepare(historical(f"{CORPUS}/scan.pdf"))
        self.assertEqual(header["pageCount"], len(pages))
        self.assertTrue(any(page.get("reason") == "ocr-required" for page in pages))
        self.assertTrue(all("text" not in page for page in pages))

    def test_native_text_on_page_with_an_image_is_marked_partial(self):
        with closing(pdfium.PdfDocument(historical(f"{CORPUS}/digital.pdf"))) as document:
            with closing(document[0]) as page, Image.new("RGB", (40, 40), "black") as pixels:
                with closing(pdfium.PdfBitmap.from_pil(pixels)) as bitmap:
                    picture = pdfium.PdfImage.new(document)
                    picture.set_bitmap(bitmap)
                    picture.set_matrix(pdfium.PdfMatrix(a=40, d=40, e=100, f=300))
                    page.insert_obj(picture)
                    page.gen_content()
            output = BytesIO()
            document.save(output)
        _, pages = prepare(output.getvalue())
        self.assertEqual(pages[0]["status"], "unprocessed")
        self.assertEqual(pages[0]["reason"], "ocr-required")
        self.assertIn("عدسی آبی", pages[0]["text"])

    def test_corrupt_and_page_limit(self):
        self.assertEqual(prepare(b"%PDF-1.7\ntruncated")[0], {"issue": "corrupt"})
        with pdfium.PdfDocument.new() as document:
            for _ in range(101):
                document.new_page(100, 100).close()
            output = BytesIO()
            document.save(output)
        self.assertEqual(prepare(output.getvalue())[0], {"issue": "page-limit", "pageCount": 101})


if __name__ == "__main__":
    unittest.main()
