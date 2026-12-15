"""Measure first native page and complete PDF extraction in fresh worker processes."""
import argparse
import hashlib
import json
import math
import subprocess
import sys
import time
from pathlib import Path

FA94 = "0a1ae055ba3f40d682a76234b2789d125fdccb8592c35ceca6ee9eb3f4e31f42"


def worker_run(worker, source):
    start = time.monotonic()
    with subprocess.Popen([sys.executable, "-B", str(worker), "--file", str(source)],
                          stdout=subprocess.PIPE) as process:
        header = json.loads(process.stdout.readline())
        assert header.get("pageCount") == 94 and not header.get("issue"), header
        first = None
        count = 0
        digest = hashlib.sha256()
        for count, line in enumerate(process.stdout, 1):
            page = json.loads(line)
            assert page["number"] == count and page.get("text") and page.get("lineBoxes"), page["number"]
            if first is None:
                first = time.monotonic() - start
            digest.update(line)
        assert process.wait() == 0 and count == 94
    return {"first_page_s": first, "complete_s": time.monotonic() - start, "manifest_sha256": digest.hexdigest()}


def percentile(values, proportion):
    return sorted(values)[math.ceil(len(values) * proportion) - 1]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("export", type=Path)
    parser.add_argument("source", type=Path)
    parser.add_argument("output", type=Path)
    parser.add_argument("--runs", type=int, default=40)
    args = parser.parse_args()
    if args.runs < 1:
        parser.error("--runs must be at least one")
    assert hashlib.sha256(args.source.read_bytes()).hexdigest() == FA94
    worker = args.export / "open_notebook/utils/moodle_pdf_worker.py"
    runs = []
    with args.output.open("w", encoding="utf-8") as results:
        for i in range(1, args.runs + 1):
            run = {"run": i, **worker_run(worker, args.source)}
            runs.append(run)
            results.write(json.dumps(run) + "\n")
            results.flush()
        assert len({run["manifest_sha256"] for run in runs}) == 1
        summary = {"scope": "fresh native worker processes", "pdf_sha256": FA94, "runs": len(runs)}
        for name in ("first_page_s", "complete_s"):
            values = [run[name] for run in runs]
            summary[name] = {"p95": round(percentile(values, .95), 3), "max": round(max(values), 3)}
        results.write(json.dumps(summary) + "\n")
    print(json.dumps(summary))
    assert summary["first_page_s"]["p95"] <= 5 and summary["complete_s"]["p95"] <= 180


if __name__ == "__main__":
    main()
