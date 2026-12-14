"""Extract exact page text in a disposable process using the pinned PDFium binding."""

import json
import math
import re
import sys
from contextlib import closing

import pypdfium2 as pdfium
from pypdfium2 import raw


MAX_BYTES = 12 * 1024 * 1024
MAX_PAGES = 100
MAX_TEXT_BYTES = 256 * 1024


def emit(value):
    # Keep stdout byte-safe even on systems whose console defaults to another encoding.
    print(json.dumps(value), flush=True)


def glyph_sample(image, layer, index, height):
    """Only compare two code units occupying the same visible glyph."""
    box = layer.get_charbox(index)
    if box != layer.get_charbox(index + 1):
        return None
    left, bottom, right, top = box
    x, y, r, b = (round(v * 5) for v in (left, height - top, right, height - bottom))
    if not (0 <= x < r <= image.width and 0 <= y < b <= image.height and min(r - x, b - y) >= 5):
        return None
    with image.crop((x, y, r, b)) as crop, crop.resize((32, 32)) as scaled:
        ink = [255 - value for value in scaled.tobytes()]
    norm = math.sqrt(sum(v * v for v in ink))
    if not norm or min(ink) > 200:
        return None
    return [v / norm for v in ink]


def verified_pairs(page, layer, pairs, missing):
    width, height = page.get_size()
    if (page.get_rotation() or page.get_bbox() != (0, 0, width, height)
            or not (0 < width <= 4000 and 0 < height <= 4000 and width * height <= 480000)
            or len(missing) > 64):
        return {}
    verified = {}
    with closing(page.render(scale=5, grayscale=True)) as bitmap, bitmap.to_pil() as image:
        for pair in sorted(set(missing.values())):
            samples = [glyph_sample(image, layer, i, height) for i in pairs.get(pair, [])[:4]]
            for i, value in missing.items():
                if value != pair:
                    continue
                glyph = glyph_sample(image, layer, i, height)
                if glyph:
                    score = max((sum(a * b for a, b in zip(sample, glyph)) for sample in samples if sample),
                                default=0)
                    if score >= .98:
                        verified[i] = [round(score * 100000), *(round(x * 10) for x in layer.get_charbox(i))]
    return verified


def rtl_order(units, layer):
    """Keep character offsets stable. Repair only runs with geometric evidence."""
    edits = []
    for match in re.finditer(r"ال(?=[\u0621-\u064a\u0671-\u06d3])", units):
        i = match.start()
        left, bottom, right, top = box = layer.get_charbox(i)
        following = layer.get_charbox(i + 2)
        # A single lam-alef ligature, followed by another letter to its left.
        # Ordinary separately positioned alef and lam must stay in order.
        if (box == layer.get_charbox(i + 1) and right > left and top > bottom
                and following[0] < left and bottom < (following[1] + following[3]) / 2 < top):
            edits.append((i, "ال", "لا"))
    # PDFium sometimes reports two closing parentheses around Latin labels
    # in an RTL paragraph. Only reorder whole LTR words on one physical line.
    for match in re.finditer(r"\)([a-zA-Z]+(?: +[a-zA-Z]+)* *)\)", units):
        start, end = match.span()
        if end - start > 100 or not re.search(r"[\u0621-\u06d3]", units[max(0, start - 100):start].split("\n")[-1]):
            continue
        right, bottom, _, top = layer.get_charbox(start)
        left = layer.get_charbox(end - 1)[2]
        words = []
        for word in re.finditer("[a-zA-Z]+", match[1]):
            boxes = [layer.get_charbox(start + 1 + j) for j in range(*word.span())]
            centers = [(x + r) / 2 for x, _, r, _ in boxes]
            if (not all(left < x < right for x in centers) or
                    not all(bottom < (y + t) / 2 < top for _, y, _, t in boxes) or
                    not all(a < b for a, b in zip(centers, centers[1:]))):
                break
            words.append((centers[0], centers[-1], word.group()))
        else:
            words.sort()
            if all(a[1] < b[0] for a, b in zip(words, words[1:])):
                replacement = "(" + " ".join(w[2] for w in words) + ")"
                edits.append((start, match.group(), replacement.ljust(end - start)))
    return edits


def line_boxes(layer, units, visible=None):
    """Line numbers are one-based. Boxes are PDF coordinates in tenths of a point."""
    boxes = []
    visible = units if visible is None else visible
    # Bounded extraction can omit a generated line break between two runs.
    # Map by the unchanged sequence of non-break code units in that case.
    positions = iter(i for i, c in enumerate(units) if c not in "\r\n")
    first = None
    for n, line in enumerate(re.split(r"\r\n?|\n", visible), 1):
        indexes = [next(positions) for _ in line]
        if not line.strip():
            continue
        if first is None:
            first = n
        count = layer.count_rects(indexes[0], indexes[-1] - indexes[0] + 1)
        if not 0 < count <= 256:
            continue
        rects = [layer.get_rect(i) for i in range(count)]
        left, bottom, right, top = zip(*rects)
        bounds = min(left), min(bottom), max(right), max(top)
        if all(math.isfinite(x) and abs(x) < 100000 for x in bounds) and bounds[2] > bounds[0] and bounds[3] > bounds[1]:
            boxes.append([n - first + 1, *(round(x * 10) for x in bounds)])
        if len(boxes) == 128:
            break
    return boxes


def native_text(page, layer):
    """PDFium can silently omit reversed UTF-16 pairs in bidirectional runs."""
    bounded = layer.get_text_bounded()
    count = layer.count_chars()
    if not count or count > 32768:
        return bounded, {}
    units = "".join(chr(raw.FPDFText_GetUnicode(layer.raw, i)) for i in range(count))
    encoded = units.encode("utf-16-le", "surrogatepass")
    if encoded.decode("utf-16-le", "ignore") != bounded:
        if re.sub(r"[\r\n]", "", units) == re.sub(r"[\r\n]", "", bounded):
            try:
                return bounded, {"lineBoxes": line_boxes(layer, units, bounded)}
            except (ValueError, OverflowError, pdfium.PdfiumError):
                pass
        return bounded, {}  # Never rewrite different reading orders or off-page text.
    pairs, missing = {}, {}
    for match in re.finditer(r"[\ud800-\udbff][\udc00-\udfff]|[\udc00-\udfff][\ud800-\udbff]", units):
        pair = match.group()
        if ord(pair[0]) >= 0xdc00:
            missing[match.start()] = pair[::-1]
        else:
            pairs.setdefault(pair, []).append(match.start())
    verified = {}
    if pairs.keys() & set(missing.values()):
        try:
            verified = verified_pairs(page, layer, pairs, missing)
        except (pdfium.PdfiumError, ValueError, OverflowError):
            pass  # Keep a gap wherever the shape comparison failed.
    fixed = bytearray(encoded)
    info = {}
    if verified:
        info["recovered"] = len(verified)
        info["symbolChecks"] = [[i, *verified[i]] for i in sorted(verified)]
        for i in verified:
            fixed[2*i:2*i+4] = missing[i].encode("utf-16-le", "surrogatepass")
    try:
        if not page.get_rotation():
            edits = rtl_order(units, layer)
            if 0 < len(edits) <= 128:
                info["orderEdits"] = edits
                for i, original, replacement in edits:
                    fixed[2*i:2*(i + len(original))] = replacement.encode("utf-16-le")
        if boxes := line_boxes(layer, units):
            info["lineBoxes"] = boxes
    except (ValueError, OverflowError, pdfium.PdfiumError):
        pass  # Location metadata is optional when PDFium cannot supply a box.
    return fixed.decode("utf-16-le", "replace"), info


def inspect_page(page):
    with closing(page.get_textpage()) as layer:
        text, info = native_text(page, layer)
    text = text.replace("\r\n", "\n").replace("\r", "\n").strip()
    if text:
        result = {"status": "readable", **info}
        damaged = "\ufffd" in text
        if damaged:
            result.pop("lineBoxes", None)
            # Do not splice the halves of a damaged number or equation together.
            text = "\n".join("" if "\ufffd" in line else line for line in text.split("\n")).strip()
        if damaged or next(page.get_objects(filter=(raw.FPDF_PAGEOBJ_IMAGE,)), None) is not None:
            result.update(status="unprocessed", reason="ocr-required")
        if text:
            result["text"] = text
        return result

    width, height = page.get_size()
    if not all(math.isfinite(side) and side > 0 for side in (width, height)):
        return {"status": "unreadable", "reason": "page-error"}
    with closing(page.render(scale=min(1.0, 768 / max(width, height)), grayscale=True, draw_annots=True)) as bitmap:
        with bitmap.to_pil() as image:
            blank = image.getextrema() == (255, 255)
    return {"status": "blank"} if blank else {"status": "unprocessed", "reason": "ocr-required"}


def prepare(content):
    if len(content) > MAX_BYTES:
        emit({"issue": "file-limit"})
        return
    try:
        document = pdfium.PdfDocument(content)
    except pdfium.PdfiumError as error:
        emit({"issue": "password" if error.err_code == raw.FPDF_ERR_PASSWORD else "corrupt"})
        return

    with closing(document):
        total = len(document)
        if total > MAX_PAGES:
            emit({"issue": "page-limit", "pageCount": total})
            return
        if not total:
            emit({"issue": "corrupt"})
            return
        emit({"pageCount": total})
        remaining = MAX_TEXT_BYTES
        location_budget = 2 * 1024 * 1024
        for number in range(1, total + 1):
            try:
                with closing(document[number - 1]) as page:
                    result = inspect_page(page)
            except (pdfium.PdfiumError, ValueError, UnicodeError):
                result = {"status": "unreadable", "reason": "page-error"}
            length = len(result.get("text", "").encode("utf-8"))
            if length > remaining:
                result = {"status": "unprocessed", "reason": "text-limit"}
            else:
                remaining -= length
                extras = {k: v for k, v in result.items() if k not in ("status", "reason", "text")}
                size = len(json.dumps(extras))
                if size > location_budget:
                    for field in extras:
                        result.pop(field)
                else:
                    location_budget -= size
            emit({"number": number, **result})


if __name__ == "__main__":
    prepare(sys.stdin.buffer.read(MAX_BYTES + 1))
