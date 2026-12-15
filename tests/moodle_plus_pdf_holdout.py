"""Independent Persian PDF checks. The references were transcribed from the rendered first pages."""
import asyncio
import base64
from unittest.mock import patch
import hashlib
import json
import re
import sys
import time
import unicodedata
from pathlib import Path

sys.path.insert(0, sys.argv[1])
from open_notebook.utils.moodle_pdf import extract

root = Path(sys.argv[2]) / "audit-checkouts/hemmat-mitgrat"
paper, = (root / "test-aval-sdk/test-ocr").glob("*.pdf")
subjects = (
    (paper, 28, ["بررسی تأثیر مزاج‌های چهار گانه طب اسلامی بر سبک رهبری",
                 "پذیرش نهایی", "مقاله"]),
    (root / "docs/guides/teacher-guide/teacher-guide-fa.pdf", 15,
     ["راهنمای معلم", "ساخت مسیر یادگیری، تولید درس و اشتراک‌گذاری با کلاس",
      "نام کاربری", "گذرواژه", "۳۰ تا ۴۵ دقیقه"]),
)


def normalize(value):
    value = unicodedata.normalize("NFKC", value).translate(str.maketrans("يك0123456789٠١٢٣٤٥٦٧٨٩",
                                                                       "یک۰۱۲۳۴۵۶۷۸۹۰۱۲۳۴۵۶۷۸۹"))
    return "".join(char for char in value if char not in "\u200c\u200e\u200f" and not char.isspace()
                   and unicodedata.category(char) != "Mn")


# Values transcribed from the rendered cells, in extraction order within each row.
# Preserve the source's slash decimals and the differing final pair on page 22.
TABLES = {
    17: ["0/7580 0/8137 0/7796", "0/8501 0/8781 0/7796", "0/7123 0/9249 0/8977",
         "0/8706", "0/4624 0/9220", "0/2783 0/3621 0/8439"],
    18: ["0/3079", "0/3145", "0/3122", "0/2524 0/077", "0/368 0/3423 0/1071", "0/7123 0/222"],
    19: ["1 -0/008 0/133", "2 0/001 0/011", "3 0/300 5/174", "4 0/467 12/316",
         "5 0/065 1/439", "6 0/053 1/149", "7 0/218 5/363", "8 0/525 13/427",
         "9 0/135 3/127", "10 0/089 1/525", "11 0/126 2/184", "12 0/299 4/866"],
    21: ["26 2/4 -0/865 0/211", "0/000 -8/857", "24 3/32 1/207 1/186",
         "26 3/28 0/558 0/960", "0/001 -3/663", "16 2/54 0/213 -0/563",
         "14 3/73 0/668 -0/233", "0/000 0/628 0/469", "26 2/52 -1/002 0/428", "16 3/29 -1/192 1/312"],
    22: ["0/000 0/17391 -0/76803", "0/000 0/18143 -1/20330", "0/000 0/17391 0/76803",
         "0/104 0/20030 -0/43527", "0/000 0/18143 1/20330", "0/104 0/20030 0/43257"],
}


def check_tables(pages):
    fields = 0
    for number, expected in TABLES.items():
        page = pages[number-1]
        assert page["number"] == number
        lines = page["text"].splitlines()
        positioned = {box[0] for box in page["lineBoxes"]}
        rows = []
        for i, line in enumerate(lines, 1):
            if len(line) > 55 or not re.search(r"\d/\d", line):
                continue
            assert i in positioned
            rows.append(" ".join(re.findall(r"[-+−]?\d+(?:/\d+)?", line)))
        assert rows == expected, (number, rows)
        fields += sum(len(row.split()) for row in rows)
    print(f"Matched {fields} numeric fields in Persian tables")


async def check_table_evidence(content):
    from api import moodle_assistant_api as assistant
    from api import moodle_assistant_retrieval as retrieval

    document = dict(key="file:137", kind="pdf", revision=hashlib.sha1(content).hexdigest(),
                    data=base64.b64encode(content).decode())

    async def tied(notebook, question, previous, texts, usage):
        return [0.0] * len(texts)

    cases = [
        ("در جدول ۲ صفحه ۱۷ میانگین واریانس استخراج‌شده برای رهبری تحول‌گرا چقدر است؟",
         17, "رهبری تحولگرا 0/7580 0/8137 0/7796"),
        ("در جدول ۶ ضریب مسیر فرضیه ۱ چند است؟", 19, "1 مزاج بلغم رهبری تحولگرا -0/008 0/133"),
    ]
    for question, page, quote in cases:
        request = assistant.Request(notebook="notebook:benchmark", documents=[document],
                                    history=[], question=question)
        with patch.object(retrieval, "semantic_scores", side_effect=tied):
            selection = await assistant.passages(request)
        first = selection.parts[0]
        assert first["page"] == page and quote in first["text"]
        output = json.dumps({"answer": quote, "citations": [{"passage": 1, "quote": quote}]})
        ref, = assistant.verify(output, selection.parts)["citations"]
        assert ref["page"] == page and ref["quote"] == quote and ref["lineBoxes"]
    print("Both Persian table rows ranked first with tied scores and verified citation locations")


async def verify():
    for path, number, gold in subjects:
        content = path.read_bytes()
        started = time.monotonic()
        result = await extract(content)
        if path == paper:
            assert hashlib.sha256(content).hexdigest() == "4d57a8eacdb795442681e50caa378a1adabe2287184a887de38956bb16a96d8f"
            check_tables(result["pages"])
            await check_table_evidence(content)
        text = normalize(result["pages"][0].get("text", ""))
        print(json.dumps({"file": path.name, "sha256": hashlib.sha256(content).hexdigest(),
                          "pages": len(result["pages"]), "usable": sum(bool(p.get("text")) for p in result["pages"]),
                          "reference_hits": [item for item in gold if normalize(item) in text],
                          "expected_references": len(gold), "seconds": round(time.monotonic() - started, 2)},
                         ensure_ascii=False))
        assert not result.get("issue") and len(result["pages"]) == number
        assert all(normalize(item) in text for item in gold), [item for item in gold if normalize(item) not in text]


asyncio.run(verify())
