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

if __package__:
    from .moodle_pdf_diagrams import directed_links
else:
    from moodle_pdf_diagrams import directed_links

MAX_SIDE = 3600
MAX_INPUT_BYTES = 100 * 1024 * 1024
MAX_PDF_PAGES = 500


def page_panels(image, rtl, spread=False):
    """Use a dark divider, or a white gutter in a confirmed spread layout."""
    gray = np.asarray(image)
    height, width = gray.shape
    if width < height:
        return [("page", (0, 0, width, height))]
    band = (gray[:, int(width * .43):int(width * .57)] < 110).mean(axis=0)
    offset = int(band.argmax())
    center = int(width * .43) + offset
    edge = max(4, width // 120)
    if band[offset] < .65:
        if not spread:
            return [("page", (0, 0, width, height))]
        # A clipped binding often disappears halfway through a scanned book.
        # Keep all pixels and only split on a near-empty vertical strip.
        start = int(width * .46)
        ink = (gray[:, start:int(width * .54)] < 150).mean(axis=0)
        gaps = np.flatnonzero(ink < .002)
        if not gaps.size:
            return [("page", (0, 0, width, height))]
        gutter = max(np.split(gaps, np.flatnonzero(np.diff(gaps) > 1) + 1), key=len)
        if len(gutter) < edge:
            return [("page", (0, 0, width, height))]
        center = start + int(gutter[len(gutter) // 2])
        edge = 0
    left = gray[:, :max(center - edge, 1)]
    right = gray[:, center + edge:]
    if min((left < 150).mean(), (right < 150).mean()) < .008:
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
                                 *options, "-c", "tessedit_create_tsv=1"],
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
        digits = [{"index": i, "digit": text, "region": bounds, "confidence": score}
                  for i, (text, bounds, score) in enumerate(group)
                  if len(text) <= 2 and text.isdecimal()]
        if digits:
            lines[-1]["isolated_digits"] = digits
    return lines


def check_latin_symbols(image, lines, command, timeout):
    """Offer conflicting Latin readings for teacher review, keeping every numeric original."""
    remaining = 8
    for line in lines:
        words = line["text"].split()
        if (len(words) < 5 or sum(c.isalpha() and "\u0600" <= c <= "\u06ff" for c in line["text"]) < 12
                or sum(c.isdecimal() for c in line["text"]) > 4):
            continue
        for item in line.get("isolated_digits", []):
            index = item["index"]
            if (index == 0 or index >= len(words)-1 or words[index] != item["digit"]
                    or item["confidence"] >= 95):
                continue
            if remaining <= 0:
                return
            remaining -= 1
            a, b, c, d = item["region"]
            x, y, r, t = round(a*image.width), round(b*image.height), round(c*image.width), round(d*image.height)
            if not (2 <= x < r <= image.width-2 and 2 <= y < t <= image.height-2
                    and 6 <= r-x <= 90 and 10 <= t-y <= 100):
                continue
            with image.crop((x-2, y-2, r+2, t+2)) as tile:
                with tile.resize((2*tile.width, 2*tile.height)) as scaled, ImageOps.expand(scaled, 12, 255) as patch:
                    try:
                        readings = [ocr_panel(patch, (0, 0, *patch.size), command, "eng", min(5, timeout), psm=mode)
                                    for mode in ("10", "13")]
                    except subprocess.SubprocessError:
                        return
            if not all(len(rows) == 1 and rows[0]["lowest_word_confidence"] >= 75 for rows in readings):
                continue
            # The single-character reader is primary. For the broader class of
            # non-ASCII and split glyphs require both modes to beat the original.
            required = readings[:1] if item["digit"].isascii() and len(item["digit"]) == 1 else readings
            if any(rows[0]["lowest_word_confidence"] <= item["confidence"] for rows in required):
                continue
            letter = readings[0][0]["text"]
            if (len(letter) == 1 and letter.isascii() and letter.isalpha()
                    and readings[1][0]["text"] == letter):
                words[index] = letter
                line["alternative_text"] = " ".join(words)
                line["review_reason"] = "digit-or-latin-letter"


def missing_rows(image, panel, lines):
    """Locate a single skipped line inside a regularly spaced text block."""
    if len(lines) < 5:
        return
    width, height = image.size
    left, top, right, bottom = panel
    boxes = [(round(a*width), round(b*height), round(c*width), round(d*height))
             for a, b, c, d in (line["region"] for line in lines)]
    centers = [(b+d)/2 for _, b, _, d in boxes]
    if any(b <= a for a, b in zip(centers, centers[1:])):
        return  # Mixed columns or overlapping lines.
    pitch = float(np.median(np.diff(centers)))
    if not 12 <= pitch <= (bottom-top)/5:
        return
    pixels = np.asarray(image)
    for i, (a, b) in enumerate(zip(centers, centers[1:])):
        if not 1.75*pitch <= b-a <= 2.25*pitch:
            continue
        overlap = min(boxes[i][2], boxes[i+1][2])-max(boxes[i][0], boxes[i+1][0])
        if overlap < .35*(right-left):
            continue
        mid = (a+b)/2
        y1 = max(boxes[i][3]+1, round(mid-.5*pitch), top)
        y2 = min(boxes[i+1][1]-1, round(mid+.5*pitch), bottom)
        if y2-y1 < .65*pitch:
            continue
        ink = pixels[y1:y2, left:right] < 145
        if not .007 < ink.mean() < .24 or ink.mean(axis=1).max() > .55:
            continue
        if ink.any(axis=0).mean() < .14 or ink.any(axis=1).mean() < .18:
            continue
        ys, xs = np.where(ink)
        pad = max(3, round(.21*pitch))
        yield i, (max(left, left+int(xs.min())-pad), max(y1, y1+int(ys.min())-pad),
                  min(right, left+int(xs.max())+1+pad), min(y2, y1+int(ys.max())+1+pad))


def recover_skipped_lines(image, panel, lines, command, language, timeout):
    """Keep initial evidence intact if a bounded second pass cannot recover a row."""
    recovered = list(lines)
    for attempt, (index, crop) in enumerate(missing_rows(image, panel, lines)):
        if attempt >= 3:
            break
        try:
            rows = ocr_panel(image, crop, command, language, min(timeout, 12), psm="13")
        except subprocess.SubprocessError:
            break
        if len(rows) != 1 or len(rows[0]["text"].split()) < 2:
            continue
        if any(c.isdecimal() for c in rows[0]["text"]):
            # A missed measurement requires direct visual review. Never add a guessed number.
            continue
        row = rows[0]
        if row["text"] in (lines[index]["text"], lines[index+1]["text"]):
            continue
        row["recovered_gap"] = True
        recovered.insert(index+1+len(recovered)-len(lines), row)
    return recovered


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


def persian_column(image, panel, font_path):
    """Propose printed numbers in a Persian contents column for human review."""
    import cv2
    from PIL import ImageDraw, ImageFont

    def normalized(gray):
        y, x = np.where(gray < 165)
        if not len(x):
            raise ValueError("Empty digit")
        crop = 255 - gray[y.min():y.max()+1, x.min():x.max()+1]
        return cv2.resize(crop, (24, 36), interpolation=cv2.INTER_AREA).astype(float) / 255

    font = ImageFont.truetype(str(font_path), 90)
    templates = []
    for digit in "۱۲۳۴۵۶۷۸۹":
        with Image.new("L", (180, 180), 255) as glyph:
            ImageDraw.Draw(glyph).text((15, 5), digit, font=font, fill=0)
            templates.append(normalized(np.asarray(glyph)))
    if len({glyph.tobytes() for glyph in templates}) != 9:
        raise ValueError("Font must support Persian numerals")
    templates = np.stack(templates)

    x0, y0, x1, y1 = panel
    with image.crop((x0, y0, x0 + int(.14 * (x1-x0)), y1)) as column:
        gray = np.asarray(column)
    stats = cv2.connectedComponentsWithStats((gray < 160).astype("uint8"))[2][1:]
    scale = gray.shape[0]
    heights = [h for _, _, _, h, _ in stats if .008 * scale <= h <= .025 * scale]
    if len(heights) < 4:
        return []
    height = float(np.median(heights))
    boxes = sorted((int(x), int(y), int(w), int(h)) for x, y, w, h, area in stats
                   if area > .015 * height ** 2 and .28 * height <= h <= 1.25 * height)
    if len(boxes) > 500:
        return []
    centers = []
    for _, y, _, h in sorted(boxes, key=lambda b: b[1]):
        if h >= .7 * height and (not centers or y+h/2-centers[-1] > .55 * height):
            centers.append(y+h/2)
    rows = []
    for center in centers:
        row = [box for box in boxes if abs(box[1]+box[3]/2-center) < .45 * height]
        if not row or len(row) > 4 or any(b[0]-a[0]-a[2] > height for a, b in zip(row, row[1:])):
            continue
        digits = ""
        for x, y, w, h in row:
            # Persian zero is a raised dot. Exclude leader dots below the digit center.
            if h < .6 * height:
                if not digits or w > .5 * height or abs(y+h/2-center) > .2 * height:
                    digits = ""
                    break
                digits += "0"
                continue
            if w > 1.9 * height or w < .18 * height:
                digits = ""
                break
            # Adjacent wide digits can touch after scanning.
            count = 2 if w > 1.2 * height else 1
            for i in range(count):
                sample = normalized(gray[y:y+h, x+i*w//count:x+(i+1)*w//count])
                distances = ((templates - sample)**2).mean(axis=(1, 2))
                if distances.min() > .27:
                    digits = ""
                    break
                digits += str(int(distances.argmin())+1)
            if not digits:
                break
        if not 1 <= len(digits) <= 4:
            continue
        region = [(x0+row[0][0])/image.width, (y0+min(b[1] for b in row))/image.height,
                  (x0+max(b[0]+b[2] for b in row))/image.width, (y0+max(b[1]+b[3] for b in row))/image.height]
        rows.append({"printed_page_candidate": int(digits), "number_region": region})
    values = [row["printed_page_candidate"] for row in rows]
    return rows if len(rows) >= 4 and values == sorted(values) else []


def read_labels(image, panel, rows, command, timeout):
    """Deskew dotted RTL rows and keep unverified OCR, including section identifiers."""
    import cv2

    if not rows:
        return
    x, _, right, _ = panel
    height = int(np.median([(r["number_region"][3] - r["number_region"][1]) * image.height for r in rows]))
    width = right - x
    if height < 4 or 3 * height * len(rows) > 2 * MAX_SIDE:
        return
    stride = 3 * height
    canvas = np.full((stride * len(rows), width), 255, np.uint8)
    for i, row in enumerate(rows):
        _, t, r, b = row["number_region"]
        mid = int((t + b) * image.height / 2)
        start = int(r * image.width) + height // 4
        top = mid - height
        if top < 0 or mid + height * 2 > image.height or start >= right:
            continue
        with image.crop((start, top, right, mid + height * 2)) as part:
            arr = np.asarray(part)
        stats = cv2.connectedComponentsWithStats((arr < 165).astype("uint8"))[2][1:]
        # Follow a dotted leader from the number towards the text. Leave uncertain rows empty.
        dots = sorted(
            (a + w, c + h / 2)
            for a, c, w, h, area in stats
            if 0.025 * height <= w < 0.33 * height
            and 0.025 * height <= h < 0.33 * height
            and 1.05 * height <= c + h / 2 < 2.65 * height
        )
        chain = []
        for u, v in dots:
            if chain and (u - chain[-1][0] > 1.8 * height or abs(v - chain[-1][1]) > 0.2 * height):
                if len(chain) >= 10:
                    break
                chain.clear()
            chain.append((u, v))
        if len(chain) < 10 or chain[0][0] > 3 * height or chain[-1][0] - chain[0][0] < 3 * height:
            continue
        slope, offset = np.polyfit(*zip(*chain), 1)
        if abs(slope) > 0.04:
            continue
        left = int(chain[-1][0]) + 2
        if left >= arr.shape[1]:
            continue
        strip = cv2.warpAffine(
            arr,
            np.float32([[1, 0, 0], [-slope, 1, 1.8 * height - offset]]),
            (arr.shape[1], stride),
            borderValue=255,
        )
        canvas[i * stride + height // 2 : (i + 1) * stride - height // 2, start - x + left :] = strip[
            height // 2 : -(height // 2), left:
        ]
        row["row_region"] = [
            (start + left) / image.width,
            top / image.height,
            right / image.width,
            (mid + height * 2) / image.height,
        ]
    with Image.fromarray(canvas) as batch:
        lines = ocr_panel(batch, (0, 0, *batch.size), command, "fas", timeout, psm="6")
    matches = defaultdict(list)
    for line in lines:
        _, t, _, b = line["region"]
        i = int((t + b) * len(rows) / 2)
        if i < len(rows) and "row_region" in rows[i] and i <= t * len(rows) < b * len(rows) <= i + 1:
            matches[i].append(line)
    for i, group in matches.items():
        if len(group) == 1:
            rows[i]["heading_candidate"] = group[0]["text"]
            rows[i]["lowest_word_confidence"] = group[0]["lowest_word_confidence"]


def arrow_geometry(points):
    """Recognize a narrow tip between symmetric shoulders on a filled contour."""
    if len(points) < 3 or len(points) > 12:
        return None
    vertices = np.asarray(points, dtype=float)
    if not np.isfinite(vertices).all():
        return None
    choices = []
    for i, tip in enumerate(vertices):
        left, right = vertices[i-1], vertices[(i+1) % len(vertices)]
        base = (left + right) / 2
        axis = tip - base
        length = np.linalg.norm(axis)
        width = np.linalg.norm(left - right)
        if not (1 <= width <= 30 and 1.05 * width <= length <= 3.5 * width):
            continue
        axis /= length
        if abs((left-right) @ axis) > .12 * width:
            continue
        # The remaining contour must describe a shallow notch or an aligned
        # shaft. Reject diamonds, circles, rotated boxes and irregular paths.
        others = [p for j, p in enumerate(vertices) if (j-i) % len(vertices) not in (0, 1, len(vertices)-1)]
        if others:
            delta = np.asarray(others) - base
            lateral = delta @ np.array([-axis[1], axis[0]])
            forward = delta @ axis
            if (max(forward) > .22 * length or min(forward) < -12 * length
                    or max(abs(lateral)) > .38 * width or abs(lateral.mean()) > .08 * width):
                continue
        choices.append((base, tip))
    return choices[0] if len(choices) == 1 else None


def vector_arrows(page):
    """Draft arrowhead orientations, in normalized image coordinates, for review."""
    import ctypes
    from pypdfium2 import raw

    if page.get_rotation():
        return []
    x0, y0, x1, y1 = page.get_bbox()

    def coords(point):
        return [round(float((point[0]-x0)/(x1-x0)), 6), round(float((y1-point[1])/(y1-y0)), 6)]

    found = []
    for index, obj in enumerate(page.get_objects(filter=(raw.FPDF_PAGEOBJ_PATH,), max_depth=1)):
        if index >= 4096 or len(found) >= 128:
            break
        count = raw.FPDFPath_CountSegments(obj.raw)
        if not 3 <= count <= 37:
            continue
        fill, stroke = ctypes.c_int(), ctypes.c_int()
        if not raw.FPDFPath_GetDrawMode(obj.raw, fill, stroke) or not fill.value:
            continue
        matrix = obj.get_matrix()
        vertices = []
        bezier = 0
        for j in range(count):
            segment = raw.FPDFPath_GetPathSegment(obj.raw, j)
            if not segment:
                break
            kind = raw.FPDFPathSegment_GetType(segment)
            if kind == raw.FPDF_SEGMENT_BEZIERTO:
                bezier = (bezier + 1) % 3
                if bezier:
                    continue
            elif bezier or kind != (raw.FPDF_SEGMENT_LINETO if j else raw.FPDF_SEGMENT_MOVETO):
                break
            x, y = ctypes.c_float(), ctypes.c_float()
            if not raw.FPDFPathSegment_GetPoint(segment, x, y):
                break
            vertices.append(matrix.on_point(x.value, y.value))
        else:
            if bezier or len(vertices) < 3:
                continue
            if math.dist(vertices[0], vertices[-1]) < .05:
                vertices.pop()
            proposal = arrow_geometry(vertices)
            if proposal is not None:
                base, tip = map(coords, proposal)
                if all(0 <= v <= 1 for v in base + tip):
                    found.append({"base": base, "tip": tip})
    return found


def spread_size(doc):
    """Require two independent dividers before interpreting whitespace as a binding."""
    seen = set()
    for index in range(min(4, len(doc))):
        try:
            with closing(doc[index]) as page:
                width, height = page.get_size()
                if width <= height:
                    continue
                with render(page) as sample:
                    if len(page_panels(sample, False)) == 2:
                        if sample.size in seen:
                            return sample.size
                        seen.add(sample.size)
        except (pdfium.PdfiumError, ValueError):
            continue
    return None


def scan(pdf, pages, command, language, timeout, toc_pages=(), digit_font=None, check_latin=False):
    if pdf.stat().st_size > MAX_INPUT_BYTES:
        raise ValueError("PDF exceeds the preparation limit")
    with pdf.open("rb") as stream:
        digest = hashlib.file_digest(stream, "sha256").hexdigest()
    result = {"sha256": digest, "verified": False, "language": language, "pages": []}
    with closing(pdfium.PdfDocument(pdf)) as doc:
        if len(doc) > MAX_PDF_PAGES or not all(1 <= n <= len(doc) for n in pages):
            raise ValueError("Requested PDF page is out of bounds")
        spread = spread_size(doc)
        rtl = any(lang in language.split("+") for lang in ("fas", "ara", "urd", "heb"))
        for number in pages:
            entry = {"pdf_page": number, "panels": [], "status": "needs_review"}
            result["pages"].append(entry)
            try:
                with closing(doc[number - 1]) as page, render(page) as image:
                    entry["vector_arrow_candidates"] = vector_arrows(page)
                    try:
                        entry["directed_link_candidates"] = directed_links(page)
                    except (pdfium.PdfiumError, ValueError, OverflowError):
                        entry["diagram_status"] = "incomplete"
                    panels = page_panels(image, rtl, spread=image.size == spread)
                    for side, box in panels:
                        lines = ocr_panel(image, box, command, language, timeout)
                        if number not in toc_pages:
                            lines = recover_skipped_lines(image, box, lines, command, language, timeout)
                            if check_latin and "fas" in language.split("+"):
                                check_latin_symbols(image, lines, command, timeout)
                        record = {"side": side, "lines": lines}
                        if number in toc_pages:
                            record["toc_rows"] = toc_rows(image, box, lines, command, language, timeout)
                            if digit_font and "fas" in language.split("+"):
                                record["digit_candidates"] = persian_column(image, box, digit_font)
                                read_labels(image, box, record["digit_candidates"], command, timeout)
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
    cli.add_argument("--check-latin", action="store_true", help="Suggest Latin alternatives for isolated digits in Persian prose")
    cli.add_argument("--digit-font", type=Path, help="Local Persian font for optional OpenCV digit drafts")
    options = cli.parse_args()
    command = ["wsl.exe", "-d", options.wsl_distro, "--", "tesseract"] if options.wsl_distro else ["tesseract"]
    print(json.dumps(scan(options.pdf, list(dict.fromkeys(options.pages)), command, options.language,
                          min(60, max(1, options.timeout)), options.toc_page, options.digit_font, options.check_latin), ensure_ascii=False, indent=2))
