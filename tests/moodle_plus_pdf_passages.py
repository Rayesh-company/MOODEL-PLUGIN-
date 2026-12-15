"""Compare native Persian and rendered OCR passages. Use private visual transcripts."""
import hashlib
import json
from pathlib import Path
import sys

import fitz
import pypdfium2 as pdfium

from moodle_plus_scan_headings import distance, normalize

repo = Path(__file__).resolve().parents[1]
sys.path[:0] = [str(repo / "gateway"), str(repo / "gateway/overlay")]
import moodle_pdf_ocr_draft as draft
import moodle_pdf_worker as worker

CASES = (
    ("audit-checkouts/fast-book-learning/books/tarhe-kolli.pdf", 432, .36, .61,
     "a5379d3e057b8593de344183770b241a785b987af8568baa63f47ee46bbd3751"),
    ("opennotebooklm/data/uploads/math1 (1).pdf", 17, .285, .35,
     "84104e220dbba9ab52b32664bd76dcbf955a45e7cf752748aec6cdcba10f691a"),
    ("opennotebooklm/data/uploads/C1-b-1 (1).pdf", 3, .81, .89,
     "804de5b623fad3f32d3667bcdb4bee9d21a3e403df42acd661445da4f351aaf6"),
)


def score(reference, actual):
    expected = normalize(reference.replace("ـ", ""))
    read = normalize(actual.replace("ـ", ""))
    errors = distance(expected, read)
    return dict(chars=len(expected), errors=errors, cer_percent=round(100*errors/len(expected), 2),
                unexpected_digits=[c for c in read if c.isdecimal() and c not in expected])


def benchmark(root, labels, command):
    assert hashlib.sha256(json.dumps(labels, ensure_ascii=False).encode()).hexdigest() == (
        "47cad729b096ed0fd03edf3686fd2ad0eb4a1017630eeadf04217851b75900ba")
    for reference, (name, number, low, high, digest) in zip(labels, CASES, strict=True):
        pdf = root / name
        assert hashlib.sha256(pdf.read_bytes()).hexdigest() == digest
        # The long book exceeds the upload limit. Benchmark only a single page in memory.
        with fitz.open(pdf) as original:
            original.select([number-1])
            data = original.tobytes(garbage=4, deflate=True)
        with pdfium.PdfDocument(data) as document:
            page = document[0]
            native = worker.inspect_page(page, next(worker.page_font_encodings(data)))
            lines = native.get("text", "").splitlines()
            selected = [lines[n-1] for n, x, y, r, t in native.get("lineBoxes", [])
                        if low < 1-(y+t)/20/page.get_height() < high and n <= len(lines)]
            with draft.render(page) as image:
                box = (0, 0, *image.size)
                initial = draft.ocr_panel(image, box, command, "fas", 60)
                after = draft.recover_skipped_lines(image, box, initial, command, "fas", 60)
                draft.check_latin_symbols(image, after, command, 60)
                alternatives = [dict(row, text=row.get("alternative_text", row["text"])) for row in after]
        result = dict(book=pdf.name, page=number, native=score(reference, " ".join(selected)) if selected else None)
        for key, rows in (("ocr", initial), ("recovered", after), ("suggestions", alternatives)):
            text = " ".join(row["text"] for row in rows if low < sum(row["region"][1::2])/2 < high)
            result[key] = score(reference, text)
        print(json.dumps(result, ensure_ascii=False), flush=True)
        assert result["recovered"]["errors"] <= result["ocr"]["errors"]
        if number == 17:
            assert not result["suggestions"]["unexpected_digits"]
            assert result["suggestions"]["cer_percent"] <= 3
        if number == 432:
            assert result["native"]["errors"] == 0
            assert result["recovered"]["cer_percent"] <= 3


if __name__ == "__main__":
    workspace, transcripts = map(Path, sys.argv[1:3])
    benchmark(workspace, json.loads(transcripts.read_text(encoding="utf8")), sys.argv[3:] or ["tesseract"])
