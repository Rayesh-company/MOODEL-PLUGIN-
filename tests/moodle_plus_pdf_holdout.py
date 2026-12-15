"""Independent Persian PDF checks. The references were transcribed from the rendered first pages."""
import asyncio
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


async def verify():
    for path, number, gold in subjects:
        content = path.read_bytes()
        started = time.monotonic()
        result = await extract(content)
        text = normalize(result["pages"][0].get("text", ""))
        print(json.dumps({"file": path.name, "sha256": hashlib.sha256(content).hexdigest(),
                          "pages": len(result["pages"]), "usable": sum(bool(p.get("text")) for p in result["pages"]),
                          "reference_hits": [item for item in gold if normalize(item) in text],
                          "expected_references": len(gold), "seconds": round(time.monotonic() - started, 2)},
                         ensure_ascii=False))
        assert not result.get("issue") and len(result["pages"]) == number
        assert all(normalize(item) in text for item in gold), [item for item in gold if normalize(item) not in text]


asyncio.run(verify())
