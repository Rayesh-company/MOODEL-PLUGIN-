"""Verify the source embedding command against a real SurrealDB transaction."""
import asyncio
import os
import sys
import unittest
from contextlib import asynccontextmanager
from pathlib import Path
from unittest.mock import patch

export = Path(sys.argv.pop(1)).resolve()
os.chdir(export)
sys.path.insert(0, str(export))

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
