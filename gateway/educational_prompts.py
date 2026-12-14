"""Build a reversible upgrade for the six untouched Open Notebook prompts."""

import json
import re
from pathlib import Path

from overlay.moodle_study_prompts import GUIDANCE, TASKS


def install_prompt_migration(migrations: Path) -> None:
    # Match the whitespace stored by AsyncMigration.from_file for the pinned seed.
    lines = (migrations / "5.surrealql").read_text(encoding="utf-8").splitlines()
    seed = " ".join(line.strip() for line in lines if line.strip() and not line.strip().startswith("--"))
    profiles = re.findall(
        r'name: "([^"]+)", title: "([^"]+)", description: "[^"]+", prompt:"([^"]+)", apply_default:',
        seed,
    )
    if len(profiles) != len(TASKS) or {name for name, _, _ in profiles} != TASKS.keys():
        raise ValueError("Pinned Transformation catalog changed. Review educational prompts.")

    def update(name: str, title: str, before: str, after: str) -> str:
        return (
            f"UPDATE transformation SET prompt = {json.dumps(after)} "
            f"WHERE name = {json.dumps(name)} AND title = {json.dumps(title)} "
            f"AND prompt = {json.dumps(before)} AND (quiz_profile IS NONE OR quiz_profile IS NULL);"
        )

    upgrades = []
    rollbacks = []
    for name, title, original in profiles:
        revised = f"{GUIDANCE}\n\n{TASKS[name]}"
        upgrades.append(update(name, title, original, revised))
        rollbacks.append(update(name, title, revised, original))
    for filename, statements in (("31.surrealql", upgrades), ("31_down.surrealql", rollbacks)):
        (migrations / filename).write_text("\n".join(statements) + "\n", encoding="utf-8")
