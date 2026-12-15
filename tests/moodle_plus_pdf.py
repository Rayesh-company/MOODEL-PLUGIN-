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
CORPUS = ROOT / "tests" / "fixtures" / "pdf-controls"
sys.path.insert(0, str(WORKER.parent))
import moodle_pdf_worker as worker


def fixture(name):
    return (CORPUS / name).read_bytes()


def image_pdf(mixed):
    """Create image-only and mixed controls without a real course document."""
    with closing(pdfium.PdfDocument(fixture("digital.pdf"))) as native, pdfium.PdfDocument.new() as document:
        if mixed:
            document.import_pages(native, [0])
        with closing(document.new_page(100, 100)) as page, Image.new("RGB", (50, 50), "white") as pixels:
            ImageDraw.Draw(pixels).rectangle((10, 10, 40, 40), fill="black")
            with closing(pdfium.PdfBitmap.from_pil(pixels)) as bitmap:
                picture = pdfium.PdfImage.new(document)
                picture.set_bitmap(bitmap)
                picture.set_matrix(pdfium.PdfMatrix(a=50, d=50, e=25, f=25))
                page.insert_obj(picture)
                page.gen_content()
        if mixed:
            document.new_page(100, 100).close()
        output = BytesIO()
        document.save(output)
        return output.getvalue()


def prepare(content, *args):
    stdout = subprocess.check_output([sys.executable, str(WORKER), *args], input=content)
    header, *pages = (json.loads(row) for row in stdout.splitlines())
    return header, pages


def words(text):
    return re.sub(r"\s+", " ", text.replace("\u200c", "")).strip()


class MoodlePdfTest(unittest.TestCase):
    def test_conflicting_decimal_map_requires_unique_position_and_source(self):
        def set_font(layer, index, buf, size, flags):
            buf.value = b"Subset" if index < 5 else b"Other"

        def origin(layer, index, x, y):
            x.value = index + .001
            y.value = 12.0
            return True

        positions = {("Subset", 0, 12): {("8", "0")},
                     ("Subset", 1, 12): {("8", "5")},
                     ("Subset", 2, 12): {("8", "5"), ("8", "0")},
                     ("Subset", 3, 12): {("1", "3")}}
        with patch.object(worker.raw, "FPDFText_GetFontInfo", side_effect=set_font), \
             patch.object(worker.raw, "FPDFText_GetCharOrigin", side_effect=origin):
            repair = worker.repair_decimal_digits
            self.assertEqual(repair(Mock(), "88888\r\n8", "88888\n8", {"Subset"}, positions),
                             ("05\ufffd\ufffd\ufffd\r\n8", "05\ufffd\ufffd\ufffd\n8"))
            with self.assertRaises(ValueError):
                repair(Mock(), "888", "88", {"Subset"}, positions)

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

    def test_split_ligature_boxes_need_both_rtl_neighbors(self):
        layer = Mock()
        layer.get_charbox.side_effect = [(12, 0, 15, 4), (6, 0, 8, 4), (8, 0, 10, 4), (0, 0, 5, 4)].__getitem__
        self.assertEqual(worker.rtl_order("کالس", layer), [(1, "ال", "لا")])
        layer.get_charbox.side_effect = [(12, 0, 15, 4), (8, 0, 10, 4), (6, 0, 8, 4), (0, 0, 5, 4)].__getitem__
        self.assertEqual(worker.rtl_order("کالس", layer), [])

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

    def test_layout_disagreement_never_restores_missing_glyphs(self):
        compatible = worker.rtl_layout_only
        self.assertTrue(compatible("متن\u200c فارسی\r\nادامه", "متن\r\nفارسیادامه"))
        self.assertTrue(compatible("این  متن", "این متن"))
        for full, bounded in (("قیمت −۱۰", "قیمت ۱۰"), ("متن ۳۴", "متن ۳"),
                              ("کتاب\r\nصفحه", "کتاب صفحه دیگر"), ("یکدو   سه", "یک دو سه"),
                              ("x\r\ny", "xy"), ("متن \t فارسی", "متن فارسی")):
            self.assertFalse(compatible(full, bounded))

    def test_damaged_lines_preserve_only_intact_locations(self):
        info = {"lineBoxes": [[i, i*10, 0, i*10+5, 5] for i in range(1, 8)]}
        with patch.object(worker, "native_text", return_value=("x�\n  \nfirst\n−�3\nlast\n�", info)):
            page = worker.inspect_page(Mock())
        self.assertEqual(page["status"], "unprocessed")
        self.assertEqual(page["text"], "first\n\nlast")
        self.assertEqual(page["lineBoxes"], [[1, 30, 0, 35, 5], [3, 50, 0, 55, 5]])

    def test_diagram_geometry_rejects_mixed_rows_and_raised_powers(self):
        layer = Mock()
        text = "a b c = = = 0 V"
        order = [0, 4, 8, 2, 6, 10, 12, 14]
        boxes = {i: (x, 1, x+1, 7) for i, x in zip(
            [i for i, c in enumerate(text) if c != " "], order)}
        layer.get_charbox.side_effect = boxes.__getitem__
        self.assertEqual(worker.diagram_equations(layer, text, text), [(text, "a = b = c = 0 V")])
        for height in (4, 25):
            boxes[text.index("0")] = (12, height, 13, height+6)
            self.assertEqual(worker.diagram_equations(layer, text, text), [])

    def test_detached_fraction_needs_an_empty_slot_and_unique_geometry(self):
        layer = Mock()
        marker = worker.FRACTION_BAR
        value = "(a)/(b)"
        source = list("Y == z\ntext\n" + marker + "ab\nend")
        rendered = "Y == z\ntext\n" + value + "\nend"
        indexes = list(range(len(source)))
        boxes = {2: (1, 19, 5, 21), 3: (24, 19, 27, 21), 12: (8, 20, 20, 20.5)}
        layer.get_charbox.side_effect = boxes.__getitem__
        info = {"lineBoxes": [[1, 0, 190, 300, 210], [2, 0, 80, 120, 90],
                              [3, 80, 120, 200, 280], [4, 0, 20, 80, 30]]}

        def read(text):
            return worker.reconnect_fractions(layer, indexes, indexes, source, [(12, 15, value)], text, info)

        for sample in (rendered.replace("==", "= Q ="), rendered + value, rendered.replace(value, value + " note")):
            self.assertEqual(read(sample), sample)
        boxes[12] = (8, 26, 20, 26.5)
        self.assertEqual(read(rendered), rendered)
        boxes[12] = (8, 20, 20, 20.5)
        self.assertEqual(read(rendered), "Y = (a)/(b) = z\ntext\nend")
        self.assertEqual(info["lineBoxes"], [[1, 0, 120, 300, 280], [2, 0, 80, 120, 90], [3, 0, 20, 80, 30]])

    def test_fraction_requires_distinct_rows_and_preserves_a_minus(self):
        layer = Mock()
        marker = worker.FRACTION_BAR
        chars = list(marker + "AV−B" + marker)
        boxes = [(0, 20, 12, 20.5), (1, 23, 6, 30), (8, 10, 13, 17),
                 (8, 25, 14, 26), (16, 23, 21, 30), (11, 20, 23, 20.5)]
        layer.get_charbox.side_effect = boxes.__getitem__
        indexes = list(range(len(boxes)))
        self.assertEqual(worker.fraction_edits(layer, indexes, indexes, chars), [(0, 6, "(A − B)/(V)")])
        boxes[2] = (8, 19, 13, 26)
        self.assertEqual(worker.fraction_edits(layer, indexes, indexes, chars), [])
        self.assertIsNone(worker.fraction_operand([(1, 3, 5, 9, "x"), (6, 7, 8, 11, "2")]))
        self.assertIsNone(worker.fraction_operand([(0, 0, 3, 5, "1"), (9, 0, 13, 5, "3")]))

    def test_original_glyph_is_not_a_generated_break(self):
        layer = Mock()
        units = "5 k\n\r\nnext"
        font = "MathematicalPi-One"
        def font_info(raw, index, buf, size, flags):
            buf.value = font.encode()
        with patch.object(worker.raw, "FPDFText_IsGenerated", side_effect=lambda _, i: int(i != 3)), \
                patch.object(worker.raw, "FPDFText_GetFontInfo", side_effect=font_info):
            repaired = worker.repair_math_whitespace(layer, units, units, {font: [{10: "Ω"}]})
            self.assertEqual(repaired, ("5 kΩ\r\nnext",)*2)
            self.assertEqual(worker.repair_math_whitespace(layer, units, "other", {font: [{10: "Ω"}]}),
                             (units, "other"))
            conflict = worker.repair_math_whitespace(layer, units, units, {font: [{10: "Ω"}, {10: "β"}]})
            self.assertTrue(worker.INVALID_TEXT.search(conflict[1]))

    def test_native_frozen_revisions(self):
        gold = json.loads(fixture("gold.json"))
        for name in ("digital.pdf", "digital-v2.pdf"):
            with self.subTest(name=name):
                header, pages = prepare(fixture(name))
                self.assertEqual(header["pageCount"], len(pages))
                self.assertTrue(all(page["status"] == "readable" for page in pages))
                extracted = words("\n".join(page["text"] for page in pages))
                phrases = [page["expected"] for page in gold["pages"]]
                if name == "digital-v2.pdf":
                    phrases[1] = phrases[1].replace("۴۷", "۵۳")
                for phrase in [*phrases, *gold["table"].values(), gold["formula"]]:
                    self.assertIn(words(phrase), extracted)

    def test_native_columns_rows_and_latin_digits(self):
        gold = json.loads(fixture("confirmation-gold.json"))
        _, pages = prepare(fixture("confirmation.pdf"))
        extracted = words(pages[0]["text"])
        for phrase in [*gold["sentences"], *gold["rows"], gold["formula"]]:
            self.assertIn(words(phrase), extracted)
        positions = [extracted.index(words(phrase)) for phrase in gold["column_order"]]
        self.assertEqual(positions, sorted(positions))

    def test_mixed_and_scanned_have_explicit_coverage(self):
        header, pages = prepare(image_pdf(mixed=True))
        self.assertEqual(header["pageCount"], 3)
        self.assertEqual([page["number"] for page in pages], [1, 2, 3])
        self.assertEqual([page["status"] for page in pages], ["readable", "unprocessed", "blank"])
        self.assertEqual(pages[1]["reason"], "ocr-required")
        self.assertNotIn("text", pages[1])
        header, pages = prepare(image_pdf(mixed=False))
        self.assertEqual(header["pageCount"], len(pages))
        self.assertTrue(any(page.get("reason") == "ocr-required" for page in pages))
        self.assertTrue(all("text" not in page for page in pages))

    def test_native_text_on_page_with_an_image_is_marked_partial(self):
        with closing(pdfium.PdfDocument(fixture("digital.pdf"))) as document:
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
        content = output.getvalue()
        self.assertEqual(prepare(content)[0], {"issue": "page-limit", "pageCount": 101})
        header, pages = prepare(content, "--pages", "97", "101")
        self.assertEqual(header, {"pageCount": 101, "firstPage": 97, "lastPage": 101})
        self.assertEqual([p["number"] for p in pages], list(range(97, 102)))
        self.assertEqual(prepare(content, "--pages", "1", "17")[0]["issue"], "range-limit")
        self.assertEqual(prepare(content, "--pages", "100", "102")[0]["issue"], "range-limit")

    def test_inventory_and_tail_at_the_supported_page_limit(self):
        with pdfium.PdfDocument.new() as document:
            for _ in range(498):
                document.new_page(100, 100).close()
            for count in (499, 500, 501):
                with self.subTest(count=count):
                    document.new_page(100, 100).close()
                    output = BytesIO()
                    document.save(output)
                    content = output.getvalue()
                    header, _ = prepare(content, "--inventory")
                    tail, pages = prepare(content, "--pages", str(count), str(count))
                    if count <= 500:
                        self.assertEqual(header, {"pageCount": count})
                        self.assertEqual(tail, {"pageCount": count, "firstPage": count, "lastPage": count})
                        self.assertEqual(pages, [{"number": count, "status": "blank"}])
                    else:
                        self.assertEqual(header, {"issue": "page-limit", "pageCount": count})
                        self.assertEqual(tail, header)
                        self.assertFalse(pages)


if __name__ == "__main__":
    unittest.main()
