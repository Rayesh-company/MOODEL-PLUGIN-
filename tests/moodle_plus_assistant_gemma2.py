"""Local-only Assistant regression. No changes to the pilot, model registry or defaults."""
import asyncio
import base64
import hashlib
import json
import os
import re
from pathlib import Path
import subprocess
import sys
import tempfile
import time
from types import SimpleNamespace
from unittest.mock import patch

PORT = 19434
MODEL = "gemma2:9b" if "--9b" in sys.argv else "gemma2:2b"
WEIGHTS = "197a32965d4b1105faf060417baa899e193fb73cd401f42ec9295234d5553d79"
FA94 = "--fa94" in sys.argv
SHA = "1c1f968f9b4918d27f51497dd769ea625a56f73d" if FA94 else "5e17de2c5e2b6c505ec6cd225ae3f7410b626ae1"
SOURCE = "file:126" if FA94 else "file:137"
FOLLOW = "تنظیم‌کنندهٔ زنری رو بیشتر توضیح بده"
REVIEW = "مهم‌ترین نکته‌های درس را برای مرور کوتاه خلاصه کن."
OUTLINE = "موضوعات اصلی جزوه را به ترتیب و با شمارهٔ صفحه فهرست کن."


def explains_threshold(follow):
    """The incident review needs the operating condition and its source, beyond a generic range."""
    return bool(re.search(r"VL\s*(?:=|(?:برابر|مساوی)\s+(?:با\s+)?)\s*VZ", follow["answer"])
                and re.search("حداقل|کمینه|کمترین", follow["answer"])
                and any("minimum load resistance" in c["quote"] and "VL = VZ" in c["quote"]
                        for c in follow["citations"])
                and all("amplifier" not in c["quote"].lower() for c in follow["citations"]))


def guard(event, args):
    if event == "socket.connect" and args[1][0] not in ("127.0.0.1", "::1"):
        raise PermissionError("Only the loopback interface is allowed")


def encoder(folder):
    os.environ.update(HF_HUB_OFFLINE="1", HF_HUB_DISABLE_TELEMETRY="1")
    with (folder / "model.safetensors").open("rb") as stream:
        if hashlib.file_digest(stream, "sha256").hexdigest() != WEIGHTS:
            raise ValueError("Unexpected local encoder weights")
    import torch
    from sentence_transformers import SentenceTransformer
    torch.set_num_threads(6)
    model = SentenceTransformer(str(folder), local_files_only=True, device="cpu",
                                model_kwargs={"dtype": torch.float32})
    for line in sys.stdin:
        prompt, values = json.loads(line)
        vectors = model.encode(values, prompt_name=prompt, normalize_embeddings=True,
                               batch_size=2, show_progress_bar=False)
        print(json.dumps(vectors.tolist()), flush=True)


class Embeddings:
    model_name = "EmbeddingGemma2"
    config = {"local": True}

    def __init__(self, process):
        self.process = process
        self.documents = {}
        self.queries = 0

    async def get_defaults(self):
        return SimpleNamespace(default_embedding_model=self.model_name)

    async def get_model(self, name):
        assert name == self.model_name
        return self

    def encode(self, prompt, values):
        self.process.stdin.write(json.dumps([prompt, values]) + "\n")
        self.process.stdin.flush()
        return json.loads(self.process.stdout.readline())

    async def aembed(self, values):
        if all(v in self.documents for v in values):
            return [self.documents[v] for v in values]
        self.queries += len(values)
        return self.encode("QuestionAnswering", values)


async def prepare(emb, pdf, cache):
    from api import moodle_assistant_api as assistant
    from open_notebook.utils import moodle_pdf
    started = time.monotonic()
    pages = (await moodle_pdf.extract(pdf))["pages"]
    assert len(pages) == (94 if FA94 else 100)
    texts = list(dict.fromkeys(p["text"] for p in assistant.pdf_chunks(SOURCE, pages)))
    import numpy as np
    signature = hashlib.sha256(json.dumps(texts).encode()).hexdigest()
    cache.mkdir(parents=True, exist_ok=True)
    path = cache / f"eg2-{signature}.npy"
    if path.exists():
        vectors = np.load(path, allow_pickle=False).tolist()
        emb.encode("QuestionAnswering", ["warmup"])
    else:
        vectors = emb.encode("Document", texts)
        np.save(path, np.asarray(vectors, dtype=np.float32))
    assert np.shape(vectors) == (len(texts), 768) and np.isfinite(vectors).all()
    emb.documents = dict(zip(texts, vectors, strict=True))
    print("documents", len(texts), "dimensions", len(vectors[0]),
          "seconds", round(time.monotonic()-started, 2), flush=True)
    return {p["number"]: " ".join(p["text"].split()) for p in pages}


def original():
    data = subprocess.check_output(["docker", "exec", "moodleplus-entry-web", "cat",
                                    f"/var/www/moodledata/filedir/{SHA[:2]}/{SHA[2:4]}/{SHA}"])
    if hashlib.sha1(data).hexdigest() != SHA:
        raise ValueError("Unexpected incident attachment")
    return data

class LocalChat:
    def __init__(self, client, api):
        self.client = client
        self.api = api
        self.previous_quotes = set()
        self.calls = self.prompt_tokens = self.output_tokens = 0

    async def provision(self, *args, **kwargs):
        return self


    def compact(self, context, review):
        api = self.api
        passages = context["passages"]
        options = {}
        if review:
            groups = context["review_groups"]
            targets = context.get("missing_review_groups", range(1, len(groups)+1))
            for group in targets:
                candidates = [(i, s) for i in groups[group-1]
                              for s in api.review_sentences(passages[str(i)])]
                if candidates:
                    options[str(group)] = max(candidates, key=api.review_sentence_quality)
        else:
            for n, texts in context.get("excerpt_options", {}).items():
                for text in texts:
                    if text in passages[n]:
                        options[str(len(options)+1)] = (int(n), text)
            if options and context.get("requested_pages"):
                # Give the small model complete clauses with the requested numeric conditions.
                def numbers(value):
                    return set(re.findall(r"(?<![\w.])\d+(?:\.\d+)?(?![\w.])", value.translate(api.TRANSLATE)))
                terms = numbers(context["question"]) - {str(n) for n in context["requested_pages"]}
                prose = [(i, s) for i, s in options.values()
                         if len(re.findall(r"[^\W\d_]{3,}", s)) >= 4]
                matches = [(i, s) for i, s in prose if terms & numbers(s)]
                if matches:
                    extra = [pair for pair in options.values() if pair[0] in context.get("figure_continuations", [])]
                    options = {str(k): pair for k, pair in enumerate(dict.fromkeys(matches + extra), 1)}
            if not options:
                for n, passage in list(passages.items())[:5]:
                    for text in list(api.review_sentences(passage))[:3]:
                        options[str(len(options)+1)] = (int(n), text)
        if context.get("history") and not review:
            fresh = {k: v for k, v in options.items() if v[1] not in self.previous_quotes}
            if fresh:
                options = fresh
        if not options:
            return None
        text = {"type": "string", "minLength": 15}
        attrs = ({key: text for key in options} if review else
                 {"sources": {"type": "array", "items": {"type": "string", "enum": list(options)},
                              "minItems": 1, "maxItems": 2}, "answer": text})
        spec = {"type": "object", "properties": attrs, "required": list(attrs), "additionalProperties": False}
        prompt = ("Translate each numbered excerpt to one short teaching sentence in Persian. "
                  "Keep each fact and condition. Preserve hyphenated technical terms verbatim in English. Return the same keys." if review else
                  "Select one or two source IDs. Answer in Persian using only these excerpts. "
                  "Preserve exact component identifiers, values and conditions. State the action directly. If a sentence continues on the next page, cite both IDs. Avoid generalizations.")
        excerpts = {key: pair[1] for key, pair in options.items()}
        if not review:
            excerpts = {key: {"page": context["pages"][str(options[key][0])], "text": text}
                        for key, text in excerpts.items()}
        prior = context.get("history", [])
        if prior and not review:
            prompt += ("\nThis is a follow-up. Explain one new condition in a complete sentence. "
                       "State the outcome explicitly and finish with a period. "
                       "Keep technical terms in English if unsure. Offset voltage = ولتاژ آفست. "
                       "Use new evidence, not the earlier summary. Earlier question: " + prior[-1]["question"])
        if review:
            prompt += ("\nTechnical glossary: common-collector = کلکتور مشترک, common-emitter = امیتر مشترک, "
                       "common-base = بیس مشترک, impedance = امپدانس. Keep original identifiers in parentheses.")
        content = json.dumps(excerpts, ensure_ascii=False) + "\n" + context["question"]
        content += "\nپاسخ را به فارسی روان و با جملهٔ کامل بنویس. نام قطعات و اعداد را دقیقاً حفظ کن. از متن فراتر نرو."
        def convert(raw):
            values = json.loads(raw)
            def citation(k):
                number, quote = options[k]
                return {"passage": number, "quote": quote}
            if review:
                return {"points": [{"explanation": values[k], "citation": citation(k)} for k in options]}
            return {"answer": values["answer"], "citations": [citation(k) for k in dict.fromkeys(values["sources"])]}
        return spec, [{"role": "user", "content": prompt+"\n"+content}], convert

    async def ainvoke(self, messages, max_tokens=1200):
        from langchain_core.messages import AIMessage
        context = json.loads(messages[-1].content)
        api = self.api
        if "review_points" in context:
            schema = api.ClaimChecks
        elif "requested_page_passages" in context:
            schema = api.QuestionCheck
        elif "review_groups" in context:
            schema = api.ReviewResponse
        else:
            schema = api.Response
        self.calls += 1
        if self.calls > 14:
            raise RuntimeError("Exceeded the local replay budget")
        spec = schema.model_json_schema()
        if "review_excerpts" in context or "followup_excerpts" in context:
            spec = "json"
        inputs = [{"role": "system" if m.type == "system" else "user", "content": m.content} for m in messages]
        convert = None
        if "--compact" in sys.argv and "passages" in context:
            reduced = self.compact(context, schema is api.ReviewResponse)
            if reduced:
                spec, inputs, convert = reduced
        if "--compact" in sys.argv and "review_points" in context:
            status = api.ClaimCheck.model_json_schema()["properties"]["status"]
            attrs = {str(p["group"]): status for p in context["review_points"]}
            spec = {"type": "object", "properties": attrs, "required": list(attrs), "additionalProperties": False}
            inputs[0]["content"] += "\nUse the supplied keyed schema. Return a separate status for every group ID."
            def convert(raw):
                return {"checks": [{"group": int(k), "status": v} for k, v in json.loads(raw).items()]}
        if "evidence_choices" in context:
            spec = ""
        response = await self.client.post("/api/chat", json={
            "model": MODEL, "stream": False, "format": spec, "messages": inputs,
            "options": {"temperature": 0, "seed": 42, "num_ctx": 8192,
                        "num_predict": min(1200, max_tokens)},
        })
        response.raise_for_status()
        data = response.json()
        prompt, output = data["prompt_eval_count"], data["eval_count"]
        self.prompt_tokens += prompt
        self.output_tokens += output
        print("local", self.calls, schema.__name__, prompt, output, data["done_reason"], flush=True)
        output_text = data["message"]["content"]
        if convert and data["done_reason"] == "stop":
            output_text = json.dumps(convert(output_text), ensure_ascii=False)
        if "--diagnostics" in sys.argv:
            print("model output", output_text, flush=True)
        return AIMessage(content=output_text,
                         response_metadata={"finish_reason": data["done_reason"]},
                         usage_metadata=dict(input_tokens=prompt, output_tokens=output,
                                             total_tokens=prompt+output))


async def replay(api, request, original_pages):
    import httpx
    async with httpx.AsyncClient(base_url=f"http://127.0.0.1:{PORT}", trust_env=False,
                                 timeout=58, follow_redirects=False) as client:
        tags = (await client.get("/api/tags")).json()["models"]
        digest = next(t["digest"] for t in tags if t["name"] == MODEL)
        print(MODEL, digest, flush=True)
        chat = LocalChat(client, api)

        async def turn(question, history=()):
            started = time.monotonic()
            result = await api.ask(request(question, history))
            refs = result["citations"]
            assert all(c["key"] == "file:137" and c["quote"] in original_pages[c["page"]]
                       and c.get("lineBoxes") for c in refs)
            answer = result["answer"]
            print(question, round(time.monotonic()-started, 2), result.get("notice"),
                  [c["page"] for c in refs], answer[:800] if question != OUTLINE else "", flush=True)
            print("evidence", [c["quote"] for c in refs] if question != OUTLINE else len(refs), flush=True)
            return dict(question=question, answer=answer,
                        citations=[dict(c, revision=SHA) for c in refs])

        with patch.object(api, "provision_langchain_model", chat.provision):
            outline = await turn(OUTLINE)
            assert len(outline["citations"]) == 31 and not chat.calls
            review = await turn(REVIEW)
            chat.previous_quotes = {c["quote"] for c in review["citations"]}
            follow = await turn(FOLLOW, [review])
            figure = await turn("در صفحه ۴، در مدار شکل ۲٫۱۱۹، وقتی ورودی به ۲۰ ولت می‌رسد چه اتفاقی می‌افتد؟")
            def persian(answer):
                return len(re.findall(r"[\u0621-\u06cc]", answer)) >= 15 and not re.search(
                    r"[\u0400-\u04ff\u0900-\u097f\u3400-\u9fff]", answer)

            points = re.findall(r"^\d+\. (.+)$", review["answer"], re.M)
            terms = {
                "common-collector": r"common-collector|کلکتور مشترک",
                "common-base": r"common-base|بیس مشترک|پایه مشترک",
                "common-emitter": r"common-emitter|امیتر مشترک",
            }
            checks = {
                "terms": bool(points) and all(re.search(pattern, point, re.I) for point, ref in zip(points, review["citations"])
                             for term, pattern in terms.items() if term in ref["quote"].lower()),
                "new_detail": bool(points and follow["answer"] and
                                   all(api.words(follow["answer"]) - api.words(point) for point in points)
                                   and any(c["quote"] not in chat.previous_quotes for c in follow["citations"])),
                "review": len(review["citations"]) == len(points) == 5 and all(map(persian, points))
                          and not any("خراب" in point and "off" in ref["quote"]
                                      for point, ref in zip(points, review["citations"])),
                "followup": bool(persian(follow["answer"]) and follow["answer"].endswith(".")
                                 and "خازن" not in follow["answer"]
                                 and re.search("زی?نر", follow["answer"]) and
                                 re.search("ولتاژ|جریان|بار", follow["answer"]) and
                                 any("Zener" in c["quote"] or "load resistance" in c["quote"]
                                     for c in follow["citations"])),
                "figure": bool(persian(figure["answer"]) and re.search("Z[2۲]", figure["answer"], re.I) and
                               re.search("روشن|هدایت|فعال|شکست", figure["answer"]) and
                               (not re.search("Z[1۱]", figure["answer"], re.I) or
                                any(c["page"] == 5 and "conduction" in c["quote"] for c in figure["citations"])) and
                               any(c["page"] == 4 and "Z2" in c["quote"] and "turn on" in c["quote"]
                                   and "20 V" in c["quote"] for c in figure["citations"])),
            }
            if MODEL == "gemma2:9b" and "--compact" not in sys.argv:
                checks["threshold"] = explains_threshold(follow)
            print("local checks", checks, "chat calls", chat.calls,
                  "tokens", chat.prompt_tokens, chat.output_tokens, flush=True)
            if not all(checks.values()):
                raise SystemExit(1)


async def serve(api, original_pages, notebook, cache):
    """Serve the isolated Moodle fixture through its usual authenticated routers."""
    import httpx
    import uvicorn
    from fastapi import FastAPI, HTTPException
    from api.auth import PasswordAuthMiddleware
    from api.moodle_pdf_api import router as pdf_router

    book = api.Scope(notebook=notebook)
    if not os.environ.get("OPEN_NOTEBOOK_PASSWORD"):
        raise RuntimeError("The test API requires the pilot API password")
    app = FastAPI(docs_url=None, redoc_url=None, openapi_url=None)
    app.include_router(api.router, prefix="/api")
    app.include_router(pdf_router, prefix="/api")
    app.add_middleware(PasswordAuthMiddleware)
    server = uvicorn.Server(uvicorn.Config(app, host="127.0.0.1", port=19436))
    lock = asyncio.Lock()
    original_answer = api.generate_answer
    async with httpx.AsyncClient(base_url=f"http://127.0.0.1:{PORT}", trust_env=False,
                                 timeout=100, follow_redirects=False) as client:
        warm = await client.post("/api/generate", json={
            "model": MODEL, "stream": False, "options": {"num_ctx": 8192},
        })
        warm.raise_for_status()
        chat = LocalChat(client, api)

        async def generate(req, usage):
            if (req.notebook != book.notebook or len(req.documents) != 1
                    or req.documents[0].revision != SHA or req.documents[0].kind not in ("pdf", "prepared_pdf")):
                raise HTTPException(403)
            async with lock:
                chat.previous_quotes = {ref.quote for turn in req.history for ref in turn.citations}
                reply = await original_answer(req, usage)
                refs = reply["citations"]
                assert all(c["key"] == req.documents[0].key and c.get("lineBoxes")
                           and c["quote"] in original_pages[c["page"]] for c in refs)
                print("history", len(req.history), "pages", [c["page"] for c in refs], flush=True)
                return reply

        with patch.object(api, "generate_answer", generate), patch.object(api, "provision_langchain_model",
                                                                           chat.provision):
            await api.catalog(book)
            stop = cache / f"stop-{os.getpid()}"
            print("Create this file to end the test server early", stop, flush=True)

            async def monitor():
                for _ in range(900):
                    if stop.exists():
                        break
                    await asyncio.sleep(1)
                server.should_exit = True

            timer = asyncio.create_task(monitor())
            try:
                await server.serve()
            finally:
                timer.cancel()
        print("local totals", chat.calls, chat.prompt_tokens, chat.output_tokens)


async def run():
    if FA94 and "--serve" not in sys.argv:
        raise SystemExit("Use --fa94 with --serve for the Moodle learner replay")
    build, python, model_dir, cache = map(lambda x: Path(x).resolve(), sys.argv[1:5])
    script = Path(__file__).resolve()
    pdf = original()
    os.chdir(build)
    sys.path.insert(0, str(build))
    from api import moodle_assistant_api as assistant
    from api import moodle_assistant_retrieval as retrieval
    from open_notebook.utils import moodle_pdf

    with tempfile.TemporaryDirectory() as work, subprocess.Popen(
            [python, "-B", script, "--encode", model_dir], stdin=subprocess.PIPE,
            stdout=subprocess.PIPE, text=True, encoding="utf-8") as process:
        try:
            moodle_pdf.PAGE_CACHE = Path(work) / "pages.sqlite"
            retrieval.VECTOR_STORE = Path(work) / "vectors.sqlite"
            emb = Embeddings(process)
            original_pages = await prepare(emb, pdf, cache)
            doc = dict(key=SOURCE, kind="pdf", revision=SHA, data=base64.b64encode(pdf).decode())
            def request(question, history=()):
                return assistant.Request(notebook="notebook:benchmark", documents=[doc],
                                         history=list(history), question=question)
            with patch.object(retrieval, "model_manager", emb):
                evidence = await assistant.passages(request("What is a convolutional neural network (CNN)?" if FA94 else FOLLOW))
                pages = [p["page"] for p in evidence.parts]
                print("standalone retrieval", pages, "queries", emb.queries, flush=True)
                assert emb.queries == 1 and len(retrieval._vectors) == len(emb.documents)
                if FA94:
                    assert 59 in pages[:5] or 66 in pages[:5]
                else:
                    assert 1 in pages[:5] and 4 in pages[:5]
                if "--serve" in sys.argv:
                    await serve(assistant, original_pages, sys.argv[sys.argv.index("--serve")+1], cache)
                elif "--prepare" not in sys.argv:
                    await replay(assistant, request, original_pages)
        finally:
            process.stdin.close()


if __name__ == "__main__":
    if not __debug__:
        raise SystemExit("Run without -O so validation is enabled")
    sys.addaudithook(guard)
    if sys.argv[1] == "--encode":
        encoder(Path(sys.argv[2]))
    else:
        asyncio.run(run())
