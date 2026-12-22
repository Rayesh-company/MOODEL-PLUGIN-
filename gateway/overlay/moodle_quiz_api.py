"""Use the existing Open Notebook Transformation graph for a protected Quiz Draft."""

import json

from fastapi import APIRouter, HTTPException, Path, Query
from pydantic import BaseModel, Field

from open_notebook.ai.models import Model, model_manager
from open_notebook.database.repository import ensure_record_id, repo_query
from open_notebook.domain.moodle_quiz_profile import QuizOptions
from open_notebook.domain.notebook import Source
from open_notebook.domain.transformation import DefaultPrompts, Transformation
from loguru import logger
from open_notebook.exceptions import IncompleteGenerationError, NotFoundError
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
    text = await generate_checked_quiz(request, snapshot, instructions)
    return {"text": text, "snapshot": snapshot.model_dump()}


def checked_quiz_text(text: str, options: QuizOptions) -> str:
    """Canonical JSON for the gateway. Never invent or discard answers."""
    value = text.strip()
    if value.startswith("```") and value.endswith("```"):
        value = value[3:-3].strip()
        if value[:4].lower() == "json":
            value = value[4:].strip()
    data = json.loads(value)
    questions = data.get("questions") if isinstance(data, dict) else data
    if not isinstance(questions, list) or len(questions) != options.count:
        raise ValueError("count")
    if any(not isinstance(q, dict) or q.get("qtype") not in options.types for q in questions):
        raise ValueError("unknown_type")
    if {q["qtype"] for q in questions} != set(options.types):
        raise ValueError("missing_type")
    for q in questions:
        if not isinstance(q.get("questiontext"), str) or not q["questiontext"].strip():
            raise ValueError("questiontext")
        if q["qtype"] == "multichoice":
            answers = q.get("answers")
            if (not isinstance(answers, list) or not 2 <= len(answers) <= 8
                    or any(not isinstance(a, dict) or not isinstance(a.get("iscorrect"), bool)
                           or not isinstance(a.get("text"), str) or not a["text"].strip() for a in answers)
                    or sum(a["iscorrect"] for a in answers) != 1):
                raise ValueError("multichoice")
        if q["qtype"] == "truefalse" and not isinstance(q.get("correctanswer"), bool):
            raise ValueError("truefalse")
        if q["qtype"] == "essay" and (not isinstance(q.get("rubric"), str) or not q["rubric"].strip()):
            raise ValueError("essay")
    return json.dumps({"questions": questions}, ensure_ascii=False, allow_nan=False)


async def generate_checked_quiz(request, snapshot, instructions):
    options = request.options
    instructions += (
        "\nUse exact qtype strings. Include each of these at least once: "
        + ", ".join(options.types) + f". Total questions: {options.count}."
        " Use plain Unicode math (Ω, ×, ²) instead of LaTeX. No backslashes or Markdown."
        " Use true and false as JSON booleans. Return only the JSON object."
    )
    for attempt in range(2):
        transformation = Transformation(name="moodle-quiz", title=snapshot.title, description="", prompt=instructions,
                                        apply_default=False, model_id=snapshot.modelId)
        try:
            generated = await graph.ainvoke({"input_text": request.inputText, "transformation": transformation,
                                            "default_instructions": snapshot.sharedInstructions},
                                           config={"configurable": {"model_id": snapshot.modelId}})
        except IncompleteGenerationError:
            reason = "truncated"
        else:
            try:
                return checked_quiz_text(generated["output"], options)
            except json.JSONDecodeError:
                reason = "invalid_json"
            except ValueError as exc:
                reason = str(exc) if str(exc) in {"count", "unknown_type", "missing_type", "questiontext",
                                                   "multichoice", "truefalse", "essay"} else "invalid_fields"
        logger.warning("Quiz draft validation failed: {} (attempt {})", reason, attempt + 1)
        if attempt:
            raise HTTPException(502, "Quiz model returned an incomplete or invalid draft")
        instructions += (f"\nPrevious draft failed validation ({reason}). Write a compact replacement."
                         " Omit feedback. Keep every required field, count, language and type.")
