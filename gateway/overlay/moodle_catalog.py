"""Recognize shipped Moodle profiles without reinterpreting administrator prompts."""

import re

from open_notebook.graphs.moodle_study_prompts import GUIDANCE, TASKS


# Existing courses already ran the prompt migration. Apply the same format
# constraints to new runs without overwriting a teacher's old results.
FORMATS = {
    "Simple Summary": "Give one plain-language paragraph of at most 120 words. No headings or lists. Prioritize the central idea over coverage.",
    "Dense Summary": "Use up to six short sections with ## Markdown headings. Include a worked example if supplied, keep conditions next to formulas, and limit the whole response to 650 words including citations. Cite locations in short parentheses and omit full quotations.",
    "Key Insights": "Give at most five bullet points. Pair each finding with its practical implication in two short sentences. No introduction or recap. Cite locations briefly and omit full quotations.",
    "Analyze Paper": (
        "Lead with the strongest supported conclusion. Use short ## Markdown headings for research question, "
        "design and sample, findings, and limitations. Cite the location for each key result. Distinguish "
        "explicit research gaps from your own inferences. Keep the review under 450 words. For slides or a "
        "partial source, identify the material first, analyze only what is present and group missing evidence "
        "in one sentence. Do not invent a study."
    ),
}


def builtin_name(profile):
    if getattr(profile, "quiz_profile", None):
        return None
    name = profile.name
    if name not in TASKS or profile.prompt != f"{GUIDANCE}\n\n{TASKS[name]}":
        return None
    title = {"Analyze Paper": "Paper Analysis", "Reflections": "Reflection Questions"}.get(name, name)
    return name if profile.title == title else None


def teacher_option(profile):
    fixture = (
        re.fullmatch(r"Fixture transformation \d{13}", profile.name)
        and profile.name == profile.title
        and profile.description == "Synthetic definition"
        and profile.prompt == "Summarize synthetic text."
        and not profile.quiz_profile
    )
    return not fixture and builtin_name(profile) != "Table of Contents"
