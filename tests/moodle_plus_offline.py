"""Run with the Open Notebook Python environment, FFmpeg and Playwright installed.
Usage: python tests/moodle_plus_offline.py PATH_TO_PREPARED_OPEN_NOTEBOOK
Set MP_BROWSER_PYTHON if Playwright uses a separate Python environment.
The optional frontend tests run when frontend/node_modules has been installed.
"""
import os
from pathlib import Path
import shutil
import subprocess
import sys

tests = Path(__file__).resolve().parent
export = Path(sys.argv[1]).resolve()
if not (export / "open_notebook/utils/moodle_source_media.py").exists():
    raise SystemExit("Pass the export created by gateway/prepare_open_notebook.py")
env = dict(os.environ, LOGURU_LEVEL="ERROR", HF_HUB_OFFLINE="1", PYTHONDONTWRITEBYTECODE="1")
for name in ("upload_recovery", "source_embeddings", "assistant", "audio", "guide"):
    args = [] if name in {"audio", "guide"} else [str(export)]
    print("Checking", name, flush=True)
    python = env.get("MP_BROWSER_PYTHON", sys.executable) if not args else sys.executable
    subprocess.run([python, str(tests / f"moodle_plus_{name}.py"), *args], env=env, check=True)

front = export / "frontend"
if (front / "node_modules").is_dir():
    env["MOODLE_PLUS_PREFIX"] = "/moodle-plus/courses/3"
    subprocess.run([shutil.which("npm.cmd" if os.name == "nt" else "npm"), "run", "test", "--",
                    "upload-proxy.test.ts", "MoodleQuiz.test.tsx", "MoodleFiles.test.tsx", "search/page.test.tsx"],
                   cwd=front, env=env, check=True)
else:
    print("Frontend suite skipped. Install the frontend dependencies to include it.")
