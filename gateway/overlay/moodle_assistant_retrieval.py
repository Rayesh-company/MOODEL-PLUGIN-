"""Rank only the current, authorized passages for the student Assistant."""

import asyncio
import hashlib
import json
import math
import re
import unicodedata
from collections import Counter, OrderedDict

import numpy as np
from loguru import logger

from open_notebook.ai.models import model_manager
from open_notebook.utils.embedding import EMBEDDING_BATCH_SIZE

MAX_CANDIDATES = 1024
MAX_RESULTS = 16
CONTEXT_CHARS = 14000
CACHE_SIZE = 4096
EMBEDDING_TIMEOUT = 24
TRANSLATE = str.maketrans("يىك۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩\u200c\u200d", "ییک01234567890123456789  ")
TOKENS = re.compile(r"[^\W_]+", re.UNICODE)
ARABIC_WORD = re.compile(r"[\u0620-\u064a\u066e-\u06d3]{4,}")
STOP_WORDS = set(("از به در با برای که این آن و یا را یک ها است بود شد می چه چگونه چطور آیا "
                  "چیست کدام همین دارد شود مورد the a an of in to for and or is what how which").split())

# A private in-process cache. It holds normalized passage vectors, never student questions.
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
        [model_id, model.model_name, model.config], sort_keys=True, default=str
    ).encode()).hexdigest()
    namespace = f"{notebook}:{fingerprint}"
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
    batch_size = min(EMBEDDING_BATCH_SIZE, 32)
    missing = list(pending)
    for start in range(0, len(missing), batch_size):
        batch = missing[start:start + batch_size]
        vectors = await embed(model, [pending[key] for key in batch], usage)
        if vectors.shape[1] != query_vectors.shape[1]:
            raise ValueError("Incompatible embeddings")
        for key, vector in zip(batch, vectors):
            available[key] = _vectors[key] = vector.copy()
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


async def rank_passages(notebook, question, previous, passages, usage=None, previous_answer="", pinned=()):
    if len(passages) <= MAX_RESULTS and sum(len(part["text"]) for part in passages) <= CONTEXT_CHARS:
        return passages

    lexical = lexical_scores(question, previous, [words(part["text"]) for part in passages])
    # A previous answer can disambiguate a follow-up locally. It cannot supply
    # a passage, alter its text, or bring a passage with no match into scope.
    anchors = phrases(previous_answer)
    explicit = {int(n) for n in re.findall(r"(?<!\w)(?:صفحه[ٔ‌ی]*|الصفحة|page)\s*(\d{1,5})(?!\w)",
                                          question.translate(TRANSLATE), re.I) if int(n)}
    for i, part in enumerate(passages):
        if anchors and lexical[i] and not anchors.isdisjoint(phrases(part["text"])):
            lexical[i] *= 2
        if part.get("page") in explicit:
            lexical[i] += 2 * math.log1p(len(passages))
    pinned_ids = {id(part) for part in pinned}
    priority = [i for i, part in enumerate(passages) if id(part) in pinned_ids]
    candidates = shortlist(lexical)
    semantic = None
    try:
        async with asyncio.timeout(EMBEDDING_TIMEOUT):
            semantic = await semantic_scores(notebook, question, previous,
                                             [passages[i]["text"] for i in candidates], usage)
    except Exception as error:
        # The answer can still use the lexical shortlist. Keep provider details out of logs.
        logger.warning("Assistant embedding unavailable ({}); using lexical retrieval", type(error).__name__)

    lexical_order = sorted(range(len(passages)), key=lexical.__getitem__, reverse=True)
    if semantic is None:
        order = lexical_order
    else:
        semantic_order = sorted(range(len(candidates)), key=semantic.__getitem__, reverse=True)
        # Reciprocal rank fusion avoids comparing provider-specific cosine ranges to token scores.
        scores = {candidates[index]: 1.0 / (12 + rank) for rank, index in enumerate(semantic_order)}
        for rank, index in enumerate(lexical_order):
            if lexical[index] <= 0:
                break
            if index in scores:
                scores[index] += 0.55 / (12 + rank)
        order = sorted(scores, key=scores.__getitem__, reverse=True)
        # Retain the strongest lexical result even if the semantic model
        # ranks a short heading below every long paragraph.
        best = lexical_order[0]
        if lexical[best] > 0 and order.index(best) >= MAX_RESULTS:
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
