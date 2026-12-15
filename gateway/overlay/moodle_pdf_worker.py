"""Extract exact page text in a disposable process using the pinned PDFium binding."""

import argparse
import ctypes
import io
import json
import math
import re
import sys
from contextlib import closing
from pathlib import Path

import pypdfium2 as pdfium
from pypdfium2 import raw


MAX_BYTES = 12 * 1024 * 1024
MAX_PAGES = 100
MAX_TEXT_BYTES = 256 * 1024
RANGED_MAX_BYTES = 100 * 1024 * 1024
RANGED_MAX_PAGES = 500
PAGES_PER_RANGE = 16

INVALID_TEXT = re.compile(r"[\x00-\x08\x0b\x0c\x0e-\x1f\x7f-\x9f\ufffd\ufffe\uffff]")
# Legacy Type 1 glyph names verified against their rendered shapes. The PDF
# supplies the glyph name for each code through its own Encoding Differences.
FRACTION_BAR = "\x1f"
MATH_PI_GLYPHS = {
    "MathematicalPi-One": {
        "H11002": "−", "H11032": "′", "H9270": "τ",
        # The long bar separates stacked operands, whose reading order
        # is ambiguous. Keep a visible gap even when its byte is a tab.
        "H5007": FRACTION_BAR,
        "H11001": "+", "H11005": "=", "H11017": "≦", "H11022": ">",
        "H11271": "≫", "H11349": "≤", "H11350": "≥", "HS11350": "≱",
        "H9001": "A", "H9004": "Δ", "H9024": "Ω", "H9251": "α", "H9252": "β", "H9262": "μ",
    },
    "MathematicalPi-Three": {"H11061": "≅", "H20648": "∥", "H20904": "|",
                              "H20841": "|", "H20898": "(", "H20899": ")"},
    "MathematicalPi-Four": {"H11549": "=", "H11557": "∞", "H11546": "−",
                             "H9024": "Ω", "H9262": "μ"},
    "MathematicalPi-Six": {"H11018": ":"},
}


def page_font_encodings(content):
    """Read Type 1 glyph names without relying on fixed document-specific codepoints."""
    from pdfminer.encodingdb import name2unicode
    from pdfminer.pdfpage import PDFPage
    from pdfminer.pdftypes import resolve1
    from pdfminer.psparser import literal_name

    stream = content.open("rb") if isinstance(content, Path) else io.BytesIO(content)
    with stream:
        yield from read_font_encodings(stream, PDFPage, name2unicode, resolve1, literal_name)


def conflicting_digits(font, resource, manager):
    """Check Identity-H subsets whose ToUnicode collapses different decimal digits."""
    from pdfminer.pdffont import TrueTypeFont
    from pdfminer.pdftypes import resolve1

    descendant, = resolve1(font["DescendantFonts"])
    descendant = resolve1(descendant)
    if getattr(descendant.get("Subtype"), "name", "") != "CIDFontType2":
        return None
    if getattr(resolve1(descendant.get("CIDToGIDMap")), "name", None) != "Identity":
        return None
    parsed = manager.get_font(getattr(resource, "objid", None), font)
    source = getattr(parsed.unicode_map, "cid2unichr", {})
    digits = {i: c for i, c in source.items() if len(c) == 1 and c.isdecimal()}
    if len(digits) < 2 or len(set(digits.values())) == len(digits):
        return None
    descriptor = resolve1(descendant["FontDescriptor"])
    data = resolve1(descriptor["FontFile2"]).get_data()
    if len(data) > 8 * 1024 * 1024:
        return None
    cmap = TrueTypeFont(parsed.fontname, io.BytesIO(data)).create_unicode_map().cid2unichr
    # Require the full ten-glyph decimal alphabet and a demonstrated collision.
    values = {i: str(int(c)) for i, c in cmap.items() if len(c) == 1 and c.isdecimal()}
    if set(values.values()) != set("0123456789") or not digits.keys() <= values.keys():
        return None
    if len({(c, values[i]) for i, c in digits.items()}) <= len(set(digits.values())):
        return None
    return parsed, {i: (c, values[i]) for i, c in digits.items()}


def digit_positions(page, manager, maps):
    from pdfminer.pdfdevice import PDFTextDevice
    from pdfminer.pdfinterp import PDFPageInterpreter

    positions = {}

    class Reader(PDFTextDevice):
        def render_char(self, matrix, font, fontsize, scaling, rise, cid, ncs, graphicstate):
            pair = maps.get(font, {}).get(cid)
            if pair and not rise:
                key = (font.fontname, round(matrix[4], 2), round(matrix[5], 2))
                positions.setdefault(key, set()).add(pair)
            return font.char_width(cid) * fontsize * scaling

    PDFPageInterpreter(manager, Reader(manager)).process_page(page)
    return positions


def repair_decimal_digits(layer, units, bounded, fonts, positions):
    """Require the same font, source character and origin in two independent readers."""
    source = list(units)
    for i, char in enumerate(units):
        if not char.isdecimal():
            continue
        buf = ctypes.create_string_buffer(256)
        raw.FPDFText_GetFontInfo(layer.raw, i, buf, len(buf), None)
        name = buf.value.decode("utf-8", "replace")
        if name not in fonts:
            continue
        x, y = ctypes.c_double(), ctypes.c_double()
        raw.FPDFText_GetCharOrigin(layer.raw, i, x, y)
        candidates = set()
        for dx in (-.01, 0, .01):
            for dy in (-.01, 0, .01):
                candidates.update(positions.get((name, round(x.value + dx, 2), round(y.value + dy, 2)), ()))
        # A known broken map cannot substantiate an unmatched or ambiguous value.
        pair = next(iter(candidates)) if len(candidates) == 1 else None
        source[i] = pair[1] if pair and pair[0] == char else "\ufffd"
    if units.replace("\r", "").replace("\n", "") != bounded.replace("\r", "").replace("\n", ""):
        if source != list(units):
            raise ValueError("Unaligned decimal glyphs")
        return units, bounded
    visible = iter(c for c in source if c not in "\r\n")
    return "".join(source), "".join(c if c in "\r\n" else next(visible) for c in bounded)


def read_font_encodings(stream, pdf_page, name2unicode, resolve1, literal_name):
    from pdfminer.pdfinterp import PDFResourceManager

    manager = PDFResourceManager()
    cache = {}
    for page in pdf_page.get_pages(stream):
        encodings = {}
        maps = {}
        for reference in resolve1(page.resources.get("Font", {})).values():
            font = resolve1(reference)
            if (getattr(font.get("Encoding"), "name", "") == "Identity-H"
                    and "ToUnicode" in font and getattr(reference, "objid", None)):
                try:
                    if reference.objid not in cache:
                        cache[reference.objid] = conflicting_digits(font, reference, manager)
                    if record := cache[reference.objid]:
                        maps[record[0]] = record[1]
                except Exception:
                    cache[reference.objid] = None
            if not font.get("Subtype") or literal_name(font["Subtype"]) != "Type1" or not font.get("BaseFont"):
                continue
            name = literal_name(font["BaseFont"]).split("+")[-1]
            encoding = resolve1(font.get("Encoding"))
            values = {}
            code = 0
            for entry in resolve1(encoding.get("Differences", [])) if isinstance(encoding, dict) else ():
                if isinstance(entry, int):
                    code = entry
                    continue
                glyph = literal_name(entry)
                value = MATH_PI_GLYPHS.get(name, {}).get(glyph)
                if value == FRACTION_BAR:
                    values[code] = FRACTION_BAR
                elif value is None:
                    try:
                        value = name2unicode(glyph)
                    except (KeyError, ValueError):
                        pass
                if value and not INVALID_TEXT.search(value):
                    values[code] = value
                code += 1
            encodings.setdefault(name, []).append(values)
        if maps:
            encodings[None] = (page, manager, maps)
        yield encodings


def fraction_operand(row):
    """Read a single baseline with optional lowered subscripts, never powers."""
    row.sort()
    if not row:
        return None
    bottoms = [b for _, b, _, _, c in row if c.isalnum()]
    if not bottoms or max(t for _, _, _, t, _ in row) - min(bottoms) > 14:
        return None
    # Raised numerals must not be joined to the preceding base as digits.
    if any(c.isdigit() and b > min(bottoms)+2.5 for _, b, _, _, c in row):
        return None
    text = ""
    edge = None
    depth = 0
    for left, bottom, right, top, char in row:
        depth += int(char == "(") - int(char == ")")
        if depth < 0:
            return None
        if not re.fullmatch(r"[a-zA-Z0-9αβμΩΔ.′+−()]", char):
            return None
        if edge is not None:
            if not -3 <= left - edge <= 7:
                return None
            if char.isdigit() and text[-1].isdigit():
                if left-edge > 3.2:
                    return None
            elif left-edge > 2.5 and char not in "+−" and text[-1] not in "+−":
                text += " "
        text += char
        edge = right
    if depth or text[-1] in "+−.":
        return None
    return re.sub(r"(?<=\S)([+−])", r" \1 ", text)


def listed_operand(row):
    """Preserve a horizontal list with prose, punctuation and signed values."""
    if not row:
        return None
    row = sorted(row)
    glyphs = "".join(g[-1] for g in row)
    if (not re.fullmatch(r"[−0-9][a-zA-Z0-9.,−-]+", glyphs) or "," not in glyphs
            or not re.search("[a-z]{4}", glyphs)):
        return None
    bases = [b for _, b, _, _, c in row if c.isalnum()]
    if max(bases)-min(bases) > 3 or max(t for _, _, _, t, _ in row)-min(bases) > 11:
        return None
    value = ""
    edge = None
    for x, _, right, _, char in row:
        if edge is not None:
            gap = x-edge
            if not -1 <= gap <= 7:
                return None
            if gap > 2.5:
                value += " "
        value += char
        edge = right
    return value


def diagram_equations(layer, units, text):
    """Reorder a single interleaved formula row only when the glyphs share a baseline."""
    if not re.search(r"=(?:[ \t]*=){2,}", text):
        return []
    indexes = [i for i, c in enumerate(units) if c not in "\r\n"]
    positions = [i for i, c in enumerate(text) if c not in "\r\n"]
    if len(positions) != len(indexes):
        return []
    edits = []
    mapping = dict(zip(positions, indexes))
    for line in reversed(list(re.finditer(r"[^\r\n]+", text))):
        s = line.group()
        if (not re.fullmatch(r"[a-zA-Z0-9 ()=]{12,140}", s) or not re.search(r"= *= *=", s)
                or not re.search(r"[a-zA-Z]", s)):
            continue
        painted = [(*layer.get_charbox(mapping[line.start()+i]), c)
                   for i, c in enumerate(s) if c != " "]
        row = sorted(painted)
        if painted == row:
            continue
        if (not row or max(t for _, _, _, t, _ in row)-min(b for _, b, _, _, _ in row) > 11
                or any(not -1.5 <= g[0]-f[2] <= 6 or g[0]-f[0] < .6 for f, g in zip(row, row[1:]))):
            continue
        signs = [(t+b)/2 for _, b, _, t, c in row if c == "="]
        if max(signs)-min(signs) > .5:
            continue
        ordered = ""
        for _, b, _, _, c in row:
            if c.isalnum() and b > min(signs)-1:
                break  # A raised power must never become part of a number.
            if ordered and (c == "=" or ordered[-1] == "=" or c.isalpha() and ordered[-1].isdigit()):
                ordered += " "
            ordered += c
        else:
            if all(field.strip() for field in ordered.split("=")):
                edits.append((s, ordered))
    return edits


def fraction_edits(layer, indexes, positions, result):
    """Use only connected horizontal bars and two distinct rows of source glyphs."""
    bars = [i for i in positions if result[i] == FRACTION_BAR]
    if not bars or len(bars) > 80:
        return []
    boxes = {p: layer.get_charbox(i) for i, p in zip(indexes, positions) if result[p].strip() or p in bars}
    groups = []
    for pos in sorted(bars, key=lambda p: boxes[p][0]):
        x, y, right, top = boxes[pos]
        if not (0 < top-y <= 1.5 and right-x >= 2):
            continue
        for group in groups:
            if abs(y-group[1]) < .5 and x <= group[2] + .7:
                group[2] = max(right, group[2])
                group[3].add(pos)
                break
        else:
            groups.append([x, y, right, {pos}])
    edits = []
    for left, y, right, markers in groups:
        # Scale the search band down for inline fractions in small type.
        band = min(14, max(6, (right-left)*1.3))
        rows = [[], []]
        selected = set(markers)
        for pos, (x, bottom, end, top) in boxes.items():
            if pos in markers or not left <= (x+end)/2 <= right or abs((bottom+top)/2-y) > band:
                continue
            if (bottom < y+.5 and top > y-.5) or x < left-1 or end > right+1:
                break
            rows[int(top < y)].append((x, bottom, end, top, result[pos]))
            selected.add(pos)
        else:
            start, stop = min(selected), max(selected)+1
            if any(start <= pos < stop and pos not in selected for pos in boxes):
                continue
            numerator, denominator = (fraction_operand(row) or listed_operand(row) for row in rows)
            if numerator and denominator:
                edits.append((start, stop, f"({numerator})/({denominator})"))
    edits.sort()
    if any(a[1] > b[0] for a, b in zip(edits, edits[1:])):
        return []
    return edits


def reconnect_fractions(layer, indexes, positions, original, edits, rendered, info):
    """Some producers paint long fractions after the body of the page."""
    # A missing right-hand side must be followed by another relation.
    if not re.search(r"=\s*[=≅]", rendered):
        return rendered
    source = dict(zip(positions, indexes))
    signs = [i for i in positions if original[i] == "="]
    output = [m.start() for m in re.finditer("=", rendered)]
    if not signs or len(signs) != len(output) or len(signs) > 160:
        return rendered
    slots = {}
    for i, offset in zip(signs, output):
        if re.match(r"\s*[=≅]", rendered[offset+1:]):
            x, b, r, t = layer.get_charbox(source[i])
            slots[offset] = (r, (b+t)/2)
    if not slots:
        return rendered
    lines = re.split(r"\r\n?|\n", rendered)
    first = next(i for i, line in enumerate(lines) if line.strip())
    bounds = {n+first-1: tuple(box) for n, *box in info.get("lineBoxes", [])}
    targets = {}
    for a, b, value in edits:
        if rendered.count(value) != 1:
            continue
        start = rendered.index(value)
        line = len(re.findall(r"\r\n?|\n", rendered[:start]))
        if not lines[line].strip().startswith("("):
            continue
        bars = [layer.get_charbox(source[k]) for k in range(a, b) if original[k] == FRACTION_BAR]
        left, y, _, _ = min(bars)
        matches = [p for p, (r, h) in slots.items() if 1 <= left-r <= 7 and abs(y-h) <= 1]
        # A long expression can wrap onto its own row between two equals signs.
        if not matches and lines[line].strip() == value and len(bars) >= 2:
            for p, (r, h) in slots.items():
                following = next((q for q in output if q > p), None)
                if (following in slots and rendered[p+1:following].isspace() and "\n" in rendered[p+1:following]
                        and 20 < h-y < 40 and 20 < y-slots[following][1] < 40
                        and left < r < max(g[2] for g in bars) and abs(left-slots[following][0]) < 30):
                    matches.append(p)
        if len(matches) != 1:
            continue
        pos = matches[0]
        dest = len(re.findall(r"\r\n?|\n", rendered[:pos]))
        if dest >= line or dest not in bounds or line not in bounds:
            continue
        if pos in targets:
            return rendered
        targets[pos] = (line, dest, value)
    removed = {line for line, _, _ in targets.values()}
    for line in removed:
        rest = lines[line]
        for src, _, value in targets.values():
            if src == line:
                rest = rest.replace(value, "", 1)
        if rest.strip():
            return rendered
    for pos, (src, dest, value) in sorted(targets.items(), reverse=True):
        if dest in removed:
            return rendered
        col = pos-max(rendered.rfind("\n", 0, pos), rendered.rfind("\r", 0, pos))
        lines[dest] = (lines[dest][:col] + " " + value + " " + lines[dest][col:]).rstrip()
        x, y, r, t = bounds[dest]
        a, b, c, d = bounds[src]
        bounds[dest] = min(x, a), min(y, b), max(r, c), max(t, d)
    if not removed:
        return rendered
    info["lineBoxes"] = [[i-first+1-sum(j < i for j in removed), *box]
                         for i, box in bounds.items() if i not in removed]
    return "\n".join(line for i, line in enumerate(lines) if i not in removed)


def repair_control_glyphs(layer, text, encodings, units, info):
    if not INVALID_TEXT.search(text):
        return text
    # Compare offsets after ignoring PDFium's generated CR/LF characters.
    # An unaligned text layer must remain untouched until damage is marked below.
    indexes = [i for i, char in enumerate(units) if char not in "\r\n"]
    positions = [i for i, char in enumerate(text) if char not in "\r\n"]
    if len(positions) != len(indexes):
        return text
    result = list(text)
    for position, index in zip(positions, indexes):
        char = text[position]
        if not INVALID_TEXT.fullmatch(char):
            continue
        if raw.FPDFText_GetUnicode(layer.raw, index) != ord(char):
            continue
        if raw.FPDFText_IsHyphen(layer.raw, index) == 1:
            result[position] = "-" if text[position+1:position+2] in ("\r", "\n") else ""
            continue
        font_name = ctypes.create_string_buffer(256)
        raw.FPDFText_GetFontInfo(layer.raw, index, font_name, len(font_name), None)
        mapped = {mapping.get(ord(char)) for mapping in encodings.get(
            font_name.value.decode("utf-8", "replace").split("+")[-1], [])}
        if len(mapped) == 1 and None not in mapped:
            result[position] = mapped.pop()
    if FRACTION_BAR in result and not info.get("orderEdits") and not info.get("symbolChecks") and len(units) <= 8192:
        try:
            edits = fraction_edits(layer, indexes, positions, result)
        except (ValueError, OverflowError, pdfium.PdfiumError):
            edits = []
        if edits:
            # Merge the original PDF boxes when a stacked expression becomes one line.
            boxes = info.get("lineBoxes", [])
            original = result.copy()
            for start, stop, replacement in reversed(edits):
                first = len(re.findall(r"\r\n?|\n", text[:start].lstrip(" \t\r\n"))) + 1
                delta = len(re.findall(r"\r\n?|\n", text[start:stop]))
                merged = {}
                for n, x, y, right, top in boxes:
                    n = n if n <= first else max(first, n-delta)
                    a, b, c, d = merged.get(n, (x, y, right, top))
                    merged[n] = (min(a, x), min(b, y), max(c, right), max(d, top))
                boxes = [[n, *bounds] for n, bounds in merged.items()]
                result[start:stop] = [replacement]
            if boxes:
                info["lineBoxes"] = boxes
                try:
                    result = [reconnect_fractions(layer, indexes, positions, original, edits, "".join(result), info)]
                except (ValueError, OverflowError, pdfium.PdfiumError):
                    pass
    return "".join(result).replace(FRACTION_BAR, "\x01").replace("\x1e", "\x01")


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
        second = layer.get_charbox(i + 1)
        following = layer.get_charbox(i + 2)
        # PDFium can assign the ligature's two letters to identical boxes, or
        # split that box into adjacent halves ordered left to right. In the
        # latter case both surrounding RTL letters must confirm the order.
        split = False
        if i and re.fullmatch(r"[\u0621-\u064a\u0671-\u06d3]", units[i - 1]):
            following_center = (following[0] + following[2]) / 2
            preceding = layer.get_charbox(i - 1)
            preceding_center = (preceding[0] + preceding[2]) / 2
            tolerance = max(.01, (right - left) * .03)
            split = (second[0] > left and second[2] > right
                     and abs(right - second[0]) <= tolerance
                     and abs((right - left) - (second[2] - second[0])) <= tolerance
                     and abs(bottom - second[1]) <= tolerance and abs(top - second[3]) <= tolerance
                     and following_center < left and preceding_center > second[2]
                     and bottom < (preceding[1] + preceding[3]) / 2 < top)
        if ((box == second or split) and right > left and top > bottom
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


def repair_math_whitespace(layer, units, bounded, encodings):
    """Distinguish embedded glyphs from layout breaks before indexing lines."""
    fonts = {name: maps for name, maps in encodings.items() if name in MATH_PI_GLYPHS
             and any(code in mapping for mapping in maps for code in (9, 10, 13))}
    if not fonts:
        return units, bounded
    # Match the spaces between unchanged non-break runs. PDFium can drop
    # generated CRLF pairs in bounded text. Never move a symbol across a run.
    source = list(units)
    visible = list(bounded)
    offset = 0
    for match in re.finditer(r"[\r\n]+|\t|[^\t\r\n]+", units):
        run = match.group()
        if run[0] not in "\t\r\n":
            if not bounded.startswith(run, offset):
                return units, bounded
            offset += len(run)
            continue
        end = offset
        if run == "\t":
            if bounded[offset:offset+1] != run:
                return units, bounded
            end += 1
        else:
            while end < len(bounded) and bounded[end] in "\r\n":
                end += 1
        for index in range(match.start(), match.end()):
            if raw.FPDFText_IsGenerated(layer.raw, index) != 0:
                continue
            buf = ctypes.create_string_buffer(256)
            raw.FPDFText_GetFontInfo(layer.raw, index, buf, len(buf), None)
            maps = fonts.get(buf.value.decode("utf-8", "replace").split("+")[-1])
            if not maps:
                continue
            code = ord(units[index])
            mapped = {mapping.get(code) for mapping in maps}
            # An unresolved fraction must be marked after the line-box pass.
            value = mapped.pop() if len(mapped) == 1 else None
            value = value if value and len(value) == 1 else "\x1e"
            if bounded[offset:end] == run:
                pos = offset + index - match.start()
            elif end-offset == 1 and run.count(units[index]) == 1 and bounded[offset] == units[index]:
                pos = offset
            else:
                continue
            source[index] = visible[pos] = value
        offset = end
    if offset != len(bounded):
        return units, bounded
    return "".join(source), "".join(visible)


def native_text(page, layer, encodings=None):
    """PDFium can silently omit reversed UTF-16 pairs in bidirectional runs."""
    bounded = layer.get_text_bounded()
    count = layer.count_chars()
    if not count or count > 32768:
        return bounded, {}
    units = "".join(chr(raw.FPDFText_GetUnicode(layer.raw, i)) for i in range(count))
    if encodings:
        if None in encodings and any(c.isdecimal() for c in units):
            source_page, manager, maps = encodings[None]
            try:
                positions = digit_positions(source_page, manager, maps)
            except Exception:
                positions = {}
            units, bounded = repair_decimal_digits(layer, units, bounded,
                                                   {f.fontname for f in maps}, positions)
        # Never treat a literal input control as a fraction marker.
        units = units.replace(FRACTION_BAR, "\x01")
        bounded = bounded.replace(FRACTION_BAR, "\x01")
        units, bounded = repair_math_whitespace(layer, units, bounded, encodings)
    if rtl_layout_only(units, bounded):
        # Keep the original breaks, spaces and Persian non-joiners together
        # with their PDFium offsets before line boxes and ligature repair.
        bounded = units
    text, info = decode_units(page, layer, units, bounded)
    if encodings is not None:
        rows = []
        if info.get("lineBoxes") and not (info.get("symbolChecks") or info.get("orderEdits") or page.get_rotation()):
            try:
                rows = diagram_equations(layer, units, text)
            except (ValueError, OverflowError, pdfium.PdfiumError):
                pass
        text = repair_control_glyphs(layer, text, encodings, units, info)
        for before, after in rows:
            if text.count(before) == 1:
                text = text.replace(before, after, 1)
    return text, info


def rtl_layout_only(units, bounded):
    """True only if bounded extraction dropped separators from an RTL page."""
    if len(units) <= len(bounded) or not re.search(r"[\u0621-\u064a\u0671-\u06d3]", units):
        return False
    if re.search(r"[\ud800-\udfff]", units):
        return False
    # Bounded extraction may replace an existing separator with CRLF.
    # Require identical visible characters in order, and prohibit merging
    # any pair the bounded reader separates.
    split = re.compile(r"[ \r\n\u200c]+")
    original = split.sub(" ", units).strip(" ")
    visible = split.sub(" ", bounded).strip(" ")
    j = 0
    for char in original:
        if j < len(visible) and char == visible[j]:
            j += 1
        elif char != " ":
            return False
    return j == len(visible)


def decode_units(page, layer, units, bounded):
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


def has_vector_graphics(page):
    """Flag substantial path artwork that text extraction cannot describe."""
    width, height = page.get_size()
    edge = min(width, height)
    if not math.isfinite(edge) or edge <= 0:
        return True
    # Ignore isolated page furniture, rules and simple equation frames. A graph
    # can be one compound path or a group of small symbols across a circuit.
    count = 0
    left, bottom, right, top = width, height, 0, 0
    for item in page.get_objects(filter=(raw.FPDF_PAGEOBJ_PATH,)):
        segments = raw.FPDFPath_CountSegments(item.raw)
        if segments < 6:
            continue
        x1, y1, x2, y2 = item.get_bounds()
        if (x2 <= 0 or x1 >= width or y2 <= 0 or y1 >= height
                or min(x2 - x1, y2 - y1) < edge * .002):
            continue
        if segments >= 12 and min(x2-x1, y2-y1) >= edge * .08:
            return True
        if not height * .08 < (y1+y2)/2 < height * .90:
            continue
        left, bottom = min(left, x1), min(bottom, y1)
        right, top = max(right, x2), max(top, y2)
        count += 1
        if count >= 3 and max(right-left, top-bottom) >= edge * .08:
            return True
    return False


def inspect_page(page, encodings=None):
    with closing(page.get_textpage()) as layer:
        text, info = native_text(page, layer, encodings)
    text = text.replace("\r\n", "\n").replace("\r", "\n").strip()
    if text:
        result = {"status": "readable", **info}
        damaged = bool(INVALID_TEXT.search(text))
        if "\ufffd" in text:
            # A damaged line can hide digits. Keep a paragraph break in its
            # place, and rebase surviving locations after trimming the prefix.
            lines = ["" if "\ufffd" in line else line for line in text.split("\n")]
            skipped = next((i for i, line in enumerate(lines) if line.strip()), len(lines))
            boxes = [[n-skipped, *coords] for n, *coords in result.pop("lineBoxes", [])
                     if skipped < n <= len(lines) and lines[n-1].strip()]
            if boxes:
                result["lineBoxes"] = boxes
            text = "\n".join(lines).strip()
        # A visible gap preserves adjacent prose and never joins operands.
        text = INVALID_TEXT.sub("\ufffd", text)
        try:
            partial = (damaged or next(page.get_objects(filter=(raw.FPDF_PAGEOBJ_IMAGE,)), None) is not None
                       or has_vector_graphics(page))
        except (ValueError, OverflowError, pdfium.PdfiumError):
            partial = True  # Preserve native text when geometry cannot be inspected.
        if partial:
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


def prepare(content, page_range=None, inventory=False):
    """Emit the legacy manifest or a bounded range of the original pages."""
    bounded = page_range or inventory
    byte_limit = RANGED_MAX_BYTES if bounded else MAX_BYTES
    page_limit = RANGED_MAX_PAGES if bounded else MAX_PAGES
    size = content.stat().st_size if isinstance(content, Path) else len(content)
    if size > byte_limit:
        emit({"issue": "file-limit"})
        return
    try:
        document = pdfium.PdfDocument(content)
    except pdfium.PdfiumError as error:
        emit({"issue": "password" if error.err_code == raw.FPDF_ERR_PASSWORD else "corrupt"})
        return

    with closing(document):
        total = len(document)
        if total > page_limit:
            emit({"issue": "page-limit", "pageCount": total})
            return
        if not total:
            emit({"issue": "corrupt"})
            return
        if inventory:
            emit({"pageCount": total})
            return
        start, end = page_range or (1, total)
        if not 1 <= start <= end <= total or (page_range and end - start >= PAGES_PER_RANGE):
            emit({"issue": "range-limit", "pageCount": total})
            return
        header = {"pageCount": total}
        if page_range:
            header.update(firstPage=start, lastPage=end)
        emit(header)
        remaining = MAX_TEXT_BYTES
        location_budget = 2 * 1024 * 1024
        encodings = page_font_encodings(content)
        for number in range(1, end + 1):
            try:
                fonts = next(encodings, {})
            except Exception:
                # Malformed font metadata cannot take down PDFium extraction.
                fonts = {}
            if number < start:
                continue
            try:
                with closing(document[number - 1]) as page:
                    result = inspect_page(page, fonts)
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
    cli = argparse.ArgumentParser(description="Extract page evidence from a bounded PDF.")
    mode = cli.add_mutually_exclusive_group()
    mode.add_argument("--pages", nargs=2, type=int, metavar=("FIRST", "LAST"))
    mode.add_argument("--inventory", action="store_true")
    cli.add_argument("--file", type=Path, help="Local verified file in the API's temporary directory")
    options = cli.parse_args()
    limit = RANGED_MAX_BYTES if options.pages or options.inventory else MAX_BYTES
    prepare(options.file or sys.stdin.buffer.read(limit + 1), options.pages, options.inventory)
