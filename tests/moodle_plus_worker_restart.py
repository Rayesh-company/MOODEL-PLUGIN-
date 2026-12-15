"""Exercise abrupt exits of the exported worker against an isolated Docker database.

Uses the original local Moodle PDF and real extraction, chunking, queue and storage.
The embedding provider is a deterministic offline substitute. No pilot database writes.
"""
import asyncio
import hashlib
import json
import os
from pathlib import Path
import secrets
import subprocess
import sys
import tempfile
import time

import requests


def docker(*args):
    return subprocess.check_output(["docker", *args], timeout=35).decode().strip()


CHILD = """
import os, runpy, sys
from commands import embedding_commands as embed
mode = sys.argv.pop()
async def provider(chunks, **kwargs):
    if mode == 'before':
        os._exit(41)
    return [[float(i), 1.0] for i in range(len(chunks))]
embed.generate_embeddings = provider
publish = embed.replace_source_embeddings
async def store(*args, **kwargs):
    await publish(*args, **kwargs)
    if mode == 'after':
        os._exit(42)
embed.replace_source_embeddings = store
sys.argv = ['moodle_worker.py', '--import-modules', 'commands', '--max-tasks', '1']
runpy.run_module('moodle_worker', run_name='__main__')
"""


def exercise(export, directory, url, password, text):
    client = requests.Session()
    client.trust_env = False
    client.auth = ("root", password)
    client.headers.update({"surreal-ns": "recovery", "surreal-db": "test",
                           "Accept": "application/json", "Content-Type": "text/plain"})

    def sql(statement):
        response = client.post(url + "/sql", data=statement.encode(), timeout=12)
        response.raise_for_status()
        steps = response.json()
        assert all(s["status"] == "OK" for s in steps), [s["status"] for s in steps]
        return steps[-1]["result"]

    for _ in range(50):
        try:
            if client.get(url + "/health", timeout=1).ok:
                break
        except requests.RequestException:
            pass
        time.sleep(.2)
    migrations = export / "open_notebook/database/migrations"
    sql((migrations / "1.surrealql").read_text().split("DEFINE TABLE IF NOT EXISTS source_insight")[0])
    sql((migrations / "34.surrealql").read_text())
    sql("CREATE source:lesson SET title = 'Electronics', full_text = " + json.dumps(text, ensure_ascii=False) +
        "; CREATE source_embedding SET source = source:lesson, content = 'old', order = 0, embedding = [1.0];"
        "CREATE command:refresh SET app = 'open_notebook', name = 'embed_source', status = 'new',"
        "args = { source_id: 'source:lesson' }, context = {}, created = time::now();")
    env = dict(os.environ, SURREAL_URL=url.replace("http:", "ws:") + "/rpc",
               MOODLE_PLUS_DB_QUERY_URL=url, SURREAL_NAMESPACE="recovery", SURREAL_DATABASE="test",
               SURREAL_USER="root", SURREAL_PASSWORD=password, SURREAL_PASS=password,
               PYTHONPATH=str(export), PYTHONUTF8="1")

    def launch(mode, expected):
        with tempfile.TemporaryFile() as logs:
            try:
                code = subprocess.run([sys.executable, "-c", CHILD, mode], env=env, cwd=directory,
                                      stdout=logs, stderr=logs, timeout=40).returncode
                assert code == expected, code
            except (AssertionError, subprocess.TimeoutExpired):
                logs.seek(0)
                print(logs.read().decode(errors="replace").replace(password, "[hidden]")[-1100:])
                raise

    def state():
        row, = sql("SELECT status, moodle_attempt AS attempt, result.chunks_created AS chunks,"
                   "result.success AS success FROM command:refresh;")
        return row

    launch("before", 41)
    assert state()["status"] == "running" and state()["attempt"] == 1
    assert sql("SELECT VALUE content FROM source_embedding") == ["old"]
    launch("after", 42)
    row = state()
    assert row["status"] == "completed" and row["success"] and row["attempt"] == 2, row
    values = sql("SELECT VALUE order FROM source_embedding")
    assert len(values) == row["chunks"] > 1 and sorted(values) == list(range(len(values)))
    assert not sql("SELECT id FROM moodle_embedding_stage")
    print(json.dumps(row))


if __name__ == "__main__":
    export = Path(sys.argv[1]).resolve()
    sys.path.insert(0, str(export))
    digest = "5e17de2c5e2b6c505ec6cd225ae3f7410b626ae1"
    pdf = subprocess.check_output(["docker", "exec", "moodleplus-entry-web", "cat",
                                   f"/var/www/moodledata/filedir/5e/17/{digest}"], timeout=20)
    assert hashlib.sha1(pdf).hexdigest() == digest
    from contextlib import chdir
    with tempfile.TemporaryDirectory() as folder, chdir(folder):
        from open_notebook.utils.moodle_pdf import extract

        pages = asyncio.run(extract(pdf))["pages"]
        assert len(pages) == 100
        text = "\n\n".join(page["text"] for page in pages)
        password = secrets.token_hex(24)
        container = docker("run", "-d", "--rm", "-p", "127.0.0.1::8000", "surrealdb/surrealdb:v2",
                           "start", "--user", "root", "--pass", password, "memory")
        try:
            port = int(docker("port", container, "8000/tcp").rsplit(":", 1)[1])
            exercise(export, folder, f"http://127.0.0.1:{port}", password, text)
        finally:
            docker("stop", "-t", "2", container)
