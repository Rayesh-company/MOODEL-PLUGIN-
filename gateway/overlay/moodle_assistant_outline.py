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


CONTENTS = {
    "fa": ("موضوعات اصلی جزوه را به ترتیب و با شمارهٔ صفحه فهرست کن", "فهرست مطالب",
           "فهرست مطالب جزوه", "فهرست مطالب را با شماره صفحه بده", "سرفصل ها"),
    "en": ("List the main topics in order with page numbers", "contents", "table of contents",
           "show the table of contents", "list the main topics with page numbers"),
    "ar": ("اعرض الموضوعات الرئيسية بالترتيب مع أرقام الصفحات", "فهرس المحتويات", "الفهرس"),
}

CONTENTS_REQUESTS = {
    "fa": re.compile(
        r"(?:فهرست مطالب|(?:سر ?فصل|عنوان|موضوع)(?: ها(?:ی)?)?(?: اصلی)?)"
        r"(?: (?:جزوه|کتاب|درس|فایل|پی دی اف))?(?: (?:را|رو))?"
        r"(?: به ترتیب(?: صفحه| صفحات)?)?(?: (?:با|همراه با) شماره(?: های)? (?:صفحه|صفحات))?"
        r"(?: (?:فهرست کن|بنویس|بده|نمایش بده|نشان بده))?"
    ),
    "en": re.compile(
        r"(?:(?:could you|can you) )?(?:(?:show|give)(?: me)? |list )?(?:the )?"
        r"(?:table of contents|outline|(?:main |major )?(?:topics|sections|headings))"
        r"(?: (?:in|of|for) (?:this |the )?(?:pdf|document|handout|book|lesson))?"
        r"(?: in (?:page )?order)?(?: with (?:their )?page numbers)?"
    ),
    "ar": re.compile(
        r"(?:(?:اعرض|اذکر) )?(?:فهرس المحتویات|عناوین الفصول|الموضوعات الرئیسیة)"
        r"(?: (?:فی|من) (?:الملف|الکتاب|الدرس))?(?: بالترتیب)?"
        r"(?: (?:مع|حسب) (?:أرقام|ارقام) الصفحات)?"
    ),
}


def contents_language(question):
    query = " ".join(tokens(question)).removeprefix("لطفا ").removeprefix("please ").removeprefix("رجاء ")
    for language, prompts in CONTENTS.items():
        if any(query == " ".join(tokens(prompt)) for prompt in prompts) or CONTENTS_REQUESTS[language].fullmatch(query):
            return language
    return None


SECTION = re.compile(r"^(\d{1,3}(?:[.٫]\d{1,3}){1,3})[.)]?\s+([^\W\d_].{2,110})$")
SUPPLEMENT = {"problems", "exercises", "references", "bibliography", "appendix", "summary",
              "تمرین ها", "تمرینات", "منابع", "خلاصه", "المراجع", "التمارين"}


LESSON_LABEL = re.compile(
    r"(?:جلس[ۀەه]|درس|فصل|session|lesson|lecture|unit|chapter|الدرس|المحاضرة|الفصل) "
    r"(?:\d{1,3}|[^\W\d_]{2,16})$")


def lesson_titles(pages, by_page):
    """Find a title below an ordinal on sparse divider pages, in visual order."""
    for page in pages:
        lines = page["text"].splitlines()
        boxes = sorted((b for b in page.get("lineBoxes", []) if 1 <= b[0] <= len(lines)),
                       key=lambda b: -b[4])
        if not 2 <= len(boxes) <= 12:
            continue
        label, title = boxes[:2]
        if not LESSON_LABEL.fullmatch(" ".join(tokens(lines[label[0]-1]))):
            continue
        line = " ".join(lines[title[0]-1].split())
        if (title[4] > label[2] or title[4] < label[4] * .75
                or title[4] - title[2] < .9 * (label[4] - label[2])
                or not line or len(line) > 120 or not line[0].isalpha()
                or "\ufffd" in line or line.endswith((".", "؟", "?"))):
            continue
        part = next((p for p in by_page.get(page["number"], []) if line in p["text"]), None)
        if part:
            yield part, line, False


def slide_titles(pages, by_page):
    """Select prominent, isolated lines near the top of slides, excluding footer text."""
    seen = set()
    for page in pages:
        lines = page["text"].splitlines()
        boxes = [b for b in page.get("lineBoxes", []) if 1 <= b[0] <= len(lines)]
        if len(boxes) < 2 or _chapter_page(page):
            continue
        top = max(b[4] for b in boxes)
        for n, _, bottom, _, upper in boxes[:3]:
            line = " ".join(lines[n-1].split())
            signature = " ".join(tokens(line))
            if (upper < top * .75 or upper-bottom < top * .048 or not line
                    or re.match(r"^(?:شکل|جدول|figure|table|fig\.?)\s", line, re.I)
                    or not line[0].isalpha() or not 2 <= len(signature.split()) <= 12
                    or len(line) > 95 or line.endswith((".", "،", ":", ",")) or "\ufffd" in line
                    or any(bottom - top * .06 < b[4] <= bottom for b in boxes)):
                continue
            if signature in seen:
                break
            part = next((p for p in by_page.get(page["number"], []) if line in p["text"]), None)
            if part:
                seen.add(signature)
                yield part, line, False
            break


def contents_rows(pages, parts):
    """Scan original lines, but only expose exact spans in authorized passages."""
    by_page = {}
    for part in parts:
        by_page.setdefault(part["page"], []).append(part)
    headings, samples, running = [], [], {}
    numbered = set()
    seen = set()
    gaps = False
    content = _content_lines(pages)
    for page in sorted(pages, key=lambda p: p["number"]):
        number = page["number"]
        candidates = by_page.get(number, [])
        if not candidates:
            gaps |= page["status"] != "blank"
            continue
        lines = [" ".join(line.split()) for line in page["text"].splitlines()]
        allowed = {n for n, _ in content[number]}
        sample = None
        for i, line in enumerate(lines):
            if not line or "\ufffd" in line or len(line) > 140 or i+1 not in allowed:
                continue
            signature = " ".join(tokens(line))
            match = SECTION.fullmatch(line)
            if line.lower() == "chapter" and i < 3:
                for end in range(i+1, min(i+4, len(lines))):
                    if SECTION.fullmatch(lines[end]) or not lines[end]:
                        break
                    line += " " + lines[end]
                if len(line) > 140 or "\ufffd" in line or not re.search(r"\b\d{1,3}\b", line):
                    continue
            elif match:
                key, title = match.groups()
                if title[0].islower() or re.search(r"[−+×÷]\d", title) or re.search(r"[.!?:;]\s|[.!?:;]$", title):
                    continue
                header = re.fullmatch(r"(.{4,90})\s+\d{1,4}", title)
                if header and (header[1].isalpha() or header[1].istitle()):
                    short = line.rsplit(" ", 1)[0]
                    part = next((p for p in candidates if short in p["text"]), None)
                    if part:
                        running.setdefault((key, short), []).append(part)
                    continue
                # Suppress running headers ending in a printed page number and equations.
                if (key in seen or re.search(r"\s\d+$|[=<>≦≧]", title)
                        or sum(c.isalpha() for c in title) < 4):
                    continue
                following = lines[i+1] if i+1 < len(lines) else ""
                if (title.isupper() and re.fullmatch(r"[A-Z][A-Z ,()&/\-–—]{3,55}", following)
                        and len(line + following) < 140 and following.lower() not in SUPPLEMENT
                        and any(line + " " + following in p["text"] for p in candidates)):
                    line += " " + following
            elif CHAPTER.fullmatch(signature):
                if _chapter_page(page) and i+1 < len(lines):
                    expanded = line + " " + lines[i+1]
                    if (len(expanded) <= 120 and lines[i+1][:1].isalpha() and "\ufffd" not in expanded
                            and any(expanded in p["text"] for p in candidates)):
                        line = expanded
            elif signature not in SUPPLEMENT:
                if (sample is None and 2 <= len(signature.split()) <= 12 and len(line) <= 95
                        and sum(c.isalpha() for c in line) >= 8 and not re.search(r"[=<>]|[.!?؟]$", line)):
                    part = next((p for p in candidates if line in p["text"]), None)
                    if part:
                        sample = (part, line, True)
                continue
            part = next((p for p in candidates if line in p["text"]), None)
            if part:
                if match:
                    seen.add(key)
                    numbered.add(key.split(".")[0])
                headings.append((part, line, False))
        if not sample:
            for part in candidates:
                quote = part["text"][:90].rsplit(" ", 1)[0] if len(part["text"]) > 90 else part["text"]
                if quote and "\ufffd" not in quote and any(c.isalpha() for c in quote):
                    sample = (part, quote, True)
                    break
        if sample:
            samples.append(sample)
    # For files beginning mid-section, repeated running titles can be the
    # only evidence of the preceding topic. Cite the first observed header.
    for (key, short), matches in running.items():
        if (key not in seen and key.split(".")[0] in numbered
                and len({p["page"] for p in matches}) >= 2):
            headings.append((matches[0], short, True))
            seen.add(key)
    occupied = {part["page"] for part, _, _ in headings}
    lessons = [row for row in lesson_titles(pages, by_page) if row[0]["page"] not in occupied]
    if len(lessons) >= 2:
        headings.extend(lessons)
    elif not numbered:
        headings.extend(row for row in slide_titles(pages, by_page) if row[0]["page"] not in occupied)
    headings.sort(key=lambda row: row[0]["page"])
    if not headings:
        return samples, True
    # A split PDF can begin in the middle of a section. Preserve an opening
    # excerpt without presenting it as the original section heading.
    if len(lessons) < 2 and samples and samples[0][0]["page"] < headings[0][0]["page"]:
        headings.insert(0, samples[0])
    return headings, gaps
