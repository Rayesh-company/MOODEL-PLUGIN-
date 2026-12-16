"""Rank only the current, authorized passages for the student Assistant."""

import asyncio
import hashlib
import json
import math
import re
import sqlite3
import time
import unicodedata
from contextlib import closing
from pathlib import Path
from collections import Counter, OrderedDict

import numpy as np
from loguru import logger

from open_notebook.ai.models import model_manager
from open_notebook.config import DATA_FOLDER
from open_notebook.utils.embedding import EMBEDDING_BATCH_SIZE

MAX_CANDIDATES = 1024
MAX_RESULTS = 16
CONTEXT_CHARS = 14000
CACHE_SIZE = 4096
EMBEDDING_TIMEOUT = 24
VECTOR_TTL = 7 * 86400
DISK_VECTOR_LIMIT = 8192
VECTOR_STORE = Path(DATA_FOLDER) / "sqlite-db" / "assistant-vectors.sqlite3"
TRANSLATE = str.maketrans("يىك۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩\u200c\u200d", "ییک01234567890123456789  ")
TOKENS = re.compile(r"[^\W_]+", re.UNICODE)
ARABIC_WORD = re.compile(r"[\u0620-\u064a\u066e-\u06d3]{4,}")
STOP_WORDS = set(("از به در با برای که این آن و یا را یک ها است بود شد می چه چگونه چطور آیا "
                  "چیست کدام همین دارد شود مورد the a an of in to for and or is what how which").split())

# Both caches hold passage vectors only. Query embeddings are request-local.
_vectors: OrderedDict[tuple[str, bytes], np.ndarray] = OrderedDict()


def tokens(value):
    normalized = unicodedata.normalize("NFKC", value).translate(TRANSLATE).casefold()
    return TOKENS.findall("".join(c for c in normalized if unicodedata.category(c) != "Mn"))


def words(value):
    return set(tokens(value)) - STOP_WORDS


def phrases(value):
    terms = tokens(value)
    return {group for group in zip(terms, terms[1:], terms[2:]) if len(set(group) - STOP_WORDS) >= 2}


def lexical_scores(query, previous, passage_words):
    weighted_terms = dict.fromkeys(words(previous), 0.25)
    weighted_terms.update(dict.fromkeys(words(query), 1.0))
    counts = Counter(term for terms in passage_words for term in terms)
    query_tokens = tokens(query)
    for left, right in zip(query_tokens, query_tokens[1:]):
        if (min(len(left), len(right)) >= 3 and left + right in counts
                and left in weighted_terms and right in weighted_terms and ARABIC_WORD.fullmatch(left + right)):
            weighted_terms[left + right] = 1.0
    weights = {term: weight * math.log1p(len(passage_words) / (1 + counts[term]))
               for term, weight in weighted_terms.items()}
    # PDF text layers sometimes join two words (e.g. تستتورينگ). Match a
    # substantial word at either edge without editing the quoted evidence.
    wanted = {term for term in weights if ARABIC_WORD.fullmatch(term)}
    joined = {}
    if wanted:
        for token in counts:
            if token not in wanted and len(token) > 4 and ARABIC_WORD.fullmatch(token):
                edges = {edge for n in range(1, min(6, len(token) - 4) + 1)
                         for edge in (token[n:], token[:-n])}
                if hits := edges & wanted:
                    joined[token] = hits
    average = max(1, sum(map(len, passage_words)) / len(passage_words))
    scores = []
    for terms in passage_words:
        exact = terms & weights.keys()
        weak = set().union(*(joined[t] for t in terms if t in joined)) - exact
        score = sum(weights[t] for t in sorted(exact)) + .65 * sum(weights[t] for t in sorted(weak))
        # A long paragraph has more chances to contain incidental query terms.
        scores.append(score / (.65 + .35 * len(terms) / average))
    return scores


def shortlist(lexical):
    """For very large selections keep exact matches plus coverage across the material."""
    if len(lexical) <= MAX_CANDIDATES:
        return list(range(len(lexical)))
    strongest = sorted(range(len(lexical)), key=lexical.__getitem__, reverse=True)
    candidates = {i for i in strongest[:MAX_CANDIDATES // 2] if lexical[i] > 0}
    remaining = [i for i in range(len(lexical)) if i not in candidates]
    slots = MAX_CANDIDATES - len(candidates)
    candidates.update(remaining[j * (len(remaining) - 1) // (slots - 1)] for j in range(slots))
    return sorted(candidates)


async def embed(model, values, usage=None):
    if usage is not None:
        # Esperanto returns vectors without provider usage for this API.
        usage.append({"kind": "embedding", "input": None, "output": None})
    raw = np.asarray(await model.aembed(values), dtype=np.float32)
    if raw.ndim != 2 or raw.shape[0] != len(values) or not np.isfinite(raw).all():
        raise ValueError("Invalid embedding output")
    lengths = np.linalg.norm(raw, axis=1, keepdims=True)
    if np.any(lengths == 0) or not np.isfinite(lengths).all():
        raise ValueError("Invalid embedding norm")
    return raw / lengths


def vector_store(namespace, digests=(), additions=None):
    """Reuse vectors across processes without storing the question or extracted text."""
    try:
        VECTOR_STORE.parent.mkdir(parents=True, exist_ok=True)
        with closing(sqlite3.connect(VECTOR_STORE, timeout=1)) as db, db:
            db.execute("CREATE TABLE IF NOT EXISTS vector (namespace TEXT, digest BLOB, "
                       "embedding BLOB NOT NULL, created INTEGER NOT NULL, PRIMARY KEY(namespace, digest))")
            now = int(time.time())
            db.execute("DELETE FROM vector WHERE created < ?", (now - VECTOR_TTL,))
            if additions:
                db.executemany("INSERT OR REPLACE INTO vector VALUES (?, ?, ?, ?)",
                               ((namespace, key, value.astype("<f4", copy=False).tobytes(), now)
                                for key, value in additions.items()))
                db.execute("DELETE FROM vector WHERE rowid IN (SELECT rowid FROM vector "
                           "ORDER BY created DESC, rowid DESC LIMIT -1 OFFSET ?)", (DISK_VECTOR_LIMIT,))
            stored = {}
            for start in range(0, len(digests), 500):
                batch = digests[start:start + 500]
                params = ", ".join("?" for _ in batch)
                for key, data in db.execute(f"SELECT digest,embedding FROM vector WHERE namespace = ? "
                                            f"AND digest IN ({params})", (namespace, *batch)):
                    value = np.frombuffer(data, dtype="<f4")
                    if value.size and np.isfinite(value).all() and np.isclose(np.linalg.norm(value), 1):
                        stored[key] = value
            return stored
    except (OSError, sqlite3.Error, ValueError):
        logger.warning("Assistant vector cache unavailable")
        return {}


async def semantic_scores(notebook, question, previous, candidate_texts, usage=None):
    # Resolve the current course default. The private digest also invalidates cached
    # vectors if the selected model ID, endpoint or provider configuration changes.
    defaults = await model_manager.get_defaults()
    model_id = defaults.default_embedding_model
    if not model_id:
        return None
    model = await model_manager.get_model(model_id)
    if model is None:
        return None
    fingerprint = hashlib.sha256(json.dumps(
        ["assistant-text-v1", model_id, model.model_name, model.config], sort_keys=True, default=str
    ).encode()).hexdigest()
    namespace = hashlib.sha256(f"{notebook}:{fingerprint}".encode()).hexdigest()
    keys = [(namespace, hashlib.sha256(value.encode()).digest()) for value in candidate_texts]
    available = {}
    pending = {}
    for key, value in zip(keys, candidate_texts):
        if key in _vectors:
            _vectors.move_to_end(key)
            available[key] = _vectors[key]
        else:
            pending[key] = value

    queries = [question]
    if previous and previous != question:
        queries.append(f"{previous}\n{question}")
    query_vectors = await embed(model, queries, usage)
    if pending:
        stored = await asyncio.to_thread(vector_store, namespace, [key[1] for key in pending])
        for key in tuple(pending):
            vector = stored.get(key[1])
            if vector is not None and vector.shape == query_vectors.shape[1:]:
                available[key] = vector
                del pending[key]
    batch_size = min(EMBEDDING_BATCH_SIZE, 48)
    missing = list(pending)
    batches = [missing[i:i + batch_size] for i in range(0, len(missing), batch_size)]
    for start in range(0, len(batches), 2):
        wave = batches[start:start+2]
        async with asyncio.TaskGroup() as queue:
            jobs = [queue.create_task(embed(model, [pending[key] for key in batch], usage)) for batch in wave]
        additions = {}
        for batch, job in zip(wave, jobs, strict=True):
            vectors = job.result()
            if vectors.shape[1] != query_vectors.shape[1]:
                raise ValueError("Incompatible embeddings")
            for key, vector in zip(batch, vectors, strict=True):
                available[key] = additions[key[1]] = vector.copy()
        await asyncio.to_thread(vector_store, namespace, additions=additions)
    for key, vector in available.items():
        _vectors[key] = vector
        _vectors.move_to_end(key)
        if len(_vectors) > CACHE_SIZE:
            _vectors.popitem(last=False)

    matrix = np.stack([available[key] for key in keys])
    if matrix.shape[1] != query_vectors.shape[1]:
        for key in keys:
            _vectors.pop(key, None)
        raise ValueError("Embedding dimension changed")
    scores = matrix @ query_vectors.T
    if len(queries) == 1:
        return scores[:, 0].tolist()
    # Keep the new question primary and use the previous question to resolve references.
    return (0.65 * scores[:, 0] + 0.35 * scores[:, 1]).tolist()


REVIEW_REQUESTS = {
    "fa": (
        r"(?:(?:مهم ترین نکته های|نکات مهم|کل|تمام|همه فصل های) )?"
        r"(?:درس|جزوه|فایل|کتاب) (?:را |رو )?(?:برای مرور کوتاه )?خلاصه (?:کن|کنید)"
        r"|خلاصه (?:درس|جزوه|کتاب)"
        r"|(?:یک )?خلاصه از (?:کل |تمام )?(?:درس|جزوه|فایل|کتاب) (?:بده|بنویس|ارائه کن)"
    ),
    "en": r"summari[sz]e (?:the )?(?:whole |entire )?(?:lesson|handout|document|pdf)"
          r"|give me a summary of the (?:whole |entire )?(?:lesson|handout|document|pdf)",
    "ar": r"(?:لخص|اختصر) (?:كل |كامل )?(?:الدرس|الملف|الكتاب|المذكرة)(?: بالكامل)?",
}
REVIEW_STARTERS = {
    "خلاصه کن": "fa",
    "خلاصه کن لطفا": "fa",
    "summarize": "en",
    "summarise": "en",
    "summarise the key ideas for a quick review": "en",
    "لخص": "ar",
    "لخص أهم النقاط للمراجعة": "ar",
}


def lesson_review(question, previous, passages):
    """Return the language of a whole-review request for one PDF, or None."""
    if not passages or not all(p.get("page") for p in passages) or len({p["key"] for p in passages}) != 1:
        return None
    return review_language(question, previous)


def review_language(question, previous):
    """Match the whole-lesson intent independently of the shape of the evidence."""
    query = " ".join(tokens(question)).removeprefix("لطفا ").removesuffix(" لطفا")
    if not previous and query in REVIEW_STARTERS:
        return REVIEW_STARTERS[query]
    return next((language for language, pattern in REVIEW_REQUESTS.items()
                 if re.fullmatch(pattern, query)), None)


def overview_passages(passages, max_results=MAX_RESULTS):
    """Sample intact passages from successive page ranges, independent of query word overlap."""
    if not passages or max_results < 1:
        return []
    by_page = {}
    for part in passages:
        by_page.setdefault(part["page"], []).append(part)
    pages = sorted(by_page)
    vocabulary = {id(p): words(p["text"]) for p in passages}
    frequencies = Counter(word for terms in vocabulary.values() for word in terms)
    # Reserve the shortest intact passage in every window before choosing.
    # If all windows cannot fit, use fewer windows spanning the same pages.
    for count in range(min(max_results, len(pages)), 0, -1):
        windows = [[p for page in pages[i * len(pages) // count:(i + 1) * len(pages) // count]
                    for p in by_page[page]] for i in range(count)]
        minimums = [min(len(p["text"]) for p in window) for window in windows]
        reserve = sum(minimums)
        if reserve <= CONTEXT_CHARS:
            break
    else:
        return []

    result = []
    remaining = CONTEXT_CHARS
    for index, candidates in enumerate(windows):
        reserve -= minimums[index]
        # Prefer the equal share when it can be used without hurting later windows.
        allowance = min(max(remaining // (count - index), minimums[index]), remaining - reserve)
        fitting = [p for p in candidates if len(p["text"]) <= allowance]
        local = Counter(word for p in candidates for word in vocabulary[id(p)])

        def representativeness(part):
            terms = vocabulary[id(part)]
            shared = sum((local[t] - 1) * math.log1p(len(passages) / frequencies[t]) for t in sorted(terms))
            return shared / math.sqrt(10 + len(terms)), len(terms)

        best = max(fitting, key=representativeness)
        result.append(best)
        remaining -= len(best["text"])
    return result


def explicit_pages(question):
    references = re.finditer(
        r"(?<!\w)(?:صفحه(?:[ٔ‌ی]*| ها(?:ی)?)|(?:ال)?صفح(?:ة|ات)|pages?)\s*"
        r"(?:(?:شماره|رقم|number|no\.?)\s*)?(\d{1,5})"
        r"(?:\s*(?:[-–—]|to|through|تا|إلی)\s*(\d{1,5}))?(?!\w|[.٫]\d)",
        question.translate(TRANSLATE), re.I,
    )
    pages = set()
    for reference in references:
        first = int(reference[1])
        last = int(reference[2]) if reference[2] else first
        if first and last:
            low, high = sorted((first, last))
            # Keep oversized endpoints for validation without allocating the full range.
            pages.update(range(low, high + 1) if high - low < 500 else (low, high))
    return pages


TABLE_REFERENCE = re.compile(
    r"(?<!\w)(?:table|(?:ال)?جدول)\s*(?:(?:شماره|رقم|no\.?)\s*)?[:.،#]?\s*"
    r"([0-9]{1,5}(?:[.٫-][0-9]{1,5})?)(?!\w|[.٫-][0-9])", re.I)


def table_priority(question, passages, pages):
    """Match numbered captions at source line starts, ignoring incidental prose references."""
    requested = {m[1].replace("٫", ".") for m in TABLE_REFERENCE.finditer(question.translate(TRANSLATE))}
    if not requested:
        return []
    matches = []
    for i, part in enumerate(passages):
        if pages and part.get("page") not in pages:
            continue
        text = part["text"].translate(TRANSLATE)
        starts = [a for a, _, _ in part["locations"] if a >= 0] if "locations" in part else [0]
        for offset in starts:
            match = TABLE_REFERENCE.match(text, offset)
            if match and match[1].replace("٫", ".") in requested:
                matches.append(i)
                break
    return matches[:4]


def candidate_groups(passages, lexical):
    """Compress neighboring passages before applying the embedding request budget."""
    if len(passages) <= MAX_CANDIDATES:
        return [[i] for i in range(len(passages))]
    groups = []
    previous_key = None
    size = 0
    for i, part in enumerate(passages):
        key = part.get("key")
        length = len(part["text"])
        if not groups or key != previous_key or len(groups[-1]) >= 8 or size + length > 4500:
            groups.append([])
            size = 0
        groups[-1].append(i)
        size += length + 2
        previous_key = key
    group_scores = [max(lexical[i] for i in group) for group in groups]
    return [groups[i] for i in shortlist(group_scores)]


async def rank_passages(notebook, question, previous, passages, usage=None, previous_answer="", pinned=()):
    explicit = explicit_pages(question)
    tables = table_priority(question, passages, explicit)
    if len(passages) <= MAX_RESULTS and sum(len(part["text"]) for part in passages) <= CONTEXT_CHARS:
        if tables:
            return [passages[i] for i in dict.fromkeys(tables + list(range(len(passages))))]
        return passages

    lexical = lexical_scores(question, previous, [words(part["text"]) for part in passages])
    # A previous answer can disambiguate a follow-up locally. It cannot supply
    # a passage, alter its text, or bring a passage with no match into scope.
    anchors = phrases(previous_answer)
    for i, part in enumerate(passages):
        if anchors and lexical[i] and not anchors.isdisjoint(phrases(part["text"])):
            lexical[i] *= 2
        if part.get("page") in explicit:
            lexical[i] += 2 * math.log1p(len(passages))
    pinned_ids = {id(part) for part in pinned}
    priority = [i for i, part in enumerate(passages) if id(part) in pinned_ids]
    direct = sorted((i for i, part in enumerate(passages) if part.get("page") in explicit),
                    key=lexical.__getitem__, reverse=True)
    priority = tables + direct[:4] + priority
    candidates = candidate_groups(passages, lexical)
    semantic = None
    try:
        async with asyncio.timeout(EMBEDDING_TIMEOUT):
            semantic = await semantic_scores(notebook, question, previous,
                                             ["\n\n".join(passages[i]["text"] for i in group)
                                              for group in candidates], usage)
    except Exception as error:
        # The answer can still use the lexical shortlist. Keep provider details out of logs.
        logger.warning("Assistant embedding unavailable ({}); using lexical retrieval", type(error).__name__)

    lexical_order = sorted(range(len(passages)), key=lexical.__getitem__, reverse=True)
    if semantic is None:
        order = lexical_order
    else:
        semantic_order = sorted(range(len(candidates)), key=semantic.__getitem__, reverse=True)
        # Reciprocal rank fusion avoids comparing provider-specific cosine ranges to token scores.
        expanded = [i for index in semantic_order for i in sorted(candidates[index],
                                                                   key=lexical.__getitem__, reverse=True)]
        scores = {i: 1.0 / (12 + rank) for rank, i in enumerate(expanded)}
        for rank, index in enumerate(lexical_order):
            if lexical[index] <= 0:
                break
            if index in scores:
                scores[index] += 0.55 / (12 + rank)
        order = sorted(scores, key=scores.__getitem__, reverse=True)
        # Retain the strongest lexical result even if the semantic model
        # ranks a short heading below every long paragraph.
        best = lexical_order[0]
        if lexical[best] > 0 and (best not in scores or order.index(best) >= MAX_RESULTS):
            if best in scores:
                order.remove(best)
            order.insert(MAX_RESULTS // 2, best)

    result = []
    remaining = CONTEXT_CHARS
    for index in dict.fromkeys(priority + order):
        part = passages[index]
        if len(part["text"]) <= remaining:
            result.append(part)
            remaining -= len(part["text"])
        if len(result) == MAX_RESULTS:
            break
    return result
