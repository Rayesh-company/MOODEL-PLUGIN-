# PDF extraction and Moodle Assistant regression plan

Use the [local Gemma 2 test instructions](moodle-plus-assistant-local-tests.md) for a repeatable learner replay without paid API requests.

## Run the regression suite

From the repository root, use the Python environment of the exported application and a local Docker context. Keep the fixture files outside Git. Set `$export` to the current application export, `$incidentPdf` to the unchanged 100-page attachment, `$workspace` to the parent of `audit-checkouts` containing the two Persian holdouts, and `$largePdf` to the 500-page reference described below. The local `moodleplus-entry-web` container must contain the 200-page streaming fixture. Install Node and fetch the history containing commit `2eba286`.

```powershell
python tests/moodle_plus_pdf_regression.py "$export" "$incidentPdf" "$workspace" "$largePdf" > "$report"
if ($LASTEXITCODE) { throw "PDF regression failed. Inspect stderr before release." }
```

Set `$report` to a new private JSON path before each run. Run this command after changes to extraction, page selection, source embeddings or the Assistant. It rejects stale copies of the seven shared Python modules, checks them again after the run and obtains the baseline worker from Git. It runs gateway, parser, Assistant, embedding transaction, incident PDF, independent holdout, streaming and 500-page tests. It uses local fixtures and mocks for inference. Python subprocesses reject non-loopback TCP connections. The report includes module digests, durations and extraction metrics.

The model and Moodle learner replays are separate checks. Run both the electronics and FA94 profiles in the isolated local setup. Check access before and after withdrawal and keep the JSONL evidence private. A passing extraction report alone cannot verify generated answers.

The original attachment can also be benchmarked directly from an authorized local copy. The test checks its SHA-1 and creates a fresh page cache before timing extraction. Omit `--pdf` to read the same attachment from the Moodle fixture.

```powershell
python -c "import pathlib,subprocess,sys; pathlib.Path(sys.argv[1]).write_bytes(subprocess.check_output(['git','show','2eba286:gateway/overlay/moodle_pdf_worker.py']))" "$baseline"
python tests/moodle_plus_pdf_real.py "$export" "$baseline" --pdf "$incidentPdf"
```

Set `$baseline` to a new temporary file, `$export` to the patched application export and `$incidentPdf` to the saved incident PDF. The `2eba286` worker predates the ingestion and equation fixes. The later `edd1308` baseline below isolates the equation changes.

Both input paths produced the same extraction and citation results in the local run. The current reader located text on 100 pages and produced all 31 outline citations. The older worker retained control characters on 95 pages. The current reader retained none. A single cold run took 1.00 seconds, compared with 0.56 seconds for the older worker. The cached read took 8.5 milliseconds.

This plan covers shared PDF preparation, source revision checks, indexing, assistant answers and student citations. Use the same binaries and model settings for comparable cold and warm runs. The localhost pilot uses protected streaming for teacher and student attachments up to 100 MiB and 500 pages, subject to the site's request limits.

## Fixed real inputs

| File | Identity and expected result |
|---|---|
| Electronics PDF used in the original conversation | SHA-1 `5e17de2c5e2b6c505ec6cd225ae3f7410b626ae1`. All 100 physical pages contribute native text. The 10 V equality and the 20 V Z2 transition are on PDF page 4. The example continues on page 5. |
| Complete electronics textbook | SHA-1 `2cbe57b7d5140dce94815e5c441a80c8aae6d99e`. All 200 physical pages must be represented. Extraction should preserve useful native text from every page and identify visual gaps. |
| FA94 Persian handout | Keep the 94-page development reference in `warm-fa/source/original.pdf`. Measure exact page references, reading order, recovered glyphs and review themes. Test both direct notebook upload and Moodle attachment. |
| Persian electronics scan | SHA-1 `cb70fd767c609621ed75bc44b7af96f7fd3840d3`. All 40 physical pages are image-only. Score OCR on reviewed crops and retain missing-region warnings until a reader qualifies. |
| Independent 500-page textbook excerpt | Prepare pages 401–420 as a priority range, then inventory all pages. Count scan-only pages and confirm that pages 1 and 500 remain addressable. |

Keep PDFs in their existing authorized storage. Save metrics, hashes and test records. Exclude credentials, unnecessary student identifiers and full model prompts.

## Run order and acceptance

1. **Parser and transport.** Run `tests/moodle_plus_pdf.py`, the gateway tests and `tests/moodle_plus_pdf_real.py <export> <previous-worker.py>`. For the incident PDF, compare reviewed symbols and values against original rendered pages. Reject wrong signs, invented values, garbled controls, changed page numbers, missing boxes and a broken legacy index. Run valid digital, damaged Unicode, RTL, ligature, mixed, scan-only, blank, encrypted, corrupt and over-limit controls. Run `tests/moodle_plus_pdf_holdout.py <export> <workspace>` against the independent Persian paper and illustrated teacher guide. Use the multi-source review test with an unreadable source to verify that an omission is disclosed. Include 499, 500 and 501 pages. Measure 100 MiB ± 1 byte through the protected streaming path separately from the legacy 12 MiB route. Run `tests/moodle_plus_pdf_stream.py <export>` for the exact acceptance and rejection boundaries, a real 200-page file, and revision mismatch. It interrupts a real 200-page file after two completed ranges and starts a fresh process against those checkpoints. Its exact-limit specimen is synthetically padded. Run the separate live Moodle gateway check for routed access, input provenance, and student denial.
2. **Extraction coverage and restart.** Run `tests/moodle_plus_assistant_ingestion.py <result.json>` on the local pilot with worker and database settings loaded. It verifies the real upload, its original page 4 equation, the versioned manifest and persisted vectors. Reuse the same result file when resuming an existing upload. Record the source-save duration from the worker log and require both legacy and compact indexes to yield the same revision, text, and coordinates. Run `tests/moodle_plus_pdf_cold_benchmark.py <export> <FA94 PDF> <output.ndjson>` to measure 40 fresh native worker processes with matching manifests. Measure upload and model stages separately through the live notebook benchmark. Compare isolated range output with the shared manifest. Keep original page numbers across ranges. Stop preparation after verified range commits, restart, and confirm completed ranges need no replay. Simulate a slow page, requests for overlapping selections and expired authorization. Verify that pending pages have explicit status. Track first usable page, total time, peak resources, reopened cache hits and required retries. For FA94 use the agreed five-second first-use and 180-second completion targets. Report the scope of each run, including where the first page became available.
3. **Retrieval and generation.** Run `tests/moodle_plus_assistant.py <export>`. Force an adverse semantic ranking, missing vectors, stale or withdrawn citations and an exact page request. The original quotation must remain reachable under the same revision. The retry must accept valid numbered excerpts and reject nonexistent or damaged evidence. Compare query and passage calls cold, warm and after restart. Record the retrievable share of the authorized corpus, ranked pages and empty-answer reasons. For multiple sources and larger corpora, report each source and sampled or unindexed ranges individually. Count a timeout with checked excerpts as a partial recovery and record questions that still return no answer.
4. **Live learner verification.** Use `tests/fixtures/moodle_assistant_real_pdf.php` in the localhost pilot to create restricted copies with the exact source hashes. Supply the notebook ID of a disposable test notebook to the fixture. Run `node tests/moodle_plus_assistant_real_http.mjs electronics <origin> student.a <activity-id>` and the corresponding `fa94` case. Require a five-point electronics review with exact citations, a same-thread Persian follow-up that explains relevant Zener behavior, and a page 4 answer that cites the 20 V transition. Require five independently reviewed FA94 themes, plus a verified no-evidence question, a misleading prompt and a bilingual same-topic follow-up. Revoke the fixture source and run the `revoked` variant against the JSONL results. All original excerpts must disappear. Use the `large` scenario for a synthetic 200-page file with a text passage on page 150. Use the `scan_unreviewed` and `scan_reviewed` scenarios around a teacher's approval of excerpts on the same scan revision. Verify that removing the transcript also withdraws prior evidence.
5. **Production visual quality.** Compare approved readers on locked references transcribed from the rendered originals. The local scan harnesses `tests/moodle_plus_scan_draft_benchmark.py`, `tests/moodle_plus_scan_paddle_benchmark.py`, and `tests/moodle_plus_scan_vision_benchmark.py` score the same 43 numbered cells on physical PDF page 3. Report the parsed candidate values and missed cells. Use separate held-out books and physical pages for release qualification. Audit Persian reading order, printed versus PDF page numbers, signs, units, exponents, table rows, formulas and diagram direction. Use independent source families and report CER separately for native and scanned text. Use the existing acceptance criteria of zero observed silent critical errors, digital CER ≤ 1%, scanned CER ≤ 3%, exact numeric and table fields ≥ 99%, and equations and directed links ≥ 95%. Treat insufficient training, time, budget, operator authorization and unmeasured values as incomplete evidence. Never enable citations from an OCR route simply because it returned text.
6. **Adaptive teaching.** Test teacher settings for adaptive and source-only mode, a learner's source-only request under adaptive mode, unrelated requests and hypothetical examples. Every supplementary paragraph must have its own label. Citations remain attached to the supported explanation. Keep examples and external claims out of quiz answers and review citations. Review the content as well as schema and link behavior.

## Deployment checks

Finish each local benchmark with `php tests/fixtures/moodle_assistant_real_pdf.php clean <tag>`. If a run was interrupted, use `clean-all` in the local fixture to remove its tagged benchmark activities and groups. For a scan run without a staged scan resource in Moodle, supply the original scan as `/tmp/<tag>.pdf` inside the Moodle container. The fixture checks its source hash before adding a temporary activity.

Verify the PHP plugin, gateway, API, worker and workspace frontend as one release. Keep a copy of the exact prior runtime files. Validate the Moodle catalog, actual student turn and original evidence links after rollout. Verify the 200-page file through the teacher gateway and retain before/after logs. Protect the original activities' visibility and source permissions during all tests.

Run `tests/moodle_plus_source_embeddings.py <export>` against the pinned database SDK and schema. Cover provider failure, failed publish after deletion, same-source competing refreshes, metadata edits, and withdrawal of vectors when the source text changes. A failed refresh of the same text must preserve the previous complete set. Rerun the same live ingestion artifact with `--refresh` and check that all original vectors remain visible until the replacement commits, the source records the new generation, and staging is empty. Report provider and database publish time separately from the time to readable text.

## Contents and follow-up gates

The outline route accepts whole-document phrasing in Persian, English and Arabic. The original electronics benchmark checks that three rephrasings return the same 31 citations with no model requests. Unit tests keep chapter-specific, topic-specific and combined outline-and-explanation requests on the question path.

For a parser-only smoke test on a running Moodle pilot, run `node tests/moodle_plus_assistant_real_http.mjs outline_only <origin> <user> <activity-id>`. This exact outline request uses PDF headings and does not invoke chat or embeddings on the verified PDF path. Use a user who can read the attached PDF. Activity 165 opened for the fixture student, but its source resource 162 was hidden, so the assistant correctly withheld it. The teacher received all 31 citations on activity 165. On a restricted copy of the exact PDF, the fixture student received 31 citations in 816 ms and lost access to the excerpts after the copy was withdrawn.

Use the electronics revision above. The Persian, English and Arabic built-in contents prompts must inspect the authorized page manifests before any similarity ranking. Keep original titles, their physical PDF pages and exact quotes. Distinguish excerpts from heading starts. Keep distinct sections on one page. Disclose unavailable pages, fallback excerpts and output sampling. Long answers are limited to 96 citations and 6,000 characters for replay in history. This does not certify every heading in arbitrary layouts.

1. Run `tests/moodle_plus_assistant.py <export>` and `tests/moodle_plus_pdf_real.py <export> <previous-worker.py>` in the Open Notebook environment. Compare the section IDs, ordered page vector and coordinates with the fixed reference. Test related spelling variants with a current and a stale source revision. Reject false headings from formulas, printed running numbers and figure references.
2. Seed a restricted electronics fixture as described above. Run `node tests/moodle_plus_assistant_real_http.mjs contents <origin> student.a <activity-id>` three times in fresh conversations. Each run must produce 31 working source links, including 26 numbered topics, two chapter labels, two problem sections and an opening excerpt. Section 2.11 appears in a repeated header on page 2. Section 4.11 starts on page 99. A result containing only pages 17, 20, 22, 53 and 54 fails. Review the final answer in the same thread for the 20 V event, Z2 and the cited continuation on page 5 if Z1 is discussed. Count an excerpt-only response as a failed explanation.
3. Replay the `electronics` profile separately. Inspect the summary, the Persian Zener follow-up, and the explicit figure answer. Confirm the original activity and resource visibility are unchanged after removing the temporary fixture. Saved historical replies remain as originally generated.
4. For Persian printed-number drafts, install OpenCV, NumPy, Pillow and pypdfium2. Supply a locally licensed Persian-capable TrueType font. Run `python tests/moodle_plus_scan_digits.py <scan.pdf> <font.ttf>`. Then run `python gateway/moodle_pdf_ocr_draft.py <scan.pdf> 2 3 --toc-page 2 --toc-page 3 --digit-font <font.ttf>` with local Persian Tesseract. Check `digit_candidates` independently from OCR text and physical PDF page numbers. Reject any draft that claims verification or supplies unreviewed content to students.

### Local replay on 15 December 2026

The 100-page attachment produced text and coordinates on 100 pages. The previous worker produced control characters on 95 pages and matched two of four reviewed fields. The current worker produced none and matched all four. It retained partial status on 89 pages with extraction uncertainty. One extraction run took 780 ms cold and 9 ms warm, versus 511 ms for the old cold worker. Extraction timing excludes model and network calls.

Three consecutive student runs produced 31 authorized citations each and correctly explained the Z2 event with the page 5 continuation. The final replay after expanding Persian spelling matching took 662 ms for contents and 9.8 seconds for the figure answer. The separate original three-question replay took 24.6, 36.7 and 13.7 seconds. These timings are observations from the local pilot.

With local Arial templates, the draft reader matched 43 printed numbers on the development page and 12 on another page of the same book, including a repeated 28. No column was proposed on page 16. This is a within-book digit benchmark. Independent books, topic transcription, equations, diagrams and tables still require visual qualification.

## Version 5 math and ingestion regression

Use the same 100-page attachment and compare against the worker from commit `edd1308`. Run the following in the notebook environment with the prepared application export and local fixture. Store benchmark output outside the checkout.

1. Run `python tests/moodle_plus_pdf_real.py <export> <v4-worker.py>`. Check control-coded Ω, μ, β, τ, prime and minus glyphs, overlapping fraction bars, numerator and denominator order, exact page numbers and bounding coordinates. The reconstructed page 59 line must include `(12 V − 0.7 V)/(240 kΩ)` and the separate subtraction must yield `−6.13 V`. Keep equation 4.49 on page 99 incomplete because its printed grouping is ambiguous. Check that old profiles still validate and edits invalidate the index.
2. Run `python tests/moodle_plus_assistant_ingestion.py <private-result.json> --refresh` with a new result path for a fresh upload. Resume with that same path if interrupted. Require profile `pdfium-v7`, the original hash, 100 pages and the persisted formula and sign checks. Verify that every observed refresh sample equals the vector count reported by the embedding job. Reusing an old upload only tests the stored version. A vector refresh alone does not re-extract old sources.
3. Seed the restricted electronics activity, then run `node tests/moodle_plus_assistant_real_http.mjs equations <origin> student.a <activity-id>`. Require both answers in the same conversation with working source links and original expressions. Repeat the `electronics` and `contents` profiles. Review failures by stage. The figure retry accepts bounded evidence IDs and still requires a supported verdict. Incomplete verdicts and out-of-range references must fail.
4. For a teacher replay, stage each original as `/tmp/<tag>.pdf` in the fixture container, using a distinct tag for each. Run `php <fixture> seed <tag> <notebook> textbook` and the corresponding `scan` case. Pass their returned sourceId values to `node tests/moodle_plus_pdf_real_http.mjs <origin> <notebook> <textbook-source-id> <scan-source-id>`. Verify 200 native-text pages and 40 image-only pages respectively. Test the scan before review, after review and after transcript withdrawal. Clean each tagged fixture.

### Version 5 observations on 15 December 2026

On the exact attachment, missing-symbol markers fell from 425 on 57 pages to two on page 99. The worker emitted 249 fraction separators. This count measures reconstruction volume. The regression checks independently inspect selected formulas and their coordinates. Of 100 pages with text and locations, 66 still required visual review for images or unresolved symbols. The measured cold worker took 927 ms compared with 765 ms in version 4. A warm read took 7 ms.

The live upload had text after 2.38 seconds and all 182 vectors after 24.2 seconds. The replacement generation committed with the original 182 vectors available at all 56 samples. Chunk counts can change when broken lines are rejoined. The teacher gateway returned 200 of 200 textbook pages with text and marked all 40 image-only pages for review. The live scan withheld unsupported answers, served approved excerpts and withdrew their citations on removal. This test does not qualify automatic scan transcription.

## Older direct notebook uploads

Run `python tests/moodle_plus_assistant_figures.py <ingestion-report.json> --audit-embeddings` against the local pilot with its database and API settings loaded. The test reads the saved vector rows before and after the outline request. It checks the source revision, unique chunk order, finite nonzero vectors and an identical digest of the stored vector records. The original v10 upload returned 31 located outline citations and retained all 182 vectors at 3,072 dimensions. This audit used zero model calls. The outline only exercises the deterministic PDF path.

When answering a question against an older validated PDF index, the Assistant checks that the uploaded file resolves inside the configured uploads directory and that its bytes match the SHA-256 digest in the authorized index. It reads a bounded snapshot and uses updated pages only if the page count, numbering and usable-page coverage agree. This leaves the original publication revision, historical citations, saved text and stored notebook embeddings unchanged. The Assistant ranks the current passages using content-keyed vectors. Rebuilding the notebook's own persisted search index is a separate operation.

Run the Assistant and real-file tests above. Check the original and updated text on page 59, identical contents ordering, an edited source, an inaccessible file, changed bytes, a matching file outside uploads, a blank page, a large snapshot and the byte limit. An unavailable original leaves the validated prior extraction in use. An invalid source revision must be withheld. Archived notebooks stay inaccessible.

## Persian contents review on the scanned book

Run the offline tool with the same scan and a local Persian-capable font. The standard test uses the Ubuntu Tesseract Persian model and Arial on Windows. The optional WSL flag can be omitted for native Tesseract.

```powershell
python -B gateway/moodle_pdf_ocr_draft.py $pdf 2 3 --toc-page 2 --toc-page 3 --digit-font C:/Windows/Fonts/arial.ttf --wsl-distro Ubuntu --timeout 60 > draft.json
python -B tests/moodle_plus_scan_digits.py $pdf C:/Windows/Fonts/arial.ttf
python -B tests/moodle_plus_scan_headings.py draft.json $labels
```

Use UTF-8 output. Keep the private reference in a UTF-8 text file with one topic per line, omitting section IDs and printed page numbers. Transcribe page 2 left (12 rows), page 3 right (21) and page 3 left (22), top to bottom. Include both entries for printed page 28. Preserve Latin symbols, case and punctuation. The scorer removes initial section markers, whitespace and formatting controls and uses NFC. It counts blank headings and returns failure for any mismatched pair. This focused score excludes section-ID accuracy, spacing and chapter headers. It cannot certify full scanned text.

On the same 55 development rows, both readers matched every printed number. Standard Persian OCR matched 38 complete pairs with 24 edits across 839 normalized characters (2.86%). The upstream tessdata_best Persian model (SHA-256 `99e420969b5ddd2cb135b416316a7ed417c59c4faf9e0d28941348f6448114df`) matched 42 pairs with 18 edits (2.15%). Both failed exact review, including mixed-script technical labels. The row boxes support human verification. Keep draft output separate from approved evidence.

## Version 6 numeric extraction and Assistant table checks

The independent 28-page Persian paper has conflicting ToUnicode mappings. On page 17 the original text layer gives 8/0808 where the printed table gives 0/7580. For embedded Identity-H TrueType subsets with an identity glyph mapping, the worker checks for multiple source glyphs mapped to one digit. It requires a complete decimal alphabet in the font and matches the original character, font and position in two readers. If it detects the conflict and cannot align a digit reliably it withholds damaged text. Fonts outside this path and image-only tables still need separate evaluation.

1. Run `python tests/moodle_plus_pdf_holdout.py <export> <workspace>`. Compare the rendered numbers on physical pages 17, 18, 19, 21 and 22, preserving slash decimals, signs and duplicate values. The previous version matched 1 of 114 numeric fields. Version 6 matched 114 of 114. The test also asks for tables 2 and 6 with tied similarity scores. It checks first-ranked passages and verifies exact quotes and coordinates with a constructed answer. This isolates retrieval and citation behavior. It does not evaluate model generation on this private paper or resolve every merged cell.
2. Run `python tests/moodle_plus_pdf_real.py <export> <previous-worker.py>`. Verify the original electronics file has both tables on physical page 67, including all 16 numeric fields and both unit headers. All 100 page records matched the prior v5 extraction.
3. With the local pilot and its authorized environment, run `python tests/moodle_plus_assistant_ingestion.py <private-result.json> --refresh --tables`. Reuse the same result path to resume. The live question asks for IC and VCE at β = 100. Check the first table for 4.71 mA and 1.64 V, then the second for 3.63 mA and 9.11 V. Each cited quote must show the matching row and unit headers on physical page 67 with locations. Review the answer manually if a different correct presentation fails the strict order check.
4. The v6 upload published 182 vectors. A host reboot interrupted the first refresh. The database retained all 182 vectors. After confirming the original worker had stopped, the orphaned benchmark job was canceled and a replacement refresh on the same source completed in 29.77 seconds. All 57 samples contained 182 vectors, the generation changed and staging was empty. This was operator recovery. Never assume a running job is abandoned based on elapsed time. Inspect the worker and command before retrying. Report writes now flush and sync a temporary file before replacement. Injected sync and replace failures preserved the previous report.

## Automatic embedding recovery after worker restart

Build a fresh export with `python gateway/prepare_open_notebook.py <checkout> <export>`. The packaged supervisor starts `python moodle_worker.py --import-modules commands` with the configured task limit. For a manual single-worker pilot append `--max-tasks 1`. Keep the data directory persistent and private to this deployment. Stop the previous idle queue consumer before switching. Mixing a legacy worker with this entry point can cause duplicate execution.

The worker holds an exclusive local SQLite lock and saves a random owner ID in the data directory. On startup it only requeues interrupted source embedding jobs marked with that identity. Another machine, a missing volume, a legacy job without a claim and a different command type are outside this recovery mechanism. Repeated host interruptions stop after three claims. A worker restart retries embedding against current source text. It may incur provider costs again. Unpublished staging rows are ignored and aged out on later embedding runs.

The publication transaction checks the source text hash and active claim before it commits vectors and a minimal success receipt together. A delayed or canceled claim cannot replace a current vector set. The final swap has a 180-second upper bound. An isolated HTTP query taking 31 seconds verified that this path exceeds the pinned driver's default 30-second limit. Other requests keep their original timeouts.

- Run `python tests/moodle_plus_source_embeddings.py <export>` to check transaction rollback, conflicting claims, worker ownership, restart limits, duplicate delivery, cancellation, concurrent publication and source edits.
- Run `python tests/moodle_plus_worker_restart.py <export>` with Docker and the original Moodle fixture. It reads the 100-page attachment but writes only to a disposable database. A deterministic local provider replaces external embedding calls. The first child exits before publication. The replacement child publishes 182 chunks under the same command ID and exits immediately after commit. Confirm two claims, a completed job, a contiguous vector set and no staging rows.
- Run the live ingestion benchmark with `--refresh` separately. On the pilot the first managed refresh encountered two timeouts and then succeeded. All 149 observed samples retained 182 vectors. The observer resumed after its original deadline. Record whole-job latency separately from the duration of a successful final attempt. After extending the final transaction timeout, a separate live refresh completed in one attempt in 28.95 seconds. All 55 samples held 182 vectors, the generation changed and no staging rows remained.

## Version 7 vector drawings and citation boundaries

The previous worker warned on images and damaged glyphs. It could label a vector circuit or graph fully readable because the surrounding text survived. The current reader also looks for substantial compound paths or groups of detailed shapes in the body. The geometry check is a heuristic. Simple line art can escape detection and decoration can trigger it. A warning preserves the native text, citation boxes and eligibility for text search.

Run `tests/moodle_plus_pdf_real.py` and compare the original 100 pages against v6. All 100 page texts stayed identical and all have locations. Seventeen additional pages with vector diagrams now carry a partial-reading warning, for 83 in total. Check the five text and decoration controls, both separate captions on page 76 and the sentence about feedback from collector to base. The excerpt picker preserves internal decimals and abbreviations. A citation that clips the start of a decimal value or its minus sign must fail verification. A fresh pilot upload reached text readiness at 2.33 seconds and all 182 vectors at 23.09 seconds.

For offline visual review, run `python tests/moodle_plus_pdf_arrows.py`. Compare pages 28, 55, 61, 92 and 95 at a two-point tip tolerance and a ten-degree direction tolerance. The draft reader matched 46 arrowheads and returned none on two control pages. The local OCR utility includes `vector_arrow_candidates` with normalized base and tip coordinates from the top left. It skips rotated pages, nested paths and unsupported shapes. These are geometric candidates for human inspection only. They do not establish which components are connected, the meaning of an axis or current flow. Keep the independent diagram-link release requirement open.

### Live figure replay

Use the disposable pilot on 127.0.0.1 port 18896 with OPEN_NOTEBOOK_PASSWORD set in the test environment. Run `python tests/moodle_plus_assistant_figures.py <ingestion-report.json>` with the original PDF upload report containing sha1, notebook, source and revision. Use the private API on a local test instance only. Run the learner HTTP checks separately to verify Moodle authorization and link rendering.

The page 76 prompt asks about a resistor. Read the Persian answer and check that it identifies the collector-to-base feedback path while explicitly reserving judgment about the resistor's placement. Reject guesses about the drawing. The page 4 prompt must identify Z2 switching on at the 20 V input threshold. Check any Z1 claim against the continuation on page 5. Both cases require a substantive answer, the correct original quotation, partial-page status and highlight boxes. The verifier may retry a truncated judgment once within the existing deadline. Never count an excerpt-only timeout as a pass.

In the local v7 replay, the first question took 22.69 seconds and the second took 20.22 seconds. The earlier page 76 run had returned excerpts only. These timings describe one paired run. Repeat with the deployed provider to measure variability.

## Version 8 equation ordering

On 16 pages of the incident file, the PDF drew long fractions separately from the equations they belong to. The previous reader could produce two adjacent equals signs and put a substitution paragraphs later. The new reader checks the position of each fraction bar against an empty equation slot, requires a unique match and moves the original highlight area with it. An ambiguous position, missing location or mixed source line prevents a move.

1. Run the real-file test above with the electronics PDF. Compare the 19 repaired lines on 16 pages against `tests/fixtures/electronics-equations.json`. These regression references were saved after checking the text and highlighted rectangles against the original rendered pages. All 19 matched within one PDF point. The other 84 pages retained their previous text. This set measures the observed defect. It does not estimate accuracy on unseen books.
2. Run the ingestion benchmark again with a fresh report. Check page 90 in both the stored text and the embedding content. The local run reached text readiness in 2.36 seconds and 182 embeddings in 22.10 seconds. One embedding contained the complete substitution.
3. Run the live figure replay with the new report and then the prior v7 report. The page 90 answer must give the numerator 20 V − 10 V − 2 V, denominator 2 mA and final RC of 4 kΩ. The citation must contain the calculation and its result together. The original model-only response twice failed to finish. A direct transcript now handles a single identified substitution when the question, source, equation and teacher settings permit it. The isolated API replay using the pilot database and uploads took 0.11 seconds on the new notebook and 1.22 seconds on the older one.
4. Repeat on the first half of the 200-page file. Page 75 has a separate substitution yielding 14.3 V over 6.9 kΩ. Check page 13 for fractions containing prose and page 89 for labels inside the circuit. Both need further handling in v8.

## Version 9 mixed fractions and diagram text

Run `python tests/moodle_plus_pdf_stream.py <export>` against the 200-page file. After the checkpoint restart, inspect physical pages 13, 75 and 89. Page 13 has an ideal diode example with signed values and prose above or below the fraction bar. Page 89 contains a printed equation next to a circuit. The PDF stores the equals signs in a separate run. Reorder the glyphs only when the positions show an interleaved single line with aligned equals signs. The reconstruction transcribes the printed text only. It cannot infer unlabelled connections.

The v8 to v9 comparison changed only pages 13 and 89 of 200. Both pages still require visual review and both retain their highlight locations. The surrounding text on page 89 must keep its mathematical symbols. Check the original 100-page attachment again and require all 19 locked equation lines, all 31 contents references and 100 pages with locations.

## Version 10 line locations and exact conversation replay

An invalid character used to remove highlight coordinates for the entire page. The reader now drops each damaged line, keeps the break between intact lines and adjusts the surviving line numbers. Run the PDF unit tests and the Persian passage checks below. A page with damaged text still carries a warning.

The fresh electronics upload produced all 100 pages in 2.34 seconds and 182 embeddings in 24.54 seconds. The page 90 substitution, page 76 feedback path and page 4 Zener transition passed the live figure replay. The exact contents request returned 31 citations. These measurements came from the local pilot.

Run `python tests/moodle_plus_assistant_figures.py <ingestion-report.json> --conversation` in the same environment. Require a five-point review followed by the Persian Zener question with the exact previous answer and source revisions. Recheck the Markdown-free response and its links in the learner HTTP test. The replay fails on any excerpt-only recovery. Run `php tests/moodle_plus_assistant_notices.php` to check notices, language coverage and access revocation.

The provider twice exhausted a 3,000-token draft limit. A complete five-point review required 5,171 output tokens and its audit used 1,107. The assistant now allocates up to 6,000 for a review, follow-up or explicit page request and up to 3,000 for a review audit. The same wall-clock deadline applies. Set `MOODLE_ASSISTANT_REASONING_EFFORT=low` only on compatible deployments. The pilot used this optional setting after the initial replay. A rejected or unfinished draft is never released. In the last run the provider returned insufficient_quota, and the live API returned provider_quota with five checked excerpts. Repeat the two-turn generation when credit is available. Keep this release check open until both turns pass together.

## Persian passage benchmark

Run `python tests/moodle_plus_pdf_passages.py <workspace> <pdf-passages-fa.json> wsl.exe -d Ubuntu -- env TESSDATA_PREFIX=<linux-model-directory> tesseract` with the private transcripts and original PDFs. The benchmark checks the input hashes. Use Tesseract 5.5 with the Persian best model (SHA-256 99e420969b5ddd2cb135b416316a7ed417c59c4faf9e0d28941348f6448114df) and the English model (SHA-256 7d4322bd2a7749724879683fc3912cb542f19906c83bcc1a52132556427170b2). The native check uses an isolated page of the long book. The rendered checks use local OCR on page images. They do not certify a full 862-page upload or performance on photographic scans. Normalize NFC and omit whitespace, format characters and elongation marks. Preserve punctuation, numerals and letters.

| Source and physical page | Normalized characters | Native errors | Initial OCR errors | After gap recovery | With suggested readings |
|---|---:|---:|---:|---:|---:|
| tarhe-kolli, 432 | 289 | 0 | 46 | 7 | 7 |
| math1, 17 | 191 | No located text | 6 | 6 | 4 |
| C1-b-1, 3 | 192 | No located text | 2 | 2 | 2 |

The gap detector checks for ink between regularly spaced lines and tries at most three isolated rows per panel. The separate `--check-latin` option in the draft utility uses two character segmentation modes for an isolated digit in Persian prose. It preserved the original digits 7 and 2, suggesting r and Z for manual review. Its alternatives are never used as authorized evidence. Aggregate character errors fell from 54/672 to 15/672 after gap recovery, or 13/672 with both suggestions accepted. Treat these passages as regression samples. Broader independent scans, equations and directed diagram connections require separate qualification.

## Version 11 and the 500-page regression

The two PDFium text views disagreed about breaks, spaces and Persian non-joiners. On RTL pages the reader can preserve the original offsets when all visible characters match in order and every existing word boundary is preserved. The cache profile changes to pdfium-v11. Test a previous upload as well as a fresh document.

Use PyMuPDF 1.27.2.2 with the private tarhe-kolli.pdf (SHA-256 a5379d3e057b8593de344183770b241a785b987af8568baa63f47ee46bbd3751). Create a separate excerpt in an empty directory.

```python
import pymupdf
from pathlib import Path
with pymupdf.open("tarhe-kolli.pdf") as doc:
    doc.select(list(range(500)))
    with Path("reader-500.pdf").open("xb") as out:
        out.write(doc.tobytes(garbage=4, deflate=True, no_new_id=True))
```

Run `python tests/moodle_plus_pdf_500.py <patched-export> reader-500.pdf`. The test pins the excerpt hash, reads pages 401–420 first, checks those pages against a full extraction and repeats the read from cache. It checks the identities of all 32 image-only pages against a visual review. They include handwritten pages and must remain marked for OCR until verified.

The full extraction uses the Assistant's streaming API and a private temporary checkpoint database. It rejects a mismatched upload revision and confirms that the saved preparation is ready only for the matching notebook, file and revision. The test drives the application routers in process. Run the separate Moodle gateway check to verify network routing and access permissions.

On the local test machine, the priority range finished in 1.11 seconds, the 33 MB stream was prepared in one attempt in 18.39 seconds, and a cached extraction took 0.23 seconds. The streamed manifest preserved all 500 page numbers and citation locations for all 468 pages with native text.

The 200-page streaming test also injects a temporary first-page parser error. The initial upload must return HTTP 503 and stay absent from Assistant readiness. On retry it must return HTTP 200 and extract only the failed range. The Assistant attachment cache uses a new identity so an older incomplete manifest cannot appear ready. Previously successful ranges remain reusable.

After loading the retry fix in the local pilot, the actual gateway and API prepared the 33,148,503-byte fixture in 18.78 seconds. The readiness check returned the file for the matching notebook and an empty result for a different notebook. A separate Moodle teacher replay on the original electronics activity opened all 31 citations in 859 milliseconds. The replay used the deterministic outline request.

To check the upper boundary through the running gateway, use the same excerpt procedure with `range(501)` and a separate output file. Send its SHA-1 in the normal authenticated Assistant preparation request and query readiness for that same notebook, file and revision. The adjacent 501-page excerpt was 33,213,562 bytes. The local gateway returned HTTP 422 in 0.81 seconds and the readiness list stayed empty. This supplements the automated 499, 500 and 501-page worker tests.

The 500-page test also asks the prepared Assistant for the content of physical page 500, which is an unreviewed scan. It requires the scan review notice and verifies that the request invokes neither retrieval nor generation. Reviewed transcripts and pages with usable native text remain eligible for answers.

For the mixed range 499–500 the benchmark requires all 19 passages of page 499, no unrelated passages and an explicit gap on page 500. The entire benchmark substitutes local guards for semantic scoring and generation and fails on an attempted call. Run the assistant unit suite as well to check the rendered warning in Persian, English and Arabic. In the first development run, the mixed test guarded only generation and the configured embedding service processed a query and 17 distinct passages. The guarded rerun avoided both provider paths.

The same test asks for page 501 of the prepared 500-page PDF. The Assistant must report that the page is outside the file without retrieving passages, invoking a model or returning citations. Moodle preserves the notice in conversation history in Persian, English and Arabic.

The test repeats the boundary check with the range 499–501. Requests for page ranges in Persian, English and Arabic include both endpoints. Unit tests check that figure numbers and voltages elsewhere in the question are kept out of the page range.

An answer to an explicit page question must cite a requested page whenever it draws on paginated evidence. The unit test rejects a nonnumeric answer backed only by the next page, including when retrieval misses the requested page. A valid nonnumeric citation passes the page check without an extra model call.

* Pages with locations rose from 417 to 468 out of 468 pages with native text. A separate comparison found no changes to digits or arithmetic operators. This measures location coverage, not transcription accuracy.
* On the local pilot machine, the priority range took 1.28 seconds. Full extraction took another 19.58 seconds in one attempt. A cached read took 0.22 seconds.
* On the 94-page Persian fixture, 40 fresh worker runs gave p95 first-page time of 0.313 seconds and p95 full extraction time of 0.750 seconds.
* On the original 100-page electronics PDF, all pages had text and locations, with 83 retaining partial-content warnings. The restarted pilot returned 31 ordered citations from a v10 upload, including all 26 numbered sections. The review returned provider_quota with five excerpts. The live conversation remains an open release check.

## Mixed PDF outlines

The worker can omit the text field on an unreadable page. An outline request for the 500-page benchmark originally failed with HTTP 502. Supplying empty strings for missing text removed the exception but returned only two front-matter entries. The repeated lesson labels become visible when the reader orders the sparse title pages by vertical position instead of the order in which the PDF stored its footer and title.

Run the 500-page benchmark above. Require all 17 visually checked lesson titles in physical order from page 41 through 472. Check the word and number sequence after normalizing elongation marks and punctuation. Each citation must have line coordinates and its exact original quotation in the answer. Preserve the partial coverage notice for unreviewed scans. These checks do not certify bidirectional punctuation or every section inside a lesson.

The assistant suite also verifies a mixed native and teacher-reviewed outline. Use distinct paragraph numbers for excerpts on the same page. Repeating the request after withdrawing the teacher text must omit both reviewed headings. The persistent PDF manifest must never include those additions.

## Two-page scan order and Latin symbols

Run the following command against the 40-page Persian electronics scan with the paired Persian and English models listed above. The external command must be a local Tesseract executable. The last arguments show a WSL example.

```powershell
python tests/moodle_plus_scan_symbols.py "$pdf" wsl.exe -d Ubuntu -- env TESSDATA_PREFIX=/path/to/paired-models tesseract
```

Visual inspection showed two printed pages on every physical page. A dark divider alone identified 17 of 40 spreads. The draft reader now checks the first four pages for two matching layouts with dividers before treating a clear central strip as a gutter on matching pages. The geometric test identified 40 of 40. It uses stubbed OCR for that count. Separate local OCR checks require right-to-left panel order and distinct phrases on physical page 17, plus four Latin label suggestions on page 16. The printed labels read P then N at the end of printed page 24 and N then P at the start of page 25. Preserve original readings and keep the draft unverified. Disagreement, weak confidence or another digit must leave the suggestion empty. The page 17 sample still contains ambiguous symbols. These results do not qualify automatic transcription.

## Directed links in offline OCR drafts

Run `python tests/moodle_plus_pdf_links.py "01-Introduction to SE.pdf" "02-D&A Principles.pdf" "فصل دوم (1).pdf"` with the original files. The test verifies file hashes and compares directed node pairs against manually checked regions on eight pages. All 46 links matched, and three control pages produced no links. Run `python tests/moodle_plus_pdf_arrows.py` separately to check arrowheads on the electronics book.

These draft links describe geometry only. Rotated pages and unsupported shapes can produce no candidates. Check labels, direction and meaning visually before use. Neither tentative labels nor inferred connections enter assistant evidence.

## Evidence during provider outages

The same excerpt fallback applies when all generated review points fail format, citation or claim verification. The original PDF test injects an invalid draft and verifies that the response contains five located source excerpts and no generated prose. The unit tests also cover invented citations, incomplete verification and partial reviews with some accepted points.

The original-prompt Gemma 2 2B replay reproduced the failed claim checks on the real PDF. Moodle's Assistant API returned five original excerpts after the two rejected review attempts. The later follow-up still failed validation, so this run verifies review recovery only.

A follow-up with an attested citation now receives numbered excerpts from the cited passages on its first request. The original PDF regression pins the page 4 evidence despite adverse semantic ranking and verifies that a numbered citation resolves without a second generation call. The compact Gemma 2 9B replay passed the review, follow-up and figure checks in five local calls with 4,224 input and 462 output tokens.

The real PDF regression requires five located review excerpts, including the Zener load condition and the common-collector impedance explanation. Reject a result that ends at a reference abbreviation. For the Persian follow-up, require the exact page 4 quote even when semantic ranking favors unrelated pages. The assistant unit suite also checks two points sharing a single passage and a changed source revision.

The live quota replay produced excerpts from pages 1, 23, 38, 54 and 96. A separate replay supplied a prior Persian point and its original page 4 citation. The follow-up retained the 20 V quote. This verifies recovery with supplied history. The generated two-turn check still requires provider credit.

## Figure evidence regression on 16 December 2026

The original-prompt local run returned an answer about Z2 with a citation containing only diagram labels and voltages. The verifier accepted the answer despite the missing action. The shared evidence selector now filters long runs of isolated labels and matches signed values independently of page and figure numbers. A label-only citation in a figure response triggers a retry before model verification. This heuristic does not determine the meaning of a drawing.

Run the assistant unit suite and the original electronics PDF regression after changing the selector. Check that 8 V ranks ahead of 18 V and 8.5 V, that signed decimal values stay intact and that real equations remain eligible. The incident question must return the 20 V condition and Z2 action on page 4. If the quotation ends at the diagram in mid-sentence, include the matching page 5 continuation separately and submit it to the verifier. Check that another document, the wrong page and duplicate continuations are excluded.

The updated isolated Gemma 2 9B run used five local calls with 4,511 input and 428 output tokens. The model chose two page 4 excerpts. The shared code included the page 5 continuation before verification. Inspect both the answer and every citation when repeating the [learner replay](moodle-plus-assistant-local-tests.md). Counts may vary when more than one excerpt comes from the same page.

## Unreadable numbered equations

The two unresolved markers on PDF page 99 belong to one equation, 4.49. The source has ambiguous grouping. Treat a confident transcription of its denominator as a failure. The extracted text can still support other questions on that page.

1. Run the real PDF test above. The Persian, English and Arabic prompts for equation 4.49 on page 99 must each return a localized warning, the original equation label with its intact following sentence and a page location. Both embedding and chat calls must stay at zero.
2. Run the Assistant unit suite. A separate generated example checks that a damaged 7.31 does not suppress 7.32, a different page, a figure, a reviewed transcript or an undamaged equation. Page lookup includes singular and plural Arabic and explicit page numbers.
3. Use the [isolated student setup](moodle-plus-assistant-local-tests.md) and run `node $http damaged_equation $site student.a $activity` before withdrawing the fixture. Add its NDJSON result to the file used for the withdrawal check. Open the source and verify the link lands on the original evidence without repeating the damaged formula.

This guard applies to a single PDF and a single explicit page and numbered equation with located lines. It does not repair ambiguous printed mathematics. A request outside this scope still uses the normal retrieval and verification path.

The subsequent Moodle run used 11 local calls with 8,284 input and 740 output tokens across four fresh conversations. All three outlines contained 31 entries. The five-point review took 13.92 seconds and the Zener follow-up took 2.88 seconds. Each figure answer cited pages 4, 4 and 5. All 112 citation links opened before withdrawal and withheld excerpts afterwards. The fixture cleanup left the original activity visible.
