"""Benchmark a local vision model on independently transcribed numeric cells."""

import argparse
import base64
import hashlib
import io
import json
import sys
import time
from contextlib import closing
from pathlib import Path

import pypdfium2 as pdfium
import requests
from PIL import Image, ImageDraw

from moodle_plus_scan_draft_benchmark import REFERENCE_ROWS

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "gateway"))
from moodle_pdf_ocr_draft import page_panels, render

SCHEMA = {"type": "object", "required": ["rows"], "properties": {"rows": {"type": "array", "items": {
    "type": "object", "required": ["item", "value"], "properties": {
        "item": {"type": "integer"}, "value": {"type": ["integer", "null"]},
    }, "additionalProperties": False}}}, "additionalProperties": False}


def contact_sheet(image, box, rows):
    # Crop the printed number column. The image contains no synthetic digits.
    x1, _, x2, _ = box
    number_x = x1 + int(.13 * (x2 - x1))
    sheet = Image.new("RGB", (410, len(rows) * 112 + 20), "white")
    draw = ImageDraw.Draw(sheet)
    for i, (y, _) in enumerate(rows):
        top = int((y - 10) / 1391 * image.height)
        bottom = int((y + 15) / 1391 * image.height)
        with image.crop((x1, top, number_x, bottom)) as cell:
            cell.thumbnail((300, 100))
            scale = min(300 / cell.width, 100 / cell.height)
            displayed = cell.resize((int(cell.width * scale), int(cell.height * scale)))
            sheet.paste(displayed, ((410 - displayed.width) // 2, 8 + i * 112))
        draw.line((0, (i + 1) * 112, 409, (i + 1) * 112), fill="gray")
    with io.BytesIO() as data:
        sheet.save(data, format="PNG")
        return base64.b64encode(data.getvalue()).decode()


def qualification(pdf, port, path):
    with pdf.open("rb") as stream:
        digest = hashlib.file_digest(stream, "sha256").hexdigest()
    api = f"http://127.0.0.1:{port}/api"
    session = requests.Session()
    session.trust_env = False
    model = "qwen2.5vl:3b"
    response = session.get(api + "/tags", timeout=10)
    response.raise_for_status()
    found = next((x for x in response.json()["models"] if x.get("name") == model), None)
    if found is None:
        raise RuntimeError(f"The local {model} model is not installed")
    run = {"source_sha256": digest, "pdf_page": 3, "model": model, "model_digest": found["digest"],
           "verified_for_publication": False, "cases": [], "batches": []}
    with closing(pdfium.PdfDocument(pdf)) as doc, closing(doc[2]) as page, render(page) as image:
        for side, box in page_panels(image, rtl=True):
            rows = REFERENCE_ROWS[side]
            for first in range(0, len(rows), 7):
                group = rows[first:first + 7]
                start = time.monotonic()
                response = session.post(api + "/chat", json={
                    "model": model, "format": SCHEMA, "stream": False, "keep_alive": "5m",
                    "options": {"temperature": 0, "num_ctx": 4096, "num_predict": 320},
                    "messages": [{"role": "user", "images": [contact_sheet(image, box, group)],
                                  "content": f"This sheet contains {len(group)} rows, each with a Persian printed number. "
                                      "Read each number from the first row at the top to the last row at the bottom. "
                                      "Ignore dotted leaders. Convert visible Persian digits to integers. "
                                      "Return one entry for each row in order. The item is its ordinal in the image "
                                      "starting at 1. The value is the printed number, or null if illegible."}]
                }, timeout=85)
                response.raise_for_status()
                result = response.json()
                cells = json.loads(result["message"]["content"])["rows"]
                run["batches"].append({"side": side, "first_row": first + 1, "returned_cells": cells})
                predictions = {cell["item"]: cell["value"] for cell in cells}
                for index, (_, expected) in enumerate(group, first + 1):
                    run["cases"].append({"side": side, "row": index, "expected": expected,
                                         "prediction": predictions.get(index - first)})
                run["correct"] = sum(row["expected"] == row["prediction"] for row in run["cases"])
                run["detected"] = sum(row["prediction"] is not None for row in run["cases"])
                run["last_batch_seconds"] = round(time.monotonic() - start, 2)
                path.write_text(json.dumps(run, ensure_ascii=False, indent=2), encoding="utf-8")
                print(json.dumps({"side": side, "processed": len(run["cases"]), "correct": run["correct"],
                                  "seconds": run["last_batch_seconds"]}), flush=True)
    return run


if __name__ == "__main__":
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument("pdf", type=Path)
    cli.add_argument("output", type=Path)
    cli.add_argument("--port", type=int, default=11534)
    args = cli.parse_args()
    qualification(args.pdf, args.port, args.output)
