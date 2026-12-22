"""Run with the prepared Open Notebook environment, from the application root."""
import asyncio
import json
from types import SimpleNamespace
from unittest.mock import AsyncMock, patch

from langchain_core.messages import AIMessage
from api.moodle_assistant_api import matching_source_excerpts
from open_notebook.graphs import transformation as graph
from open_notebook.exceptions import IncompleteGenerationError


async def check():
    sentence = "برای تحلیل مدار باید ابتدا معادلات مناسب آن را انتخاب کنیم."
    part = dict(text=sentence, page=0, paragraph=1, key="source:a")
    result = matching_source_excerpts(SimpleNamespace(question="تحلیل مدار و روش‌های آن"), [part])
    assert result and result["citations"][0]["quote"] in sentence
    assert not matching_source_excerpts(SimpleNamespace(question="تاریخ موسیقی"), [part])
    for tool, draft in [
        ("flashcards", {"cards": [dict(question="What?", answer="Equations", explanation="Select equations.",
                                      segment=1, quote=sentence)]}),
        ("mind_map", {"branches": [dict(label="Equations", segment=1, quote=sentence)]}),
    ]:
        profile = graph.Transformation(id="transformation:moodle_" + tool, name=tool, title=tool,
                                       description="", prompt="Study", apply_default=False)
        state = dict(input_text=sentence, transformation=profile, default_instructions="")
        good = AIMessage(content=json.dumps(dict(title="Study", **draft)))
        for first in [AIMessage(content="partial", response_metadata={"finish_reason": "length"}),
                      AIMessage(content="{}")]:
            chain = AsyncMock()
            chain.ainvoke.side_effect = [first, good]
            with patch.object(graph, "provision_langchain_model", return_value=chain):
                output = await graph.run_transformation(state, {})
                assert sentence in output["output"] and chain.ainvoke.await_count == 2
                chain.ainvoke.side_effect = [first, first]
                try:
                    await graph.run_transformation(state, {})
                except IncompleteGenerationError:
                    assert chain.ainvoke.await_count == 4
                else:
                    raise AssertionError("Invalid replacement was accepted")
        print(tool, "recovery and rejection passed")


if __name__ == "__main__":
    asyncio.run(check())
