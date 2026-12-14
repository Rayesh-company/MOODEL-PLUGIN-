"""Use the existing Open Notebook Transformation graph for a protected Quiz Draft."""

import json

from fastapi import APIRouter, HTTPException, Path, Query
from pydantic import BaseModel, Field

from open_notebook.ai.models import Model, model_manager
from open_notebook.database.repository import ensure_record_id, repo_query
from open_notebook.domain.moodle_quiz_profile import QuizOptions
from open_notebook.domain.notebook import Source
from open_notebook.domain.transformation import DefaultPrompts, Transformation
from open_notebook.exceptions import NotFoundError
from open_notebook.graphs.transformation import graph
from open_notebook.utils.moodle_pdf import source_input


router = APIRouter(prefix="/moodle-internal/quiz", include_in_schema=False)
SCHEMA_INSTRUCTIONS = """
Return a JSON object with a questions array and no other text. Use only facts supported by the source.
Every question has qtype, questiontext, and optional generalfeedback. Use plain text in each string.
Write self-contained questions. Omit source IDs, citation markers, file names and page or slide
references from all quiz text, including feedback. Keep numbers needed to solve the problem.
For multichoice, include answers, an array of 2 to 8 objects each with text and boolean iscorrect. Mark exactly one correct.
For truefalse, include boolean correctanswer. For shortanswer, include acceptedanswers, an array of 1 to 8 strings.
For essay, include a rubric string for the grader. For match, include pairs, 3 to 8 objects with question and answer strings.
For ordering, include items, an array of 3 to 8 distinct strings in correct order.
Use only the requested types and include at least one of each. Produce exactly the requested count and language.
""".strip()


class Snapshot(BaseModel):
    id: str = Field(pattern=r"^transformation:[A-Za-z0-9_-]+$")
    revision: str = Field(min_length=1, max_length=128)
    title: str = Field(min_length=1, max_length=255)
    prompt: str = Field(max_length=32000)
    sharedInstructions: str = Field(max_length=32000)
    modelId: str = Field(pattern=r"^model:[A-Za-z0-9_-]+$")


class QuizRequest(BaseModel):
    profileId: str = Field(pattern=r"^transformation:[A-Za-z0-9_-]+$")
    revision: str = Field(min_length=1, max_length=128)
    inputText: str = Field(min_length=1, max_length=262144)
    options: QuizOptions
    snapshot: Snapshot | None = None
    previousQuestion: str | None = Field(default=None, max_length=4000)


@router.get("/source/{source_id}")
async def quiz_source(source_id: str = Path(pattern=r"^source:[a-zA-Z0-9_-]+$"),
                      notebook: str = Query(pattern=r"^notebook:[a-zA-Z0-9_-]+$")):
    # A proof recheck should not mark the source as recently viewed.
    references = await repo_query("SELECT id FROM reference WHERE in=$source AND out=$notebook LIMIT 1", {
        "source": ensure_record_id(source_id), "notebook": ensure_record_id(notebook),
    })
    if not references:
        raise HTTPException(404)
    try:
        source = await Source.get(source_id)
    except NotFoundError as error:
        raise HTTPException(404) from error
    if not source or not source.full_text or not source.full_text.strip():
        raise HTTPException(404)
    try:
        text = source_input(source)
    except ValueError as error:
        raise HTTPException(409) from error
    if len(text.encode()) > 262144:
        raise HTTPException(413)
    result = {"id": source_id, "title": source.title, "full_text": text}
    if index := getattr(getattr(source, "asset", None), "moodle_pdf", None):
        result["pdfRevision"] = index["revision"]
    return result


async def current_profile(request):
    definition = await Transformation.get(request.profileId)
    if str(definition.updated) != request.revision or not definition.quiz_profile:
        raise HTTPException(409)
    if not definition.quiz_profile.allows(request.options):
        raise HTTPException(422)
    defaults = await model_manager.get_defaults()
    model = definition.model_id or defaults.default_transformation_model or defaults.default_chat_model
    if not model:
        raise HTTPException(422)
    shared = await DefaultPrompts.get_instance(force_reload=True)
    return Snapshot(id=request.profileId, revision=request.revision, title=definition.title, prompt=definition.prompt,
                    sharedInstructions=shared.transformation_instructions or "", modelId=str(model))


@router.post("/execute")
async def quiz_execute(request: QuizRequest):
    try:
        snapshot = request.snapshot or await current_profile(request)
        if snapshot.id != request.profileId or snapshot.revision != request.revision:
            raise HTTPException(409)
        model = await Model.get(snapshot.modelId)
        if model.type != "language":
            raise HTTPException(422)
    except NotFoundError as error:
        raise HTTPException(404) from error
    instructions = f"{snapshot.prompt}\n\n{SCHEMA_INSTRUCTIONS}\n\nRun settings:\n{request.options.model_dump_json()}"
    if request.previousQuestion:
        instructions += f"\nReplace this question with a distinct one: {json.dumps(request.previousQuestion, ensure_ascii=False)}"
    transformation = Transformation(name="moodle-quiz", title=snapshot.title, description="", prompt=instructions,
                                    apply_default=False, model_id=snapshot.modelId)
    generated = await graph.ainvoke({"input_text": request.inputText, "transformation": transformation,
                                    "default_instructions": snapshot.sharedInstructions},
                                   config={"configurable": {"model_id": snapshot.modelId}})
    return {"text": generated["output"], "snapshot": snapshot.model_dump()}
