"""Produce local OCR drafts for teacher review. This tool cannot publish evidence."""

import argparse
import csv
import hashlib
import io
import json
import math
import subprocess
from collections import defaultdict
from contextlib import closing
from pathlib import Path

import numpy as np
import pypdfium2 as pdfium
from PIL import Image, ImageOps

MAX_SIDE = 3600
MAX_INPUT_BYTES = 100 * 1024 * 1024
MAX_PDF_PAGES = 500


def page_panels(image, rtl):
    """Split a two-page spread only when it has a clear central divider and ink on both sides."""
    gray = np.asarray(image)
    height, width = gray.shape
    if width < height:
        return [("page", (0, 0, width, height))]
    band = (gray[:, int(width * .43):int(width * .57)] < 110).mean(axis=0)
    offset = int(band.argmax())
    center = int(width * .43) + offset
    edge = max(4, width // 120)
    left = gray[:, :max(center - edge, 1)]
    right = gray[:, center + edge:]
    if band[offset] < .65 or min((left < 150).mean(), (right < 150).mean()) < .008:
        return [("page", (0, 0, width, height))]
    panels = [("left", (0, 0, center - edge, height)), ("right", (center + edge, 0, width, height))]
    return panels[::-1] if rtl else panels


def render(page):
    width, height = page.get_size()
    if not all(math.isfinite(edge) and edge > 0 for edge in (width, height)):
        raise ValueError("Invalid page size")
    scale = min(4.0, MAX_SIDE / max(width, height))
    with closing(page.render(scale=scale, grayscale=True)) as bitmap, bitmap.to_pil() as image:
        return ImageOps.autocontrast(image.convert("L"), cutoff=1)


def translate_box(word, panel, size):
    width, height = size
    x, y = panel[:2]
    left, top = x + int(word["left"]), y + int(word["top"])
    right, bottom = left + int(word["width"]), top + int(word["height"])
    return (left / width, top / height, right / width, bottom / height)


def ocr_panel(image, box, command, language, timeout, options=(), psm="3"):
    with image.crop(box) as crop, io.BytesIO() as data:
        crop.save(data, format="PNG")
        result = subprocess.run([*command, "stdin", "stdout", "-l", language, "--psm", psm,
                                 *options, "tsv"],
                                input=data.getvalue(), capture_output=True, check=True, timeout=timeout)
    groups = defaultdict(list)
    for word in csv.DictReader(io.StringIO(result.stdout.decode("utf-8-sig")), delimiter="\t",
                               quoting=csv.QUOTE_NONE):
        if word.get("level") == "5" and (word.get("text") or "").strip():
            key = word["block_num"], word["par_num"], word["line_num"]
            groups[key].append((word["text"].strip(), translate_box(word, box, image.size), float(word["conf"])))
    lines = []
    for group in groups.values():
        x1, y1, x2, y2 = zip(*(box for _, box, _ in group))
        lines.append({"text": " ".join(text for text, _, _ in group),
                      "region": [round(value, 5) for value in (min(x1), min(y1), max(x2), max(y2))],
                      "lowest_word_confidence": min(score for _, _, score in group)})
    return lines


def toc_rows(image, box, lines, command, language, timeout):
    """Read the printed page-number column separately, then pair only overlapping rows."""
    x1, y1, x2, y2 = box
    number_box = (x1, y1, x1 + int((x2 - x1) * .14), y2)
    numbers = ocr_panel(image, number_box, command, language.split("+")[0], timeout,
                        ("-c", "tessedit_char_whitelist=0123456789۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩"), psm="11")
    rows = []
    for number in numbers:
        value = number["text"].strip()
        if not value.isdecimal():
            continue
        _, top, _, bottom = number["region"]
        choices = [line for line in lines if line["region"][2] > number["region"][2]
                   and min(bottom, line["region"][3]) > max(top, line["region"][1])]
        if choices:
            line = min(choices, key=lambda l: abs((l["region"][1] + l["region"][3]) - (top + bottom)))
            rows.append({"printed_page_candidate": int(value), "matching_line": line["text"],
                         "number_region": number["region"]})
    return rows


def scan(pdf, pages, command, language, timeout, toc_pages=()):
    if pdf.stat().st_size > MAX_INPUT_BYTES:
        raise ValueError("PDF exceeds the preparation limit")
    with pdf.open("rb") as stream:
        digest = hashlib.file_digest(stream, "sha256").hexdigest()
    result = {"sha256": digest, "verified": False, "language": language, "pages": []}
    with closing(pdfium.PdfDocument(pdf)) as doc:
        if len(doc) > MAX_PDF_PAGES or not all(1 <= n <= len(doc) for n in pages):
            raise ValueError("Requested PDF page is out of bounds")
        for number in pages:
            entry = {"pdf_page": number, "panels": [], "status": "needs_review"}
            result["pages"].append(entry)
            try:
                with closing(doc[number - 1]) as page, render(page) as image:
                    panels = page_panels(image, any(lang in language.split("+") for lang in ("fas", "ara", "urd", "heb")))
                    for side, box in panels:
                        lines = ocr_panel(image, box, command, language, timeout)
                        record = {"side": side, "lines": lines}
                        if number in toc_pages:
                            record["toc_rows"] = toc_rows(image, box, lines, command, language, timeout)
                        entry["panels"].append(record)
            except (pdfium.PdfiumError, ValueError, UnicodeError, subprocess.SubprocessError) as error:
                entry["status"] = "incomplete"
                entry["reason"] = type(error).__name__
    return result


if __name__ == "__main__":
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument("pdf", type=Path)
    cli.add_argument("pages", type=int, nargs="+")
    cli.add_argument("--language", default="fas+eng")
    cli.add_argument("--wsl-distro", help="Run the local Tesseract installation under this WSL distribution")
    cli.add_argument("--timeout", type=int, default=20)
    cli.add_argument("--toc-page", type=int, action="append", default=[],
                     help="Also read a visible left page-number column separately on this PDF page")
    options = cli.parse_args()
    command = ["wsl.exe", "-d", options.wsl_distro, "--", "tesseract"] if options.wsl_distro else ["tesseract"]
    print(json.dumps(scan(options.pdf, list(dict.fromkeys(options.pages)), command, options.language,
                          min(60, max(1, options.timeout)), options.toc_page), ensure_ascii=False, indent=2))
