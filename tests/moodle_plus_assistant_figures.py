"""Replay the original electronics PDF against the local pilot using its ingestion report."""
import json
import os
from pathlib import Path
import re
import sys
import time

import requests


def turn(session, row, question, history=()):
    started = time.monotonic()
    response = session.post(
        "http://127.0.0.1:18896/api/moodle-internal/assistant/ask",
        headers={"Authorization": "Bearer " + os.environ["OPEN_NOTEBOOK_PASSWORD"]},
        json={"notebook": row["notebook"], "question": question, "history": list(history),
              "documents": [{"key": row["source"], "revision": row["revision"], "kind": "source"}]},
        timeout=95, allow_redirects=False,
    )
    response.raise_for_status()
    reply = response.json()
    answer = reply["answer"].strip()
    print(question, round(time.monotonic() - started, 2), reply.get("notice"), len(reply["citations"]),
          [u.get("output") for u in reply.get("usage", []) if u["kind"] == "chat"], answer, flush=True)
    assert answer and not reply.get("notice"), "Excerpt-only fallback"
    return {"question": question, "answer": answer, "citations": [
        {**c, "revision": row["revision"]} for c in reply["citations"]]}


def replay_conversation(session, row):
    outline = turn(session, row, "موضوعات اصلی جزوه را به ترتیب و با شمارهٔ صفحه فهرست کن.")
    assert len(outline["citations"]) == 31
    assert all(c["quote"] in outline["answer"] for c in outline["citations"])
    review = turn(session, row, "مهم‌ترین نکته‌های درس را برای مرور کوتاه خلاصه کن.")
    assert len(review["citations"]) == 5
    follow = turn(session, row, "تنظیم‌کنندهٔ زنری رو بیشتر توضیح بده", [review])
    assert re.search("زی?نر", follow["answer"]) and re.search("ولتاژ|جریان|بار", follow["answer"])
    assert any(re.search("Zener|load resistance|output voltage", c["quote"], re.I) for c in follow["citations"])


def ask(session, row, question, page, phrase):
    reply = turn(session, row, question)
    answer = reply["answer"]
    assert any(c["page"] == page and c.get("partial") and c.get("lineBoxes")
               and phrase in c["quote"] for c in reply["citations"])
    assert all(not c["quote"].startswith("34 dc") for c in reply["citations"])
    return answer


if __name__ == "__main__":
    row = json.loads(Path(sys.argv[1]).read_text(encoding="utf-8-sig"))
    assert row["sha1"] == "5e17de2c5e2b6c505ec6cd225ae3f7410b626ae1"
    with requests.Session() as session:
        session.trust_env = False
        if "--conversation" in sys.argv[2:]:
            replay_conversation(session, row)
            sys.exit(0)
        fraction = ask(session, row,
                       "در صفحه ۹۰، در حل مثال ۴٫۲۲ برای محاسبه RC چه مقادیر عددی در صورت و مخرج کسر جایگذاری شده و حاصل نهایی چیست؟",
                       90, "(20 V − 10 V − 2 V)/(2 mA) = (8 V)/(2 mA) = 4 kΩ")
        assert all(term in fraction for term in ("20 V − 10 V − 2 V", "2 mA", "RC = 4 kΩ"))
        path = ask(session, row, "طبق توضیح شکل ۴٫۳۴ در صفحه ۷۶، مقاومت بازخورد بین کدام دو پایانه قرار دارد؟",
                   76, "collector to base")
        assert "کلکتور" in path and re.search("بیس|بِیس|base", path, re.I)
        assert "مقاومت" in path and re.search("نیست|نمی|نشده|ندارد|نکرده|نامشخص", path)
        zener = ask(session, row, "در صفحه ۴، در مدار شکل ۲٫۱۱۹، وقتی ورودی به ۲۰ ولت می‌رسد چه اتفاقی می‌افتد؟",
                    4, "Z2")
        assert re.search("Z[2۲]", zener, re.I) and re.search("روشن|هدایت|فعال|شکست", zener)
