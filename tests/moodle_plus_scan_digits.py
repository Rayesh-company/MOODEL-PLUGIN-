"""Check the real scan with a local Persian font and the optional OpenCV draft reader."""
import argparse
import hashlib
import sys
from contextlib import closing
from pathlib import Path

import pypdfium2 as pdfium

from moodle_plus_scan_draft_benchmark import REFERENCE_ROWS

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "gateway"))
from moodle_pdf_ocr_draft import page_panels, persian_column, render


def benchmark(pdf, font):
    assert hashlib.sha1(pdf.read_bytes()).hexdigest() == "cb70fd767c609621ed75bc44b7af96f7fd3840d3"
    expected = {(3, side): [v for _, v in references] for side, references in REFERENCE_ROWS.items()}
    expected[2, "left"] = [1, 4, 7, 12, 18, 21, 24, 28, 28, 34, 35, 37]
    checked = 0
    with closing(pdfium.PdfDocument(pdf)) as doc:
        for index in (2, 3, 16):
            with closing(doc[index-1]) as page, render(page) as image:
                panels = page_panels(image, rtl=True)
                assert [side for side, _ in panels] == ["right", "left"]
                for side, box in panels:
                    rows = persian_column(image, box, font)
                    numbers = [row["printed_page_candidate"] for row in rows]
                    assert numbers == expected.get((index, side), []), (index, side, numbers)
                    for row in rows:
                        x, y, x2, y2 = row["number_region"]
                        assert 0 <= x < x2 <= 1 and 0 <= y < y2 <= 1
                    if index == 3:
                        for row, (position, _) in zip(rows, REFERENCE_ROWS[side], strict=True):
                            _, y, _, y2 = row["number_region"]
                            assert abs((y+y2)/2 - position/1391) < .012
                    checked += len(rows)
                    print(index, side, len(rows))
    assert checked == 55
    print("55 printed numbers matched. Draft only. Topic text is unverified.")


if __name__ == "__main__":
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument("pdf", type=Path)
    cli.add_argument("font", type=Path)
    args = cli.parse_args()
    benchmark(args.pdf, args.font)
