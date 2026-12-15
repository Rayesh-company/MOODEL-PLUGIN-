"""Stage source embeddings in bounded batches and replace the searchable set atomically."""

import asyncio
from datetime import datetime, timezone
from hashlib import sha256
from uuid import uuid4

from loguru import logger

from open_notebook.database.repository import db_connection, ensure_record_id, repo_query

TABLE = "moodle_embedding_stage"
BATCH_SIZE = 50
PUBLISH = """
BEGIN TRANSACTION;
LET $current = (SELECT VALUE full_text FROM ONLY $source_id);
IF $current = NONE OR crypto::sha256($current) != $text_hash {
    THROW 'Source text changed during embedding';
};
LET $replacement = (SELECT source, order, content, embedding FROM moodle_embedding_stage
    WHERE generation = $generation AND source = $source_id);
IF array::len($replacement) != $count { THROW 'Source embedding stage is incomplete'; };
-- Write the parent record so concurrent source updates and vector publishes conflict.
UPDATE $source_id SET embedding_generation = $generation RETURN NONE;
DELETE source_embedding WHERE source = $source_id RETURN NONE;
INSERT INTO source_embedding $replacement RETURN NONE;
DELETE moodle_embedding_stage WHERE generation = $generation RETURN NONE;
COMMIT TRANSACTION;
"""


async def replace_source_embeddings(source, text, records):
    if not records:
        raise ValueError("A source embedding replacement must contain vectors")
    generation = uuid4().hex
    source_id = ensure_record_id(source)
    created = datetime.now(timezone.utc)
    params = {"source_id": source_id, "text_hash": sha256(text.encode("utf-8")).hexdigest(),
              "generation": generation, "count": len(records)}
    await repo_query(f"DELETE {TABLE} WHERE created < time::now() - 1d RETURN NONE;")
    try:
        # Bound each RPC and avoid returning the uploaded vector payloads.
        for offset in range(0, len(records), BATCH_SIZE):
            batch = [dict(item, generation=generation, created=created)
                     for item in records[offset:offset + BATCH_SIZE]]
            await repo_query(f"INSERT INTO {TABLE} $batch RETURN NONE;", {"batch": batch})
        async with db_connection() as connection:
            steps = (await connection.query_raw(PUBLISH, params))["result"]
        errors = [step["result"] for step in steps if step["status"] != "OK"]
        if errors:
            raise RuntimeError(f"Source embedding replacement rolled back: {errors[-1]}")
    except (Exception, asyncio.CancelledError):
        try:
            await repo_query(f"DELETE {TABLE} WHERE generation = $generation RETURN NONE;",
                             {"generation": generation})
        except Exception:
            logger.warning("Could not clear the abandoned source embedding stage")
        raise
