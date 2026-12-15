"""Select review evidence using section markers in the current PDF extraction."""

import re
from collections import Counter
from statistics import median

from api.moodle_assistant_retrieval import CONTEXT_CHARS, MAX_RESULTS, overview_passages, tokens

AGENDA = {"فهرست", "فهرست مطالب", "سرفصل ها", "سر فصل ها",
          "contents", "table of contents", "agenda", "المحتويات", "الفهرس"}
CHAPTER = re.compile(
    r"(?:فصل (?:[0-9]+|اول|دوم|سوم|چهارم|پنجم|ششم|هفتم|هشتم|نهم|دهم)"
    r"|(?:chapter|part|unit) [0-9]+"
    r"|(?:الفصل|الوحدة) (?:[0-9]+|الأول|الثاني|الثالث|الرابع|الخامس))"
)
PURPOSE = re.compile(
    r"^(?:لزوم|ضرورت|اهمیت|چرا|نیاز به|سبب|أهمية|ضرورة|لماذا|why|importance of|need for)\b"
)
MAX_SECTIONS = 5
NUMBERED_HEADING = re.compile(r"^\s*([1-9]\d?)\.([1-9]\d?)\s+([A-Z][A-Z ,()&/\-–—]+)$")


def textbook_sections(pages, passages):
    """Recognize numbered headings confirmed by multiple sections and a chapter label."""
    headings = {}
    chapter_label = False
    for page in pages:
        lines = page["text"].splitlines()
        chapter_label |= any("".join(line.lower().split()) == "chapter" for line in lines[:3])
        for line in lines:
            if match := NUMBERED_HEADING.fullmatch(line.strip()):
                chapter, section, title = match.groups()
                headings.setdefault((int(chapter), int(section)), (page["number"], title.strip()))
    if not chapter_label or len(headings) < 4:
        return None
    by_chapter = {}
    for (chapter, _), heading in sorted(headings.items()):
        by_chapter.setdefault(chapter, []).append(heading)
    starts = sorted(set([pages[0]["number"], *(entries[0][0] for entries in list(by_chapter.values())[1:])]))
    if len(starts) > MAX_SECTIONS:
        return None
    # When a long chapter has more material, split it at an actual subsection.
    boundaries = sorted({page for page, _ in headings.values()} - set(starts))
    last = pages[-1]["number"] + 1
    while len(starts) < MAX_SECTIONS:
        spans = [(a, b) for a, b in zip(starts, starts[1:] + [last]) if b - a >= 16
                 and any(a+5 <= n <= b-5 for n in boundaries)]
        if not spans:
            break
        a, b = max(spans, key=lambda span: span[1] - span[0])
        starts.append(min((n for n in boundaries if a+5 <= n <= b-5), key=lambda n: abs(n-(a+b)/2)))
        starts.sort()
    sections = [[p for p in passages if a <= p["page"] < b] for a, b in zip(starts, starts[1:] + [last])]
    return [section for section in sections if section]


def _signature(line):
    values = tokens(line)
    return " ".join("#" if token.isdecimal() and i in {0, len(values) - 1} else token
                    for i, token in enumerate(values))


def _content_lines(pages):
    by_page = {p["number"]: [(n, _signature(line)) for n, line in enumerate(p["text"].split("\n"), 1)
                             if line.strip()] for p in pages}
    edge_counts = Counter(line for lines in by_page.values()
                          for line in {line for _, line in lines[:2] + lines[-2:]} if line)
    return {
        number: [(n, line) for idx, (n, line) in enumerate(lines)
                 if line and line != "#" and (line in AGENDA or
                     min(idx, len(lines) - idx - 1) >= 2 or
                     edge_counts[line] < max(3, (len(pages) + 4) // 5))]
        for number, lines in by_page.items()
    }


def _chapter_page(page):
    # A running title such as “Software Engineering – Chapter 1” is not a chapter divider.
    lines = [" ".join(tokens(line)) for line in page["text"].splitlines() if line.strip()]
    return len(lines) <= 6 and any(CHAPTER.fullmatch(line) for line in lines[:4])


def _centered_dividers(pages, content):
    # An unnumbered title slide may separate two topics within one chapter. Use
    # geometry only if there are enough line locations to establish a page scale.
    boxes = [box for page in pages for box in page.get("lineBoxes", ())]
    if len(boxes) < 20:
        return set()
    top = max(box[4] for box in boxes)
    height = median(box[4] - box[2] for box in boxes)
    result = set()
    for page in pages:
        number = page["number"]
        lines = content[number]
        if page["status"] != "readable" or len(lines) != 1 or len(lines[0][1].split()) < 2:
            continue
        line_number, _ = lines[0]
        for n, _, bottom, _, upper in page.get("lineBoxes", ()):
            if (n == line_number and .35 * top < (bottom + upper) / 2 < .68 * top
                    and upper - bottom >= 1.35 * height):
                result.add(number)
                break
    return result


def _sample_section(section, count):
    by_page = {}
    for part in section:
        by_page.setdefault(part["page"], []).append(part)
    numbers = sorted(by_page)
    selected = [max(by_page[numbers[0]], key=lambda part: len(part["text"]))]
    if count == 1:
        return selected
    # Anchor the windows at equally spaced points from the opening to the end.
    # This gives the final window room even if a chapter receives only two picks.
    cuts = [(2 * i + 1) * len(numbers) // (2 * (count - 1)) for i in range(count - 1)]
    for start, end in zip(cuts, cuts[1:] + [len(numbers)], strict=True):
        window = [part for number in numbers[start:end] for part in by_page[number]]
        focus = [part for part in window if part.get("review_focus")]
        selected.extend(overview_passages(focus or window, max_results=1))
    return selected


def outline_review(pages, passages):
    """Return original passages and groups of passage IDs, or None without reliable sections."""
    by_page = {}
    for part in passages:
        by_page.setdefault(part["page"], []).append(part)
    pages = [page for page in pages if page["number"] in by_page]
    if len(pages) < 4:
        return None
    content = _content_lines(pages)
    chapters = {page["number"] for page in pages if _chapter_page(page)}
    agendas = {number for number, lines in content.items()
               if any(line in AGENDA for _, line in lines[:3])}
    markers = chapters | agendas
    if len(markers) < 2:
        sections = textbook_sections(pages, passages)
        return select_sections(sections) if sections else None
    dividers = _centered_dividers(pages, content) if len(chapters) >= 2 else set()
    structure = markers | dividers
    # A purpose statement under a repeated topic heading is stronger evidence
    # about the section than another glossary entry or a figure label.
    headings = Counter(lines[0][1] for number, lines in content.items() if lines and number not in structure)
    sections = [[]]
    for page in pages:
        number = page["number"]
        if number in structure:
            if number in markers or len(sections[-1]) >= 3:
                sections.append([])
            continue
        if number < min(structure) <= pages[0]["number"] + 2:
            continue  # Cover material before the first chapter or agenda.
        lines = content[number]
        if sum(len(line.split()) for _, line in lines) >= 7:
            focus_terms = [line for _, line in lines[:3] if PURPOSE.match(line)]
            if headings[lines[0][1]] > 1 and focus_terms:
                for part in by_page[number]:
                    text = " ".join(tokens(part["text"]))
                    sections[-1].append(dict(part, review_focus=True)
                                        if any(term in text for term in focus_terms) else part)
            else:
                sections[-1].extend(by_page[number])

    return select_sections([section for section in sections if section])


def select_sections(sections):
    if len(sections) < 2:
        return None
    while len(sections) > MAX_SECTIONS:
        i = min(range(len(sections) - 1), key=lambda n: len(sections[n]) + len(sections[n + 1]))
        sections[i:i + 2] = [sections[i] + sections[i + 1]]

    capacities = [len({part["page"] for part in section}) for section in sections]
    quotas = [1] * len(sections)
    for _ in range(min(MAX_RESULTS, sum(capacities)) - len(sections)):
        i = min((n for n, cap in enumerate(capacities) if quotas[n] < cap),
                key=lambda n: (quotas[n], -capacities[n]))
        quotas[i] += 1
    chosen = [_sample_section(section, quota) for section, quota in zip(sections, quotas, strict=True)]
    sizes = [sum(len(part["text"]) for part in group) for group in chosen]
    while sum(sizes) > CONTEXT_CHARS:
        # Keep a passage from every section. Resample a smaller quota instead
        # of dropping its final passage after the windows have been assigned.
        eligible = [n for n, quota in enumerate(quotas) if quota > 1]
        if not eligible:
            return None
        i = max(eligible, key=lambda n: (quotas[n], sizes[n]))
        quotas[i] -= 1
        chosen[i] = _sample_section(sections[i], quotas[i])
        sizes[i] = sum(len(part["text"]) for part in chosen[i])

    selected = []
    groups = []
    for section in chosen:
        groups.append(tuple(range(len(selected) + 1, len(selected) + len(section) + 1)))
        selected.extend(section)
    return selected, tuple(groups)
