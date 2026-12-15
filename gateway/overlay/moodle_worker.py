"""Run one queue consumer per persistent Open Notebook data directory."""
import asyncio
import sqlite3
from contextlib import closing, contextmanager
from pathlib import Path
from uuid import uuid4

from surreal_commands.core import worker
from surreal_commands.core.service import CommandService

from open_notebook.config import DATA_FOLDER
from open_notebook.database.moodle_source_embedding import active_claim
from open_notebook.database.repository import ensure_record_id, repo_query


@contextmanager
def worker_identity(folder):
    """SQLite releases this exclusive lock on process exit, including abrupt termination."""
    directory = Path(folder) / "sqlite-db"
    directory.mkdir(parents=True, exist_ok=True)
    with closing(sqlite3.connect(directory / "embedding-worker.sqlite3", timeout=0)) as db:
        db.execute("CREATE TABLE IF NOT EXISTS identity (id INTEGER PRIMARY KEY, owner TEXT NOT NULL)")
        with db:
            db.execute("INSERT OR IGNORE INTO identity VALUES (1, ?)", (uuid4().hex,))
        db.execute("BEGIN EXCLUSIVE")
        yield db.execute("SELECT owner FROM identity WHERE id=1").fetchone()[0]


# Only jobs claimed under this persistent identity can be recovered. The attempt
# token also fences publication from delayed transactions of a previous process.
async def recover(owner):
    return await repo_query("""
        UPDATE command SET
            status = IF moodle_attempt >= 3 THEN 'failed' ELSE 'new' END,
            error_message = IF moodle_attempt >= 3 THEN 'Worker restart limit reached' ELSE '' END,
            moodle_token = NONE
        WHERE app = 'open_notebook' AND name = 'embed_source' AND status = 'running'
            AND moodle_owner = $owner AND moodle_token != NONE
        RETURN id, status;
    """, {"owner": owner})


class EmbeddingService(CommandService):
    def __init__(self, owner):
        super().__init__()
        self.owner = owner

    async def execute_command(self, command_id, command_name, input_data, user_context=None):
        execute = super().execute_command
        if command_name != "open_notebook.embed_source":
            return await execute(command_id, command_name, input_data, user_context)
        job = ensure_record_id(command_id)
        token = uuid4().hex
        claimed = await repo_query("""
            UPDATE $job SET status = 'running', moodle_owner = $owner, moodle_token = $claim_token,
                moodle_attempt = (moodle_attempt ?? 0) + 1
            WHERE status = 'new' AND app = 'open_notebook' AND name = 'embed_source'
                AND args.source_id = $source
            RETURN id;
        """, {"job": job, "owner": self.owner, "claim_token": token, "source": input_data["source_id"]})
        if not claimed:
            return
        reset = active_claim.set((job, token))
        try:
            return await execute(command_id, command_name, input_data, user_context)
        finally:
            active_claim.reset(reset)

    async def update_command_result(self, command_id, status, result=None, error_message=""):
        claim = active_claim.get()
        if not claim or str(claim[0]) != str(command_id):
            return await super().update_command_result(command_id, status, result if result is not None else {}, error_message)
        if status == "running":
            return  # Already claimed atomically.
        # The publish transaction stores a minimal success receipt. Enrich it with
        # timings on a normal return, without downgrading an acknowledged publish.
        await repo_query("""
            UPDATE $job SET status = $status, result = $result, error_message = $error,
                moodle_token = NONE
            WHERE moodle_token = $claim_token AND (status = 'running' OR
                (status = 'completed' AND $status = 'completed' AND $result.success = true))
            RETURN NONE;
        """, {"job": claim[0], "claim_token": claim[1], "status": status, "result": result or {},
              "error": error_message or ""})


if __name__ == "__main__":
    import commands  # Register commands and apply the database defaults before recovery.

    with worker_identity(DATA_FOLDER) as identity:
        worker.command_service = EmbeddingService(identity)
        asyncio.run(recover(identity))
        worker.app()
