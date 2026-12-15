"""Local FA94 replay. Run with the exported build, original PDF and warm-fa directory."""

import asyncio
import base64
import csv
import hashlib
import json
import math
import os
import subprocess
import sys
import time
import unicodedata
from datetime import datetime, timezone
from contextlib import asynccontextmanager
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import AsyncMock, patch

from fastapi import FastAPI
from httpx import ASGITransport, AsyncClient
from langchain_core.messages import AIMessage
from surrealdb import AsyncSurreal

build, pdf, benchmark = [Path(arg).resolve() for arg in sys.argv[1:]]
bridge = Path(__file__).resolve().with_name("moodle_plus_pdf_bridge.mjs")
os.chdir(build)
sys.path.insert(0, str(build))

from api import moodle_assistant_api as assistant, moodle_assistant_retrieval as retrieval
from api import moodle_pdf_api, moodle_quiz_api
from open_notebook.database import repository
from open_notebook.domain.notebook import Source
from open_notebook.domain.transformation import Transformation
from open_notebook.exceptions import IncompleteGenerationError
from open_notebook.graphs import moodle_evidence as evidence, moodle_study, source, transformation
from open_notebook.utils import moodle_pdf

BOOK = "notebook:book"
KEY = "source:lesson"
ANSWER = "مانند انسان عمل کردن"
BUBBLE = "کدام انسان است؟"
QUOTE = "مانند انسان عمل کردن( تستتورينگ"


def frozen(name):
    return json.loads((benchmark / "evidence" / f"{name}.json").read_text(encoding="utf-8"))


def ms(start):
    return round((time.perf_counter() - start) * 1000, 2)


def embedding_workload(parts):
    unique = {p["text"] for p in parts}
    batch = min(32, retrieval.EMBEDDING_BATCH_SIZE)
    return {"unique_passages": len(unique), "characters": sum(map(len, unique)), "batch_size": batch,
            "cold_passage_batches_if_enabled": math.ceil(len(unique) / batch)}


def heading_scores(pages):
    path = benchmark.parent / "MOODEL-PLUGIN-/.scratch/moodle-plus-architecture/research/fa94-heading-references.csv"

    def normalized(text):
        return " ".join(unicodedata.normalize("NFC", text).translate(str.maketrans("يك", "یک")).split())

    def distance(expected, actual):
        row = list(range(len(actual) + 1))
        for i, a in enumerate(expected, 1):
            previous, row = row, [i]
            for j, b in enumerate(actual, 1):
                row.append(min(row[-1] + 1, previous[j] + 1, previous[j-1] + (a != b)))
        return row[-1]

    rows = []
    with path.open(encoding="utf-8-sig") as file:
        for row in csv.DictReader(file):
            number, target = int(row["page"]), row["printed_heading"]
            actual = pages[number - 1]["text"].splitlines()[0]
            rows.append((number, distance(target, actual), distance(normalized(target), normalized(actual))))
    return {"selected": len(rows), "raw_edits": sum(r[1] for r in rows), "normalized_edits": sum(r[2] for r in rows),
            "exact_normalized": sum(r[2] == 0 for r in rows), "mismatched": [r[0] for r in rows if r[2]]}


@asynccontextmanager
async def local_course():
    db = AsyncSurreal("mem://")
    await db.use("local", "pdf")

    @asynccontextmanager
    async def connection():
        yield db

    try:
        migration = (build / "open_notebook/database/migrations/1.surrealql").read_text(encoding="utf-8")
        for result in (await db.query_raw(migration.split("DEFINE TABLE IF NOT EXISTS source_embedding")[0]))["result"]:
            assert result["status"] == "OK", result
        await db.query("CREATE notebook:book SET archived = false")
        await db.query("CREATE source:lesson SET title = 'درس.pdf'")
        await db.query("RELATE source:lesson->reference->notebook:book")
        app = FastAPI()
        for router in (moodle_pdf_api.router, assistant.router, moodle_quiz_api.router):
            app.include_router(router, prefix="/api")
        defaults = SimpleNamespace(default_embedding_model=None, default_speech_to_text_model=None)
        with (patch.object(repository, "db_connection", connection),
              patch.object(source.ModelManager, "get_defaults", return_value=defaults),
              patch.object(source, "UPLOADS_FOLDER", str(pdf.parent)),
              patch.object(source.ContentSettings, "get_instance", return_value=source.ContentSettings.model_construct(
                  default_content_processing_engine_doc="simple"))):
            async with AsyncClient(transport=ASGITransport(app=app), base_url="http://local/api/moodle-internal/") as api:
                yield api, db
    finally:
        await db.close()


async def direct_upload():
    state = {"source_id": KEY, "content_state": {"file_path": str(pdf), "delete_source": False}, "embed": False}
    processed = await source.content_process(state)
    await source.save_source({**state, **processed})
    return await Source.get(KEY)


async def teacher(doc, managed, formatted):
    selected = managed["selected"]["input"]
    assert managed["full"]["input"] == "File: درس.pdf\n\n" + formatted
    literal = managed["literal"]["input"]
    parts = evidence.segments(literal)
    assert {part.location for part in parts} == {"درس.pdf · Page 6 (partial text)"}
    assert "Page 39:" in parts[0].text
    evidence.check_locations(literal, "صفحهٔ ۶")
    for forged in ("Page 39", "00:00:01.000–00:00:02.000"):
        try:
            evidence.check_locations(literal, forged)
        except IncompleteGenerationError:
            continue
        raise AssertionError(forged)
    profile = Transformation(id=moodle_study.CARDS, name="Cards", title="Cards", description="",
                             prompt="Make study cards", apply_default=False)
    results = {}
    for route, data, text in (("managed", {"input_text": selected}, selected),
                              ("direct", {"source": doc}, formatted)):
        number = next(i for i, p in enumerate(evidence.segments(text), 1) if QUOTE in p.text)
        model = AsyncMock()
        model.ainvoke.return_value = AIMessage(content=json.dumps({"title": "هوش مصنوعی", "cards": [{
            "question": "آزمون تورینگ با کدام رویکرد مرتبط است؟", "answer": ANSWER,
            "explanation": "این رویکرد به رفتار انسان مربوط است.", "quote": QUOTE, "segment": number}]}))
        with (patch.object(transformation, "provision_langchain_model", return_value=model),
              patch.object(Source, "add_insight", new_callable=AsyncMock) as save):
            result = await transformation.graph.ainvoke({**data, "transformation": profile, "default_instructions": ""})
            supplied = model.ainvoke.await_args.args[0][1].content
            assert QUOTE in supplied and BUBBLE not in supplied
            assert "Page 6 (partial text) · " + QUOTE in result["output"]
            if route == "direct":
                save.assert_awaited_once()
            results[route] = result["output"].splitlines()[-1]
    return results


async def student(api, document, question, previous):
    request = {"notebook": BOOK, "documents": [document], "question": question, "history": [previous]}
    model = AsyncMock()
    model.ainvoke.return_value = AIMessage(content=json.dumps({
        "answer": ANSWER, "citations": [{"passage": 1, "quote": QUOTE}]}))
    start = time.perf_counter()
    with patch.object(assistant, "provision_langchain_model", return_value=model):
        response = await api.post("assistant/ask", json=request)
    elapsed = ms(start)
    payload = json.loads(model.ainvoke.await_args.args[0][1].content)
    assert payload["pages"]["1"] == 6, payload["pages"]
    assert 1 in payload["partial_passages"] and QUOTE in payload["passages"]["1"]
    assert BUBBLE not in "".join(payload["passages"].values())
    response.raise_for_status()
    ref = response.json()["citations"][0]
    assert ref["page"] == 6 and ref["partial"] and ref["key"] == document["key"] and ref["quote"] == QUOTE
    assert [row[0] for row in ref["lineBoxes"]] == [2, 3]
    invalid = {**document, "revision": "0" * len(document["revision"])}
    assert (await api.post("assistant/ask", json={**request, "documents": [invalid]})).status_code == 409
    return {"local_ms_with_response_fixture": elapsed, "ranked_pages": list(payload["pages"].values()),
            "top_passage": payload["passages"]["1"], "citation": ref}


async def student_review(api, document):
    model = AsyncMock()
    observed = {}

    def scripted_review(payload, **kwargs):
        context = json.loads(payload[1].content)
        if "review_points" in context:
            return AIMessage(content=json.dumps({"checks": [
                {"group": point["group"], "status": "supported"} for point in context["review_points"]
            ]}))
        pages = context["pages"]
        bands = [(3, 10), (16, 30), (33, 46), (47, 55), (63, 92)]
        groups = context["review_groups"]
        assert len(groups) == len(bands)
        assert len(context["passages"]) <= 16
        assert sum(len(text) for text in context["passages"].values()) <= 14000
        points = []
        for ids, (first, last) in zip(groups, bands, strict=True):
            passage = next((pid for pid in ids if first <= pages[str(pid)] <= last), None)
            assert passage is not None, (first, last, [pages[str(pid)] for pid in ids])
            page = pages[str(passage)]
            quote = " ".join(context["passages"][str(passage)].split()[:5])
            points.append({"explanation": f"صفحه {page} مفهوم مشخصی از این بخش را توضیح می‌دهد.",
                           "citation": {"passage": passage, "quote": quote}})
        observed["selected_pages"] = list(pages.values())
        return AIMessage(content=json.dumps({"points": points}))

    model.ainvoke.side_effect = scripted_review
    with (patch.object(assistant, "provision_langchain_model", return_value=model),
          patch.object(retrieval, "semantic_scores",
                       side_effect=AssertionError("Review invoked embeddings")) as embedding):
        response = await api.post("assistant/ask", json={"notebook": BOOK, "documents": [document],
                                  "question": "یک خلاصه از کل جزوه بده"})
    embedding.assert_not_awaited()
    result = response.raise_for_status().json()
    citations = result["citations"]
    assert len(citations) == 5 and len(result["usage"]) == 2
    assert all(citation["key"] == document["key"] and citation.get("lineBoxes") for citation in citations)
    assert "پوشش داده نشد" not in result["answer"]
    return {**observed, "cited_pages": [citation["page"] for citation in citations]}


async def replay():
    timestamp = datetime.now(timezone.utc).isoformat()
    raw = pdf.read_bytes()
    digest = hashlib.sha256(raw).hexdigest()
    assert digest == "0a1ae055ba3f40d682a76234b2789d125fdccb8592c35ceca6ee9eb3f4e31f42"
    original = frozen("T04")["output"]["pages"]
    followup = frozen("B01")
    question = followup["input"]["question"]
    previous = {k: followup["output"]["turns"][0][k] for k in ("question", "answer")}
    async with local_course() as (api, db):
        start = time.perf_counter()
        response = await api.post("pdf/prepare", content=raw)
        response.raise_for_status()
        manifest = response.json()
        managed_ms = ms(start)
        pages = manifest["pages"]
        assert len(pages) == len(original) == 94
        changed = [p["number"] for p, old in zip(pages, original) if p["text"] != old["text"]]
        assert heading_scores(original)["exact_normalized"] == 13
        assert heading_scores(pages)["exact_normalized"] == 24
        for p, old in zip(pages, original):
            assert (p["status"], p["number"]) == (old["status"], old["number"])
            # Reverse every recorded edit. No other changes to the captured text are allowed.
            raw_units = bytearray(p["text"].replace("\n", "\r\n").encode("utf-16-le"))
            for offset, before, after in p.get("orderEdits", []):
                assert raw_units[offset*2:(offset+len(after))*2] == after.encode("utf-16-le"), p["number"]
                raw_units[offset*2:(offset+len(after))*2] = before.encode("utf-16-le")
            for offset, score, *_ in reversed(p.get("symbolChecks", [])):
                assert score >= 98000 and raw_units[offset*2:offset*2+4].decode("utf-16-le") == "𝜏"
                del raw_units[offset*2:offset*2+4]
            assert raw_units.decode("utf-16-le").replace("\r\n", "\n") == old["text"], p["number"]
        assert [(p["number"], p["recovered"], p["text"].count("𝜏")) for p in pages if p.get("recovered")] == [
            (42, 9, 12), (43, 3, 6)]
        start = time.perf_counter()
        doc = await direct_upload()
        direct_ms = ms(start)
        index = doc.asset.moodle_pdf
        assert index["sha256"] == digest
        direct = moodle_pdf.source_pages(doc.full_text, index)
        assert direct == pages
        assert index["page_count"] == 94
        assert moodle_pdf.source_pages(doc.full_text, {**index, "pages": json.loads(index["pages"])}) == pages
        for tampered in ({**index, "page_count": 93}, {**index, "pages": index["pages"].replace("readable", "blank", 1)}):
            try:
                moodle_pdf.source_pages(doc.full_text, tampered)
            except ValueError:
                pass
            else:
                raise AssertionError("Tampered compact PDF index was accepted")
        assert all(page.get("lineBoxes") for page in pages)
        catalog = (await api.post("assistant/catalog", json={"notebook": BOOK})).json()["sources"]
        assert len(catalog) == 1 and set(catalog[0]) == {"key", "title", "revision"}
        formatted = moodle_pdf.source_input(doc)
        quiz = await api.get(f"quiz/source/{KEY}", params={"notebook": BOOK})
        quiz.raise_for_status()
        assert quiz.json()["full_text"] == formatted and quiz.json()["pdfRevision"] == index["revision"]
        managed = json.loads(subprocess.check_output(["node", str(bridge), str(pdf)], input=json.dumps(manifest).encode()))
        teacher_refs = await teacher(doc, managed, formatted)
        old_parts = [part for page in original if page["status"] == "readable"
                     for part in assistant.chunks("file:2", page["text"], page["number"])]
        parts = list(assistant.pdf_chunks("file:2", pages))
        assert len(old_parts) == 62 and all(p["page"] != 6 for p in old_parts)
        assert len(set(p["page"] for p in parts)) == 94
        assert [p["page"] for p in parts if QUOTE in p["text"]] == [6]
        # A plain historical source has no grounds for page-number citations.
        assert next(assistant.chunks(KEY, doc.full_text))["page"] == 0
        assert moodle_pdf.source_pages(doc.full_text, None) is None
        try:
            assistant.verify(json.dumps({"answer": BUBBLE, "citations": [{"passage": 1, "quote": BUBBLE}]}),
                             [next(p for p in parts if p["page"] == 6)])
        except ValueError:
            pass
        else:
            raise AssertionError("An image-only quote passed native verification")
        documents = {"managed": {"key": "file:2", "revision": hashlib.sha1(raw).hexdigest(),
                                  "kind": "pdf", "data": base64.b64encode(raw).decode()},
                     "direct": {"key": KEY, "revision": catalog[0]["revision"], "kind": "source"}}
        results = {name: await student(api, document, question, previous) for name, document in documents.items()}
        reviews = {name: await student_review(api, document) for name, document in documents.items()}
        assert reviews["managed"] == reviews["direct"]
        probes = {}
        for query, target in [(previous["question"], 4), ("آلن تورینگ در ۱۹۵۰ چه کرد؟", 12),
                              ("روابط ریاضی با تابع فعالساز", 28), ("خطای MSE شبکه خودمان در صفحه ۳۹", 39),
                              ("گرادیان کاهشی و نرخ یادگیری", 43), ("عملگر کانولوشن چند مولفه دارد؟", 73),
                              ("آزمون تورینگ چیست؟", 6)]:
            ranked = await retrieval.rank_passages(BOOK, query, "", parts)
            probes[query] = [p["page"] for p in ranked[:5]]
            assert probes[query][0] == target, probes
        await db.query("UPDATE source:lesson SET full_text = 'changed'")
        assert (await api.post("assistant/catalog", json={"notebook": BOOK})).json()["sources"] == []
        assert (await api.get(f"quiz/source/{KEY}", params={"notebook": BOOK})).status_code == 409
        await db.query("UPDATE source:lesson SET full_text = 'legacy', asset = NONE")
        previous_catalog = (await api.post("assistant/catalog", json={"notebook": BOOK})).json()["sources"]
        assert previous_catalog[0]["revision"] == hashlib.sha256(b"legacy").hexdigest()
        await db.query("DELETE reference")
        assert (await api.post("assistant/catalog", json={"notebook": BOOK})).json()["sources"] == []
        assert (await api.get(f"quiz/source/{KEY}", params={"notebook": BOOK})).status_code == 404
        return {
            "scope": "Local FastAPI, PDFium, content-core simple, SurrealDB memory, Node formatter and lexical ranking. "
                     "Chat and flashcard model replies are fixed test inputs. Moodle transport is simulated.",
            "started_utc": timestamp, "sha256": digest, "input_bytes": len(raw), "question": question,
            "previous_question": previous["question"], "other_lexical_probes_top5": probes,
            "managed_prepare_ms": managed_ms, "direct_extract_store_reload_ms": direct_ms,
            "profile": manifest["profile"], "direct_index_bytes": len(json.dumps(index, ensure_ascii=False).encode()),
            "managed_embedding_workload_before": embedding_workload(old_parts),
            "managed_embedding_workload_after": embedding_workload(parts),
            "old_readable_pages": len({p["page"] for p in old_parts}), "old_passages": len(old_parts),
            "new_pages_with_text": len({p["page"] for p in parts}), "new_passages": len(parts),
            "partial_pages": sum(p["status"] == "unprocessed" for p in pages),
            "characters": sum(len(p["text"]) for p in pages), "changed_pages": changed,
            "all_changes_reversible": True, "order_edits": sum(len(p.get("orderEdits", [])) for p in pages),
            "headings_before": heading_scores(original), "headings_after": heading_scores(pages),
            "box_format": "1-based line followed by left, bottom, right, top in tenths of a PDF point",
            "pages_with_line_boxes": sum(bool(p.get("lineBoxes")) for p in pages),
            "symbol_checks": {p["number"]: p["symbolChecks"] for p in pages if p.get("symbolChecks")},
            "recovered_symbols": {p["number"]: p["recovered"] for p in pages if p.get("recovered")},
            "both_routes_identical_input": True, "direct_quiz_input_checked": True, "teacher_card_refs": teacher_refs,
            "student": results, "student_reviews": reviews, "stale_revisions_rejected": True,
            "forged_locations_rejected": True,
            "bubble_quote_rejected": True, "withdrawn_source_denied": True, "legacy_revision_preserved": True,
            "provider_calls": 0, "model_answer_accuracy": None,
            "page_hashes": [hashlib.sha256(json.dumps(p, sort_keys=True).encode()).hexdigest() for p in pages],
            "source_hashes": {path.name: hashlib.sha256(path.read_bytes()).hexdigest() for path in [
                Path(moodle_pdf.__file__), moodle_pdf.WORKER_PATH, Path(assistant.__file__), Path(retrieval.__file__),
                Path(evidence.__file__), bridge.parent.parent / "gateway/moodle-transformations.mjs", bridge, Path(__file__)]},
        }


if __name__ == "__main__":
    print(json.dumps(asyncio.run(replay()), ensure_ascii=False, indent=2))
