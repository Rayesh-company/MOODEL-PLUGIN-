"""Benchmark the real PDF through the live notebook upload and queue."""
import hashlib
import json
import os
import re
from pathlib import Path
import subprocess
import sys
import time
from tempfile import NamedTemporaryFile

import requests

api = "http://127.0.0.1:18896/api/"
digest = "5e17de2c5e2b6c505ec6cd225ae3f7410b626ae1"
pdf = subprocess.check_output(["docker", "exec", "moodleplus-entry-web", "cat",
    f"/var/www/moodledata/filedir/{digest[:2]}/{digest[2:4]}/{digest}"])
assert hashlib.sha1(pdf).hexdigest() == digest
session = requests.Session()
session.trust_env = False
session.headers["Authorization"] = "Bearer " + os.environ["OPEN_NOTEBOOK_PASSWORD"]
result_file = Path(sys.argv[1])


def save_record(record):
    """Keep the last durable job handle intact if the observer stops while writing."""
    with NamedTemporaryFile(dir=result_file.parent, prefix=result_file.name + ".",
                            mode="w", encoding="utf-8", delete=False) as pending:
        path = Path(pending.name)
        try:
            json.dump(record, pending, indent=2)
            pending.flush()
            os.fsync(pending.fileno())
        except BaseException:
            pending.close()
            path.unlink(missing_ok=True)
            raise
    try:
        os.replace(path, result_file)
    finally:
        path.unlink(missing_ok=True)


def checked(response):
    response.raise_for_status()
    return response.json()


def measure(query):
    response = requests.post("http://127.0.0.1:8000/sql", data=query,
        auth=(os.environ["SURREAL_USER"], os.environ["SURREAL_PASSWORD"]),
        headers={"surreal-ns": os.environ["SURREAL_NAMESPACE"], "surreal-db": os.environ["SURREAL_DATABASE"],
                 "Accept": "application/json", "Content-Type": "text/plain"},
        timeout=9)
    statements = checked(response)
    assert all(statement["status"] == "OK" for statement in statements)
    return [statement["result"] for statement in statements]


def verify_refresh(record):
    source_id = record["source"]
    expected = record["embedded_chunks"]
    if "refresh" not in record:
        before, = measure(f"SELECT embedding_generation AS generation FROM {source_id}")[0]
        assert before["generation"]
        response = checked(session.post(api + "embed", timeout=12, json={
            "item_id": source_id, "item_type": "source", "async_processing": True,
        }))
        assert response["success"]
        record["refresh"] = {"job": response["command_id"], "generation_before": before["generation"],
                             "counts": [], "started": time.time()}
        save_record(record)
    refresh = record["refresh"]
    assert re.fullmatch(r"command:[a-zA-Z0-9_-]+", refresh["job"])
    deadline = time.monotonic() + 240
    while time.monotonic() < deadline:
        # Inspect the generation and vector count in a single database snapshot.
        query = f"""SELECT embedding_generation AS generation,
            (SELECT count() AS total FROM source_embedding WHERE source = {source_id} GROUP ALL) AS vectors,
            (SELECT status, result.success AS success, result.processing_time AS processing_seconds
                FROM {refresh["job"]}) AS job,
            (SELECT count() AS total FROM moodle_embedding_stage WHERE source = {source_id} GROUP ALL) AS staging
            FROM {source_id};"""
        try:
            row, = measure(query)[0]
        except requests.RequestException:
            time.sleep(2)
            continue
        refresh["counts"].append(row["vectors"][0]["total"] if row["vectors"] else 0)
        assert refresh["counts"][-1] == expected, "The searchable set changed size during refresh"
        job, = row["job"]
        assert job["status"] not in {"error", "failed", "canceled"}, job
        if job["status"] == "completed":
            assert job["success"] and row["generation"] != refresh["generation_before"]
            assert not any(entry["total"] for entry in row["staging"])
            refresh.update(job_seconds=job["processing_seconds"], generation_after=row["generation"])
            save_record(record)
            print(json.dumps(refresh), flush=True)
            return
        save_record(record)
        time.sleep(0.5)
    raise SystemExit("Refresh still pending, resume with the same result path.")


def verify_tables(record):
    question = "در صفحه ۶۷ برای β = 100 مقدار IC و VCE را در هر دو جدول مثال ۴٫۵ جداگانه با واحد مقایسه کن."
    request = {"notebook": record["notebook"], "question": question,
               "documents": [{"key": record["source"], "kind": "source", "revision": record["revision"]}]}
    response = checked(session.post(api + "moodle-internal/assistant/ask", json=request, timeout=95))
    answer = response["answer"].translate(str.maketrans("۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩٫", "01234567890123456789."))
    expected = [("4.71", "1.64", "47.08"), ("3.63", "9.11", "36.3")]
    previous = -1
    for current, voltage, base in expected:
        first = re.search(r"(?<![\d.−-])" + re.escape(current) + r"\s*(?:mA|میلی[\s‌]*آمپر)", answer)
        second = re.search(r"(?<![\d.−-])" + re.escape(voltage) + r"\s*(?:V\b|ولت)", answer)
        assert first and second and previous < first.start() < second.start(), "Check table order, units and values"
        previous = second.start()
        refs = [c for c in response["citations"] if c["key"] == record["source"] and c["page"] == 67
                and f"100 {base} {current} {voltage}" in c["quote"] and "IC (mA) VCE (V)" in c["quote"]
                and len(c.get("lineBoxes", [])) >= 2]
        assert refs, "Missing a located header and matching beta=100 row"
    print("Both page 67 tables have ordered currents, voltages, units and located citations")


if result_file.exists():
    record = json.loads(result_file.read_text(encoding="utf-8"))
else:
    book = checked(session.post(api + "notebooks", json={"name": "Assistant real PDF ingestion test"},
                                timeout=12))["id"]
    start = time.time()
    source = checked(session.post(api + "sources", timeout=20,
        data={"type": "upload", "title": "Electronics Assistant PDF regression",
              "notebooks": json.dumps([book]), "embed": "true", "async_processing": "true"},
        files={"file": ("Electronic_Devices_and_Circuit-101-200.pdf", pdf, "application/pdf")}))
    record = {"notebook": book, "source": source["id"], "command": source["command_id"],
              "sha1": digest, "started": start, "text_ready_s": None, "embedded_chunks": 0}
    save_record(record)
    print(json.dumps(record), flush=True)

deadline = time.monotonic() + 90
while time.monotonic() < deadline:
    # Observe the exact worker job and persisted evidence. The regular source
    # status route can time out while the vector database is under load.
    query = """
    SELECT id, asset.moodle_pdf.profile AS profile, asset.moodle_pdf.revision AS revision,
        (asset.moodle_pdf.page_count ?? array::len(asset.moodle_pdf.pages ?? [])) AS pages, string::len(full_text ?? "") AS chars,
        string::contains(full_text ?? "", "vo = vi when vi = 10 V.") AS exact_formula,
        string::contains(full_text ?? "", "(12 V − 0.7 V)/(240 kΩ)") AS bias_fraction,
        string::contains(full_text ?? "", "−6.13 V") AS negative_voltage,
        string::contains(full_text ?? "", "(20 V − 10 V − 2 V)/(2 mA)") AS connected_fraction
        FROM %s;
    SELECT count() AS vectors FROM source_embedding WHERE source = %s GROUP ALL;
    SELECT status, result.processing_time AS processing_seconds FROM %s;
    SELECT id, status, result.success AS success, result.chunks_created AS expected_chunks,
        result.processing_time AS processing_seconds
      FROM command WHERE name = "embed_source" AND args.source_id = "%s";
    """ % (record["source"], record["source"], record["command"], record["source"])
    for key in ("source", "command"):
        assert re.fullmatch(r"(?:source|command):[a-zA-Z0-9_-]+", record[key])
    try:
        evidence_rows, vectors, command_rows, embeddings = measure(query)
    except requests.RequestException:
        time.sleep(2)
        continue
    evidence, = evidence_rows
    command, = command_rows
    record.update(status=command["status"], embedded_chunks=vectors[0]["vectors"] if vectors else 0)
    if record["status"] in {"error","failed","canceled"}:
        raise SystemExit("Extraction command failed, inspect the saved task handle")
    if record["status"] == "completed" and record["text_ready_s"] is None:
        assert evidence["profile"] in {"pdfium-v3", "pdfium-v4", "pdfium-v5", "pdfium-v6", "pdfium-v7", "pdfium-v8", "pdfium-v9", "pdfium-v10", "pdfium-v11"}
        assert evidence["pages"] == 100
        assert evidence["exact_formula"]
        if evidence["profile"] in {"pdfium-v5", "pdfium-v6", "pdfium-v7", "pdfium-v8", "pdfium-v9", "pdfium-v10", "pdfium-v11"}:
            assert evidence["bias_fraction"] and evidence["negative_voltage"]
        record.update(text_ready_s=round(time.time() - record["started"], 2), **evidence)
        print(json.dumps(record), flush=True)
    embedding = next((job for job in embeddings if job["status"] == "completed"
                      and ("embedding_job" not in record or job["id"] == record["embedding_job"])), None)
    if embedding:
        assert embedding["success"], "Embedding job completed without publishing vectors"
    if record["text_ready_s"] is not None and embedding and record["embedded_chunks"]:
        assert record["embedded_chunks"] == embedding["expected_chunks"]
        if evidence["profile"] in {"pdfium-v8", "pdfium-v9", "pdfium-v10", "pdfium-v11"}:
            assert evidence["connected_fraction"]
            found, = measure(f"""SELECT count() AS matches FROM source_embedding
                WHERE source = {record['source']} AND string::contains(content, "(20 V − 10 V − 2 V)/(2 mA)")
                GROUP ALL;""")
            assert found and found[0]["matches"] >= 1
            record["fraction_vectors"] = found[0]["matches"]
        record.update(vectors_observed_s=record.get("vectors_observed_s", round(time.time() - record["started"], 2)),
                      source_job_s=command.get("processing_seconds"),
                      embedding_job=embedding["id"], embedding_job_s=embedding.get("processing_seconds"))
        record.pop("vectors_ready_s", None)
        save_record(record)
        print(json.dumps(record), flush=True)
        break
    save_record(record)
    time.sleep(1.0)
else:
    raise SystemExit("Observation window closed, retry with the same result path to resume.")

if "--refresh" in sys.argv[2:]:
    verify_refresh(record)

if "--tables" in sys.argv[2:]:
    verify_tables(record)
