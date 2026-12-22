"""Quiz generation contract checks, run inside the prepared Open Notebook environment."""
import asyncio
import json
from unittest.mock import patch
from fastapi import HTTPException
from api import moodle_quiz_api as quiz


async def check():
    opts = quiz.QuizOptions(count=3, types=["multichoice", "truefalse", "essay"], difficulty="standard", language="fa")
    snap = quiz.Snapshot(id="transformation:quiz", revision="v1", title="Quiz", prompt="Test",
                         sharedInstructions="", modelId="model:test")
    request = quiz.QuizRequest(profileId=snap.id, revision=snap.revision, inputText="test", options=opts)
    items = [dict(qtype="truefalse", questiontext="TF", correctanswer=False),
             dict(qtype="essay", questiontext="E", rubric="R"),
             dict(qtype="multichoice", questiontext="MC", answers=[
                 dict(text="A", iscorrect=True), dict(text="B", iscorrect=False)])]
    valid = json.dumps(items)
    for value in (valid, "```JSON\n" + valid + "\n```", json.dumps({"questions": items})):
        assert json.loads(quiz.checked_quiz_text(value, opts))["questions"] == items
    for bad in ("not json", "{}", json.dumps(items[:2]), json.dumps(items[:2] + [items[0]]),
                valid.replace('"correctanswer": false', '"correctanswer": "false"'), valid.replace('"iscorrect": true', '"iscorrect": false')):
        with patch.object(quiz.graph, "ainvoke", side_effect=[{"output": bad}, {"output": valid}]) as call:
            result = await quiz.generate_checked_quiz(request, snap, "test")
            assert json.loads(result)["questions"] == items and call.await_count == 2
    with patch.object(quiz.graph, "ainvoke", return_value={"output": "{}"}) as call:
        try:
            await quiz.generate_checked_quiz(request, snap, "test")
        except HTTPException as error:
            assert error.status_code == 502 and call.await_count == 2
        else:
            raise AssertionError("invalid quiz accepted")
    print("quiz recovery checks passed")


if __name__ == "__main__":
    asyncio.run(check())
