"""Score PaddleOCR's local ONNX recognizer on the scan's numbered cells."""

import argparse
import hashlib
import json
import sys
import time
from contextlib import closing
from pathlib import Path

import numpy as np
import onnxruntime as ort
import pypdfium2 as pdfium
import yaml
from PIL import Image, ImageOps

from moodle_plus_scan_draft_benchmark import REFERENCE_ROWS

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "gateway"))
from moodle_pdf_ocr_draft import page_panels, render


def glyph_cell(image, box, y):
    x1, _, x2, _ = box
    top = int((y - 11) / 1391 * image.height)
    bottom = int((y + 15) / 1391 * image.height)
    with image.crop((x1, top, x1 + int(.13 * (x2-x1)), bottom)) as crop:
        dark = np.asarray(crop) < 165
        # The printed page number sits left of the dotted leader. Ignore
        # intermittent columns with only a few ink pixels.
        ink_columns = np.where(dark.sum(axis=0) >= max(2, crop.height // 16))[0]
        if not len(ink_columns):
            return None
        bounds = np.split(ink_columns, np.where(np.diff(ink_columns) > max(8, crop.height // 4))[0] + 1)
        number = next((region for region in bounds if len(region) >= 5), None)
        if number is None:
            return None
        low, high = max(0, number[0] - 4), min(crop.width, number[-1] + 6)
        cropped_ink = dark[:, low:high]
        ys = np.where(cropped_ink.any(axis=1))[0]
        return ImageOps.expand(crop.crop((low, max(0, ys[0] - 4), high, min(crop.height, ys[-1] + 6))), border=6, fill=255)


def recognize(cell, session, dictionary):
    if cell is None:
        return None, "", 0
    inputs = session.get_inputs()[0]
    _, _, height, fixed_width = inputs.shape
    height = height if isinstance(height, int) else 48
    width = max(1, round(cell.width * height / cell.height))
    limit = fixed_width if isinstance(fixed_width, int) else max(64, width)
    width = min(width, limit)
    canvas = np.zeros((3, height, limit), dtype=np.float32)
    pixels = np.asarray(cell.resize((width, height), Image.Resampling.BICUBIC), dtype=np.float32) / 127.5 - 1
    canvas[:, :, :width] = pixels
    output = session.run(None, {inputs.name: canvas[None]})[0][0]
    choices = output.argmax(axis=1)
    # Index zero is the CTC blank. Successive duplicate labels are collapsed.
    kept = [i for i, index in enumerate(choices) if index and (i == 0 or choices[i-1] != index)]
    text = "".join(dictionary[choices[i] - 1] if choices[i] <= len(dictionary) else " " for i in kept).strip()
    confidence = min((float(output[i, choices[i]]) for i in kept), default=0.0)
    return int(text) if text.isdecimal() else None, text, round(confidence, 4)


def run(pdf, model_dir, output):
    model_path = model_dir / "inference.onnx"
    config = yaml.safe_load((model_dir / "inference.yml").read_text(encoding="utf-8"))
    dictionary = config["PostProcess"]["character_dict"]
    options = ort.SessionOptions()
    options.intra_op_num_threads = 2
    session = ort.InferenceSession(str(model_path), options, providers=["CPUExecutionProvider"])
    report = {"model_sha256": hashlib.sha256(model_path.read_bytes()).hexdigest(),
              "pdf_sha256": hashlib.sha256(pdf.read_bytes()).hexdigest(), "pdf_page": 3,
              "verified_for_publication": False, "cases": []}
    start = time.monotonic()
    with closing(pdfium.PdfDocument(pdf)) as doc, closing(doc[2]) as page, render(page) as image:
        for side, box in page_panels(image, rtl=True):
            for row, (position, expected) in enumerate(REFERENCE_ROWS[side], 1):
                cell = glyph_cell(image, box, position)
                try:
                    value, raw, confidence = recognize(cell, session, dictionary)
                finally:
                    if cell:
                        cell.close()
                report["cases"].append({"side": side, "row": row, "expected": expected,
                                        "prediction": value, "raw": raw, "confidence": confidence})
    report["correct"] = sum(row["expected"] == row["prediction"] for row in report["cases"])
    report["detected"] = sum(row["prediction"] is not None for row in report["cases"])
    report["seconds"] = round(time.monotonic() - start, 2)
    output.write_text(json.dumps(report, ensure_ascii=False, indent=2), encoding="utf-8")
    print(json.dumps({key: value for key, value in report.items() if key != "cases"}, ensure_ascii=False))


if __name__ == "__main__":
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument("pdf", type=Path)
    cli.add_argument("model_directory", type=Path)
    cli.add_argument("output", type=Path)
    args = cli.parse_args()
    run(args.pdf, args.model_directory, args.output)
