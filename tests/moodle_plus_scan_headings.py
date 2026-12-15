"""Score all 55 printed page / heading pairs against a private, line-aligned transcript."""

import argparse
import json
import re
import unicodedata
from pathlib import Path

from moodle_plus_scan_draft_benchmark import REFERENCE_ROWS


def normalize(text):
    text = unicodedata.normalize("NFC", text)
    return "".join(
        c for c in text if not c.isspace() and unicodedata.category(c) != "Cf"
    )


def heading(text):
    # Only remove the leading section ID and surrounding marks. Preserve embedded digits and symbols.
    return normalize(re.sub(r'^[\s.\d"\u200c\u200f\u200e-]+', "", text).rstrip(". "))


def distance(a, b):
    previous = list(range(len(b) + 1))
    for i, ca in enumerate(a, 1):
        current = [i]
        for j, cb in enumerate(b, 1):
            current.append(
                min(current[-1] + 1, previous[j] + 1, previous[j - 1] + (ca != cb))
            )
        previous = current
    return previous[-1]


def score(draft, labels):
    if draft.get("sha256") != "5c841fe183ced529089dd2304e4515bc40edc86014e4603d8414c59bed54c032":
        raise ValueError("Wrong scan revision")
    if draft.get("verified") is not False or any(
        p["status"] != "needs_review" for p in draft["pages"]
    ):
        raise ValueError("Expected complete unverified drafts")
    expected = {(2, "left"): [1, 4, 7, 12, 18, 21, 24, 28, 28, 34, 35, 37]}
    for side in ("right", "left"):
        expected[3, side] = [value for _, value in REFERENCE_ROWS[side]]
    if len(labels) != 55 or any(not normalize(label) for label in labels):
        raise ValueError("Provide 55 nonempty reference headings in RTL panel order")
    panels = {
        (p["pdf_page"], panel["side"]): panel.get("digit_candidates", [])
        for p in draft["pages"]
        for panel in p["panels"]
    }
    if any(rows for key, rows in panels.items() if key not in expected):
        raise ValueError("Unexpected extra numbered panel")
    chars = errors = exact = recovered = numbers = index = 0
    failed = []
    for key, values in expected.items():
        rows = panels.get(key, [])
        if len(rows) > len(values):
            raise ValueError("Unexpected additional rows")
        for i, value in enumerate(values):
            row = rows[i] if i < len(rows) else {}
            reference = normalize(labels[index])
            guess = heading(row.get("heading_candidate", ""))
            index += 1
            ok = row.get("printed_page_candidate") == value
            numbers += ok
            recovered += bool(guess)
            chars += len(reference)
            errors += distance(reference, guess)
            if ok and guess == reference:
                exact += 1
            else:
                failed.append(index)
    return dict(
        rows=index,
        numbers=numbers,
        headings=recovered,
        exact_pairs=exact,
        errors=errors,
        characters=chars,
        normalized_cer=errors / chars,
        failed_rows=failed,
    )


if __name__ == "__main__":
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument("draft", type=Path)
    cli.add_argument("labels", type=Path)
    args = cli.parse_args()
    result = score(
        json.loads(args.draft.read_text(encoding="utf-8-sig")),
        args.labels.read_text(encoding="utf-8-sig").splitlines(),
    )
    print(json.dumps(result))
    if result["failed_rows"]:
        raise SystemExit(1)
