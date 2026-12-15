"""Verify the source embedding command against a real SurrealDB transaction."""
import asyncio
import os
import sqlite3
from tempfile import TemporaryDirectory
import sys
import unittest
from contextlib import asynccontextmanager
from pathlib import Path
from unittest.mock import patch

export = Path(sys.argv.pop(1)).resolve()
os.chdir(export)
sys.path.insert(0, str(export))

import moodle_worker as recovery
from surrealdb import AsyncSurreal

from commands import embedding_commands as worker
from open_notebook.database import moodle_source_embedding as publish, repository

SOURCE = "source:lesson"
TEXT = "The original electronics example explains the current in a Zener circuit."
OLD = {"content": "Previous complete vector", "order": 0, "embedding": [1.0, 0.0]}


class SourceEmbeddingTests(unittest.IsolatedAsyncioTestCase):
    async def asyncSetUp(self):
        self.db = AsyncSurreal("mem://")
        await self.db.use("moodle", "embedding")
        original = (export / "open_notebook/database/migrations/1.surrealql").read_text(encoding="utf-8")
        stage = (export / "open_notebook/database/migrations/34.surrealql").read_text(encoding="utf-8")
        for statements in (
            original.split("DEFINE TABLE IF NOT EXISTS source_insight")[0],
            stage,
            "CREATE source:lesson SET full_text = $text, title = 'Electronics'; "
            "CREATE source_embedding SET source = source:lesson, content = $content, "
            "  order = $order, embedding = $embedding;",
        ):
            results = (await self.db.query_raw(statements, {"text": TEXT, **OLD}))["result"]
            self.assertTrue(all(result["status"] == "OK" for result in results), results)

        @asynccontextmanager
        async def connection():
            yield self.db

        self.addCleanup(patch.stopall)
        patch.object(repository, "db_connection", connection).start()
        patch.object(publish, "db_connection", connection).start()

    async def asyncTearDown(self):
        await self.db.close()

    async def visible(self):
        return await self.db.query("SELECT content, order, embedding FROM source_embedding ORDER BY order")

    async def check_stage_empty(self):
        self.assertEqual(await self.db.query("SELECT id FROM moodle_embedding_stage"), [])

    async def create_job(self):
        await self.db.query("""CREATE command:refresh SET app = 'open_notebook',
            name = 'embed_source', args = {source_id: 'source:lesson'}, status = 'new'""")
        return ("command:refresh", "open_notebook.embed_source", {"source_id": SOURCE})

    async def state(self):
        return (await self.db.query("SELECT * FROM command:refresh"))[0]

    async def test_crash_before_commit_requeues_only_matching_owner(self):
        args = await self.create_job()
        service = recovery.EmbeddingService("first")
        with patch.object(recovery.CommandService, "execute_command", side_effect=asyncio.CancelledError):
            with self.assertRaises(asyncio.CancelledError):
                await service.execute_command(*args)
        self.assertEqual(await self.visible(), [OLD])
        self.assertEqual(await recovery.recover("second"), [])
        self.assertEqual((await self.state())["status"], "running")
        await recovery.recover("first")
        self.assertEqual((await self.state())["status"], "new")
        with (patch.object(worker, "chunk_text", return_value=[TEXT]),
              patch.object(worker, "generate_embeddings", return_value=[[0.0, 1.0]]) as provider):
            await service.execute_command(*args)
            await service.execute_command(*args)
            provider.assert_awaited_once()
        job = await self.state()
        self.assertEqual(job["status"], "completed")
        self.assertTrue(job["result"]["success"])
        self.assertEqual(job["moodle_attempt"], 2)
        self.assertEqual((await self.visible())[0]["content"], TEXT)
        await self.check_stage_empty()

    async def test_crash_after_commit_keeps_receipt_and_skips_provider(self):
        args = await self.create_job()
        service = recovery.EmbeddingService("first")
        async def stop_after_commit(command_id, status, *rest):
            if status == "completed":
                raise asyncio.CancelledError
        with (patch.object(worker, "chunk_text", return_value=[TEXT]),
              patch.object(worker, "generate_embeddings", return_value=[[0.0, 1.0]]) as provider,
              patch.object(service, "update_command_result", side_effect=stop_after_commit)):
            with self.assertRaises(asyncio.CancelledError):
                await service.execute_command(*args)
            self.assertEqual(await recovery.recover("first"), [])
            await service.execute_command(*args)
            provider.assert_awaited_once()
        job = await self.state()
        self.assertEqual(job["status"], "completed")
        self.assertEqual(job["result"]["chunks_created"], 1)
        self.assertEqual((await self.visible())[0]["content"], TEXT)

    async def test_stale_claim_rolls_back_whole_publish(self):
        await self.create_job()
        await self.db.query("UPDATE command:refresh SET status = 'running', moodle_token = 'newer'")
        token = publish.active_claim.set((repository.ensure_record_id("command:refresh"), "old"))
        try:
            row = dict(OLD, content=TEXT, source=repository.ensure_record_id(SOURCE))
            with self.assertRaisesRegex(RuntimeError, "rolled back"):
                await publish.replace_source_embeddings(SOURCE, TEXT, [row])
        finally:
            publish.active_claim.reset(token)
        self.assertEqual(await self.visible(), [OLD])
        self.assertEqual((await self.state())["moodle_token"], "newer")
        await self.check_stage_empty()

    async def test_repeated_host_failures_are_bounded(self):
        args = await self.create_job()
        service = recovery.EmbeddingService("first")
        with patch.object(recovery.CommandService, "execute_command", side_effect=asyncio.CancelledError):
            for expected in ("new", "new", "failed"):
                with self.assertRaises(asyncio.CancelledError):
                    await service.execute_command(*args)
                await recovery.recover("first")
                self.assertEqual((await self.state())["status"], expected)
        self.assertEqual(await self.visible(), [OLD])

    def test_worker_lock_is_exclusive_and_persistent(self):
        with TemporaryDirectory() as folder:
            with recovery.worker_identity(folder) as owner:
                with self.assertRaises(sqlite3.OperationalError), recovery.worker_identity(folder):
                    self.fail("A second worker must not requeue live jobs")
            with recovery.worker_identity(folder) as new_owner:
                self.assertEqual(new_owner, owner)

    async def test_unavailable_provider_leaves_previous_vectors(self):
        with patch.object(worker, "generate_embeddings", side_effect=RuntimeError("Provider unavailable")):
            with self.assertRaisesRegex(RuntimeError, "Provider unavailable"):
                await worker.embed_source_command(worker.EmbedSourceInput(source_id=SOURCE))
        self.assertEqual(await self.visible(), [OLD])
        await self.check_stage_empty()

    async def test_source_edit_during_provider_call_rejects_stale_vectors(self):
        async def generate(chunks, **_):
            await self.db.query("UPDATE source:lesson SET full_text = 'A different source revision'")
            return [[0.0, 1.0] for _ in chunks]

        with patch.object(worker, "generate_embeddings", side_effect=generate):
            with self.assertRaisesRegex(RuntimeError, "rolled back"):
                await worker.embed_source_command(worker.EmbedSourceInput(source_id=SOURCE))
        self.assertEqual(await self.visible(), [])
        await self.check_stage_empty()

    async def test_source_metadata_change_leaves_previous_vectors(self):
        await self.db.query("UPDATE source:lesson SET title = 'Electronics notes'")
        self.assertEqual(await self.visible(), [OLD])

    async def test_database_failure_after_delete_rolls_back_replacement(self):
        record = {"source": repository.ensure_record_id(SOURCE), "order": 0,
                  "content": TEXT, "embedding": ["non-numeric"]}
        with self.assertRaisesRegex(RuntimeError, "rolled back"):
            await publish.replace_source_embeddings(SOURCE, TEXT, [record])
        self.assertEqual(await self.visible(), [OLD])
        await self.check_stage_empty()

    async def test_success_and_retry_leave_one_complete_vector_set(self):
        records = {"first": [0.0, 1.0], "second": [0.7, 0.3]}
        with (patch.object(worker, "chunk_text", return_value=list(records)),
              patch.object(worker, "generate_embeddings", return_value=list(records.values()))):
            for _ in range(2):
                result = await worker.embed_source_command(worker.EmbedSourceInput(source_id=SOURCE))
                self.assertTrue(result.success)
                self.assertEqual(result.chunks_created, 2)
                self.assertEqual(await self.visible(), [
                    {"content": content, "order": number, "embedding": vector}
                    for number, (content, vector) in enumerate(records.items())
                ])
                await self.check_stage_empty()

    async def test_simultaneous_refreshes_do_not_mix_batches(self):
        source_id = repository.ensure_record_id(SOURCE)
        runs = [[{"source": source_id, "order": index, "content": f"{label} {index}",
                  "embedding": [1.0, 0.0]} for index in range(61)] for label in ("first", "second")]
        launches = await asyncio.gather(
            *(publish.replace_source_embeddings(SOURCE, TEXT, records) for records in runs),
            return_exceptions=True,
        )
        self.assertIn(None, launches)
        self.assertTrue(all(result is None or isinstance(result, RuntimeError) for result in launches), launches)
        visible = await self.visible()
        self.assertEqual(len(visible), 61)
        self.assertEqual([row["order"] for row in visible], list(range(61)))
        self.assertEqual(len({row["content"].split()[0] for row in visible}), 1)
        await self.check_stage_empty()


if __name__ == "__main__":
    unittest.main()
