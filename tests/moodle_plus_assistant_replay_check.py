"""Check the real Moodle HTTP replay without making additional model requests."""
import json
from pathlib import Path
import re
import sys
from urllib.parse import parse_qs, urlparse


from moodle_plus_assistant_gemma2 import FOLLOW, OUTLINE, REVIEW, explains_threshold

FIGURE = "در صفحه ۴، در مدار شکل ۲٫۱۱۹، وقتی ورودی به ۲۰ ولت می‌رسد چه اتفاقی می‌افتد؟"


def load(path):
    rows = [json.loads(line) for line in Path(path).read_text(encoding="utf-8-sig").splitlines()]
    assert rows and len({row["thread"] for row in rows}) == 1
    thread = urlparse(rows[0]["thread"])
    assert thread.path.endswith("/mod/mpassistant/view.php")
    assert re.fullmatch("[a-f0-9]{32}", parse_qs(thread.query)["thread"][0])
    previous = 0
    for row in rows:
        assert row["answer"].strip() and row["citations"]
        turns = set()
        for ordinal, citation in enumerate(row["citations"], 1):
            target = urlparse(citation["url"])
            assert (target.scheme, target.netloc) == (thread.scheme, thread.netloc)
            assert target.path.endswith("/mod/mpassistant/citation.php")
            params = parse_qs(target.query)
            assert params["id"] == parse_qs(thread.query)["id"]
            assert params["citation"] == [str(ordinal)] and len(params["turn"]) == 1
            turns.add(int(params["turn"][0]))
            assert citation["quote"].strip()
        assert len(turns) == 1 and min(turns) > previous
        previous = min(turns)
    return rows


def event(row):
    answer = row["answer"]
    assert re.search(r"[آ-ی]", answer) and re.search(r"۲۰|20", answer)
    assert re.search(r"Z[2۲٢].{0,55}(?:turn on|روشن|فعال|شکست|هدایت)", answer, re.I)
    assert not re.search(r"Z[2۲٢].{0,30}(?:خاموش|روشن نمی)", answer)
    sources = " ".join(c["quote"] for c in row["citations"])
    assert re.search(r"20 V.*Z2.*turn on", sources, re.I)
    if re.search(r"Z[1۱١]", answer):
        assert "region of conduction" in sources, "The continuation on page 5 is missing"


def check(files):
    lesson, *outlines = map(load, files)
    assert len(outlines) == 3 and len({rows[0]["thread"] for rows in [lesson, *outlines]}) == 4
    assert len({parse_qs(urlparse(rows[0]["thread"]).query)["id"][0] for rows in [lesson, *outlines]}) == 1
    assert [r["question"] for r in lesson] == [REVIEW, FOLLOW, FIGURE]
    review, follow, figure = lesson
    points = re.findall(r"^\d+\. (.+)$", review["answer"], re.M)
    assert len(points) == len(review["citations"]) == 5
    assert all(re.search(r"[آ-ی]", p) and not re.search(r"[\u3400-\u9fff]", p) for p in points)
    assert re.search("زی?نر", follow["answer"]) and re.search("بار|ولتاژ|جریان", follow["answer"])
    assert follow["answer"].strip() not in review["answer"]
    assert explains_threshold(follow), "Missing the minimum load condition or its evidence"
    assert {c["quote"] for c in follow["citations"]} - {c["quote"] for c in review["citations"]}
    event(figure)
    expected = [1, 2, 5, 8, 14, 23, 23, 24, 24, 26, 30, 31, 38, 39, 41, 45, 47, 49,
                51, 54, 54, 55, 57, 64, 68, 76, 79, 85, 91, 96, 99]
    for contents, followup in outlines:
        assert [contents["question"], followup["question"]] == [OUTLINE, FIGURE]
        assert [int(n) for n in re.findall(r"صفحه (\d+) —", contents["answer"])] == expected
        assert len(contents["citations"]) == len(expected)
        assert all(c["quote"] in contents["answer"] for c in contents["citations"])
        event(followup)
    print("Verified four conversations and",
          sum(len(r["citations"]) for rows in [lesson, *outlines] for r in rows), "citations")


if __name__ == "__main__":
    if not __debug__:
        raise SystemExit("Run without -O so validation is enabled")
    check(sys.argv[1:])
