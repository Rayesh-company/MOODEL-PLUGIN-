"""Match text and location markers against the prepared Source selection."""

import re
from dataclasses import dataclass

from open_notebook.exceptions import IncompleteGenerationError, InvalidInputError
from open_notebook.graphs.moodle_study_prompts import GUIDANCE, TASKS


PAGE = re.compile(r"Page (\d+)(?: \(partial text\))?:")
CLIP = re.compile(r"\[(\d\d:\d\d:\d\d\.\d{3}–\d\d:\d\d:\d\d\.\d{3})\]\s*(?:\([a-zA-Z-]+\) )?(.*)")


@dataclass(frozen=True)
class Segment:
    location: str
    text: str


def segments(content: str) -> list[Segment]:
    result = []
    filename = ""
    page = ""
    paragraph = []

    def flush():
        if paragraph:
            location = page or f"¶ {len(result) + 1}"
            result.append(Segment(filename + location, " ".join(paragraph)))
            paragraph.clear()

    for line in content.splitlines():
        line = " ".join(line.split())
        if line.startswith("\\") and line[1:].startswith(("Page", "File:", "[", "---", "\\")):
            paragraph.append(line[1:])
        elif line.startswith("File: "):
            flush()
            filename = line[6:] + " · "
            page = ""
        elif match := PAGE.fullmatch(line):
            flush()
            page = line[:-1]
        elif match := CLIP.fullmatch(line):
            flush()
            if match[2]:
                result.append(Segment(filename + match[1], match[2]))
        elif line == "---" or not line:
            flush()
        elif "|" in line:
            # Keep table rows separate so evidence cannot straddle two values.
            flush()
            paragraph.append(line)
            flush()
        else:
            paragraph.append(line)
    flush()
    if not result:
        raise InvalidInputError("Select source material with readable text.")
    return result


_SCRIPT_EQUIVALENTS = str.maketrans("كيى", "کیی")
_IGNORABLE = frozenset("\u200b\u200c\u200d\u200e\u200f\u061c\ufeff")


def _match_quote(text: str, quote: str) -> str | None:
    if quote in text:
        return quote

    # PDF extraction and model output can disagree on Arabic/Persian glyphs
    # and spacing. Match those forms only within the cited segment and return
    # the original span. Keep punctuation, digits and all other letters exact.
    positions = [index for index, value in enumerate(text) if not value.isspace() and value not in _IGNORABLE]
    comparable = "".join(text[index] for index in positions).translate(_SCRIPT_EQUIVALENTS)
    needle = "".join(value for value in quote if not value.isspace() and value not in _IGNORABLE).translate(
        _SCRIPT_EQUIVALENTS
    )
    if len(needle) < 12 or not re.search(r"[\u0600-\u06ff]", needle):
        return None
    start = comparable.find(needle)
    if start < 0 or comparable.find(needle, start + 1) != -1:
        return None
    first = positions[start]
    last = positions[start + len(needle) - 1] + 1
    # Treat a gap in the captured source as a legitimate word boundary,
    # even when the corresponding model token uses a single joined word.
    if (first and text[first - 1].isalnum() and text[first].isalnum()
            or last < len(text) and text[last - 1].isalnum() and text[last].isalnum()):
        return None
    return text[first:last]


def reference(passages: list[Segment], segment: int, quote: str) -> str:
    quote = " ".join(quote.split())
    if not 1 <= segment <= len(passages) or not quote:
        raise IncompleteGenerationError("A reference did not match its source. Generate it again.")
    passage = passages[segment - 1]
    matched = _match_quote(passage.text, quote)
    if not matched:
        raise IncompleteGenerationError("A reference did not match its source. Generate it again.")
    return f"{passage.location} · {matched}"


PAGE_CITATION = re.compile(r"(?<!\w)(?:page|p\.|صفحه[ٔ‌ی]*|الصفحة|صفحة|ص[.٫])\s*(\d{1,6})(?!\d)", re.I)
TIME = r"\d{2}:\d{2}:\d{2}\.\d{3}"
RANGE_CITATION = re.compile(rf"({TIME})\s*[-–—]\s*({TIME})")
DIGITS = str.maketrans("۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩", "01234567890123456789")
STUDY_PROMPTS = frozenset(f"{GUIDANCE}\n\n{task}" for task in TASKS.values())


def check_locations(content: str, output: str) -> None:
    """Check explicit references against the selected pages and clips, not the whole file."""
    pages = set()
    ranges = set()
    for line in content.translate(DIGITS).splitlines():
        if match := PAGE.fullmatch(line.strip()):
            pages.add(int(match[1]))
        elif match := CLIP.fullmatch(line.strip()):
            ranges.add(tuple(match[1].split("–")))

    text = output.translate(DIGITS)
    for match in PAGE_CITATION.finditer(text):
        if int(match[1]) not in pages:
            raise IncompleteGenerationError("A page reference is outside the selected material.")
    for match in RANGE_CITATION.finditer(text):
        if match.groups() not in ranges:
            raise IncompleteGenerationError("A time range does not match a selected clip.")
