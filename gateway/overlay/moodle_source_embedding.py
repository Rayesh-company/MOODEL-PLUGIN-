"""Stage source embeddings in bounded batches and replace the searchable set atomically."""

import asyncio
from contextvars import ContextVar
from datetime import datetime, timezone
from hashlib import sha256
from uuid import uuid4

from loguru import logger

from open_notebook.database.repository import db_connection, ensure_record_id, repo_query

TABLE = "moodle_embedding_stage"
BATCH_SIZE = 50
active_claim = ContextVar("active_embedding_claim", default=None)
# Store the success receipt in the same transaction as the vectors. A worker
# dying after COMMIT can never leave that generation waiting to be recomputed.
ACKNOWLEDGE = """
LET $accepted = (UPDATE $job SET status = 'completed', result = {
    success: true, chunks_created: $count, source_id: <string>$source_id, command_id: <string>$job
} WHERE status = 'running' AND moodle_token = $claim_token AND args.source_id = <string>$source_id RETURN id);
IF array::len($accepted) != 1 { THROW 'Embedding claim is no longer current'; };
"""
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


async def commit_vectors(connection, query, params):
    """Allow slow atomic swaps without changing timeouts for ordinary queries."""
    from surrealdb.connections.async_http import AsyncHttpSurrealConnection

    # Publishing also updates the full-text index. Large textbooks can exceed
    # three minutes even after all embedding batches have been staged.
    # Allow for slower shared servers while keeping a bounded deadline.
    timeout = min(3600, max(180, params["count"] * 2))
    async with asyncio.timeout(timeout):
        if not isinstance(connection, AsyncHttpSurrealConnection):
            return await connection.query_raw(query, params)
        # The pinned HTTP driver hardcodes 30 seconds. Keep the driver's typed
        # CBOR parameters and the authenticated connection's exact DB scope.
        import aiohttp
        from surrealdb.data.cbor import decode
        from surrealdb.request_message.message import RequestMessage
        from surrealdb.request_message.methods import RequestMethod

        message = RequestMessage(RequestMethod.QUERY, query=query, params=params)
        headers = {"Accept": "application/cbor", "Content-Type": "application/cbor",
                   "Authorization": f"Bearer {connection.token}",
                   "Surreal-NS": connection.namespace, "Surreal-DB": connection.database}
        async with aiohttp.ClientSession(timeout=aiohttp.ClientTimeout(total=timeout, connect=10)) as client:
            async with client.post(f"{connection.url.raw_url}/rpc", headers=headers,
                                   data=message.WS_CBOR_DESCRIPTOR, allow_redirects=False) as response:
                response.raise_for_status()
                result = decode(await response.read())
                if "error" in result or not result.get("result"):
                    raise RuntimeError("Embedding publication returned no transaction receipt")
                return result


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
            query = PUBLISH
            if claim := active_claim.get():
                params.update(job=claim[0], claim_token=claim[1])
                query = PUBLISH.replace("COMMIT TRANSACTION;", ACKNOWLEDGE + "COMMIT TRANSACTION;")
            steps = (await commit_vectors(connection, query, params))["result"]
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
