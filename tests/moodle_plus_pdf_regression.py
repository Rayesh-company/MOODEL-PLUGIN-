"""Reproduce the PDF and Assistant regression suite with no hosted model access."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import time


ROOT = Path(__file__).resolve().parents[1]
BASE = "2eba286982f4e55219212ef013f51e766cdb784d"
OVERLAYS = {
    "api": ("moodle_assistant_api", "moodle_assistant_outline", "moodle_assistant_retrieval", "moodle_pdf_api"),
    "open_notebook/utils": ("moodle_pdf", "moodle_pdf_worker"),
    "open_notebook/database": ("moodle_source_embedding",),
}


def verify_export(build):
    hashes = {}
    for folder, modules in OVERLAYS.items():
        for module in modules:
            name = module + ".py"
            expected = (ROOT / "gateway/overlay" / name).read_text(encoding="utf-8")
            if expected != (build / folder / name).read_text(encoding="utf-8"):
                raise SystemExit(f"Stale export: rebuild {folder}/{name} before benchmarking")
            hashes[name] = hashlib.sha256(expected.encode()).hexdigest()
    return hashes


def run(args, work):
    hashes = verify_export(args.export)
    baseline = work / "baseline.py"
    baseline.write_bytes(subprocess.check_output(
        ["git", "show", f"{BASE}:gateway/overlay/moodle_pdf_worker.py"], cwd=ROOT))
    # Apply to Python child interpreters too, including checkpoint restart tests.
    (work / "sitecustomize.py").write_text(
        "import sys\n"
        "def guard(event, args):\n"
        "    if event == 'socket.connect' and isinstance(args[1], tuple) and args[1][0] not in ('127.0.0.1','::1'):\n"
        "        raise PermissionError('Regression tests are local only')\n"
        "sys.addaudithook(guard)\n", encoding="utf-8")
    env = dict(os.environ, PYTHONPATH=str(work), PYTHONIOENCODING="utf-8", PYTHONDONTWRITEBYTECODE="1")
    env.pop("PYTHONOPTIMIZE", None)
    results = {}

    def check(name, *command):
        print(f"Running {name}", file=sys.stderr, flush=True)
        started = time.monotonic()
        proc = subprocess.run(command, cwd=ROOT, env=env, encoding="utf-8", errors="replace",
                              capture_output=True, timeout=360)
        if proc.returncode:
            print(proc.stdout[-1800:], proc.stderr[-2500:], file=sys.stderr)
            raise SystemExit(f"{name} failed with code {proc.returncode}")
        results[name] = round(time.monotonic() - started, 3)
        return proc.stdout

    def test(name, *params):
        return check(name, sys.executable, "-B", ROOT / "tests" / f"moodle_plus_{name}.py", *params)

    check("gateway", "node", "--test", "tests/moodle_plus_gateway.test.mjs")
    test("pdf")
    test("assistant", args.export)
    test("source_embeddings", args.export)
    incident = json.loads(test("pdf_real", args.export, baseline, "--pdf", args.pdf))
    current = incident["candidate"]
    if (incident["contents_citations"] != 31 or incident["gold_fields_candidate"] != 4
            or current["pages_with_locations"] != 100 or current["pages_with_control_characters"]
            or current["missing_symbol_markers"] != 2):
        raise SystemExit("Incident PDF evidence changed. Inspect the original rendered equations.")
    holdouts = [json.loads(line) for line in test("pdf_holdout", args.export, args.workspace).splitlines()
                if line.startswith("{")]
    if len(holdouts) != 2 or any(row["usable"] != row["pages"] for row in holdouts):
        raise SystemExit("Incomplete Persian holdout coverage")
    test("pdf_stream", args.export)
    large = json.loads(test("pdf_500", args.export, args.large_pdf).splitlines()[-1])
    if verify_export(args.export) != hashes:
        raise SystemExit("Code changed during the benchmark")
    return dict(baseline_commit=BASE, module_sha256=hashes, elapsed_seconds=results,
                incident=incident, holdouts=holdouts, large_pdf=large)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    for name in ("export", "pdf", "workspace", "large_pdf"):
        parser.add_argument(name, type=lambda s: Path(s).resolve())
    with tempfile.TemporaryDirectory() as folder:
        print(json.dumps(run(parser.parse_args(), Path(folder)), ensure_ascii=False, indent=2))
