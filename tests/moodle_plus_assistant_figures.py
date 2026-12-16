"""Replay the original electronics PDF against the local pilot using its ingestion report."""
import argparse
import hashlib
import json
import math
import os
from pathlib import Path
import re
import sys
import time

import requests


def turn(session, row, question, history=(), *, check_usage=False):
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
    if check_usage:
        assert reply["usage"] == [], "Outline unexpectedly used a model"
    print(question, round(time.monotonic() - started, 2), reply.get("notice"), len(reply["citations"]),
          [u.get("output") for u in reply.get("usage", []) if u["kind"] == "chat"], answer, flush=True)
    assert answer and not reply.get("notice"), "Excerpt-only fallback"
    return {"question": question, "answer": answer, "citations": [
        {**c, "revision": row["revision"]} for c in reply["citations"]]}


def replay_outline(session, row):
    outline = turn(session, row, "موضوعات اصلی جزوه را به ترتیب و با شمارهٔ صفحه فهرست کن.",
                   check_usage=True)
    assert len(outline["citations"]) == 31
    assert all(c["quote"] in outline["answer"] for c in outline["citations"])
    assert all(c.get("lineBoxes") and c["key"] == row["source"] for c in outline["citations"])
    assert "4.11 PNP TRANSISTORS" in outline["answer"]


def embedding_snapshot(session, row):
    source = row["source"]
    assert re.fullmatch(r"source:[a-zA-Z0-9_-]+", source)
    query = f"""SELECT asset.moodle_pdf.profile AS profile, asset.moodle_pdf.revision AS revision FROM {source};
        SELECT id, content, embedding, `order` AS ordinal FROM source_embedding WHERE source = {source};
    """
    response = session.post("http://127.0.0.1:8000/sql", data=query,
                            auth=(os.environ["SURREAL_USER"], os.environ["SURREAL_PASSWORD"]),
                            headers={"surreal-ns": os.environ["SURREAL_NAMESPACE"],
                                     "surreal-db": os.environ["SURREAL_DATABASE"],
                                     "Content-Type": "text/plain", "Accept": "application/json"},
                            timeout=12, allow_redirects=False)
    response.raise_for_status()
    statements = response.json()
    assert all(statement["status"] == "OK" for statement in statements)
    sources, vectors = (statement["result"] for statement in statements)
    assert len(sources) == 1 and sources[0]["revision"] == row["revision"]
    assert len(vectors) == len({v["ordinal"] for v in vectors}) == row["embedded_chunks"]
    dimensions = {len(v["embedding"]) for v in vectors}
    assert len(dimensions) == 1 and min(dimensions) > 0
    for vector in vectors:
        embedding = vector["embedding"]
        assert vector["content"].strip() and all(map(math.isfinite, embedding)) and any(embedding)
    ordered = sorted(vectors, key=lambda v: v["ordinal"])
    signature = hashlib.sha256(json.dumps(ordered, sort_keys=True).encode()).hexdigest()
    return sources[0]["profile"], len(vectors), dimensions.pop(), signature


def replay_conversation(session, row):
    replay_outline(session, row)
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
    parser = argparse.ArgumentParser(description=__doc__, allow_abbrev=False)
    parser.add_argument("report", type=Path)
    modes = parser.add_mutually_exclusive_group()
    modes.add_argument("--audit-embeddings", action="store_true", help="Replay the outline and verify saved vectors")
    modes.add_argument("--conversation", action="store_true", help="Replay the hosted review and follow-up")
    args = parser.parse_args()
    row = json.loads(args.report.read_text(encoding="utf-8-sig"))
    assert row["sha1"] == "5e17de2c5e2b6c505ec6cd225ae3f7410b626ae1"
    with requests.Session() as session:
        session.trust_env = False
        if args.audit_embeddings:
            before = embedding_snapshot(session, row)
            replay_outline(session, row)
            assert embedding_snapshot(session, row) == before
            profile, vectors, dimensions, _ = before
            print(f"Preserved {vectors} embeddings with {dimensions} dimensions on {profile}.")
            sys.exit(0)
        if args.conversation:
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
