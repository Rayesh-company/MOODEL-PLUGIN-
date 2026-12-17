# Local model qualification on 16 December 2026

Use the local model for routine regression. The test process substitutes the chat and embedding providers for its own lifetime. It does not update the platform registry or the stored notebook embeddings. The script refuses non-loopback Python socket connections. Use only a local Docker context and a dedicated local Ollama server with cloud features disabled.

## Shared prompt regression

Run the command below without the compact adapter to measure the actual Assistant prompts with local Gemma 2. The test substitutes the providers and supplies an Ollama output schema. The short translated review uses JSON mode and the same numbered keys as the shared API.

```powershell
python $test @inputs --9b
```

| Same electronics PDF | Local chat calls | Input tokens | Output tokens | Result |
|---|---:|---:|---:|---|
| Before the shared prompt changes | 8 | 19,974 | 976 | Review and figure fell back to excerpts. Follow-up was in English. |
| Updated shared prompts | 6 | 6,485 | 458 | Five review points, a new load condition and the 20 V event |
| Updated prompts through authenticated test API with full thread history | 6 | 6,840 | 468 | Prepared PDF upload and three answers succeeded |

These token counts exclude local embeddings. The direct replay asks the figure question separately. For the authenticated variant start the isolated server below without `--compact`, prepare the same PDF with `prepare-stream?assistant_only=1`, then send the three electronics questions to `assistant/ask` with the previous answers and citations, including their source revision. Require five located review citations, fresh evidence for the follow-up, and separate citations for the action on page 4 and its continuation on page 5. Reject a citation that attaches a page continuation to a chunk ending inside the same paragraph. Verify each response against the original text. One sentence mixed English words into the Persian explanation of load resistance. A successful API run does not establish learner interface behavior or hosted model quality.

The shared path can offer an English sentence per group for long Persian review requests when every group has suitable prose. It attaches original citations by ID and still submits the explanations for verification. A partial set of verifier decisions gets one targeted retry. A scoped follow-up can use new excerpts from the cited passages and must pass a support check against the returned citations. Keep the teacher's instructions in both paths.

## Setup

An earlier compact replay used five local calls with 4,288 input and 420 output tokens. Inspect the second point for the collector-to-base current ratio on page 34. An earlier review used an anecdote with an unresolved date. The shared excerpt selector now prefers explanatory relationships among otherwise comparable sentences.

Check the full Persian follow-up before accepting the run. One model response closed valid JSON after “در حالت” without finishing the condition. The shared validator now rejects several common dangling phrases even when the provider reports a normal stop. Another response mistranslated offset voltage as capacitor voltage. The compact test glossary and regression cover that translation. Neither the glossary nor the compact prompt changes the hosted model configuration.

1. Use the incident PDF from the Moodle fixture and the current patched export. Run from the repository root with the Open Notebook Python environment. Keep the model directory, cache, output files and credentials outside the repository.
2. Start Ollama on `127.0.0.1:19434` with `OLLAMA_NO_CLOUD=1` and locally installed `gemma2:9b`. The measured run used Ollama 0.11.8 and model digest `ff02c3702f322b9e075e9568332d96c0a7028002f1a5a056e0a6784320a4db0b`. The smaller 2B variant mixed languages and failed quality checks.
3. Use a separate Python environment with sentence-transformers 6.3.0, transformers 5.27.1 and torch 2.10.0 for the local EmbeddingGemma 2 directory. The test verifies the weight hash. Set the four shell variables below to the export, encoder Python executable, model directory and a private writable cache directory.

```powershell
$test = "tests/moodle_plus_assistant_gemma2.py"
$inputs = @($export, $encoderPython, $encoderModel, $cache)
python $test @inputs --prepare
python $test @inputs --9b --compact
```

Preparation checks all 100 pages and ranks the standalone Persian follow-up. Require pages 1 and 4 in the first five results. A new index took 122 seconds for 201 distinct passages. A cached check including encoder startup took 15 seconds. The cache holds vectors keyed by passage content. Use a fresh cache when changing the encoder or preprocessing.

The compact test selects complete sentences, supplies numbered evidence choices, omits already quoted text when new evidence is available and asks for a separate judgment for each review point. The test includes a small electronics glossary. Check the translations and conditions manually as well as running the assertions. Omit `--compact` to compare the original prompts with the same local model.

| Local 9B run | Calls | Input tokens | Output tokens | Review | Follow-up | Figure |
|---|---:|---:|---:|---:|---:|---:|
| Original prompts | 10 | 30,015 | 1,299 | 54.09 s | 17.30 s | 3.05 s |
| Compact prompts | 5 | 4,403 | 433 | 10.77 s | 2.70 s | 3.48 s |
| Compact repeat | 5 | 4,403 | 433 | 10.19 s | 2.55 s | 3.34 s |

The original prompts on 9B produced only four review points and answered two questions in English. The compact replay passed the five-point review, terminology, new follow-up evidence and figure checks. The measured reduction applies to this test adapter. It does not predict production billing or establish the quality of another provider.

## Moodle learner path

### Follow-up acceptance

Run the shared prompts on Gemma 2 9B for this gate. The original one-sentence answer about a resistance range fails. The answer must say how to find the minimum load resistance, relate VL to VZ by equality, and link the original sentence that gives the condition. The check accepts the equals sign and Persian expressions of equality. Reject amplifier evidence on this follow-up. For the figure, check the direction of any comparison as well as the switching event. A small resistance relative to the series resistor must not be described as comparable to it.

On 16 December 2026 the revised student replay passed all four conversations. The five-point review used five citations, the regulator follow-up used two on PDF page 1, and the 20 V event used pages 4 and 5. Each of three fresh threads returned 31 ordered headings and the same switching event. All 108 citation links opened before withdrawal and withheld the source after withdrawal. The run used 12 local calls, 15,671 input tokens and 704 output tokens. These totals describe the final replay only.

The old excerpt selector ranked equations and previously used text before removing them. This discarded a useful condition. Filter before ranking, exclude fragments of long sentences, and bind paired explanations to their numbered excerpts. In Persian, matching only the generic suffix in تنظیم‌کننده and تقویت‌کننده must never select an unrelated review point.

The separate standalone figure test exposed a different failure. The generated event was correct but the selected excerpt described the earlier 10 V case. When a figure has a continuation and the citation lacks named components, require a unique candidate with all components and the exact requested values in the same source, page and paragraph. Submit it with its continuation to the answer verifier. The direct shared-prompt replay then passed all six checks with 6 local calls, 6,375 input tokens and 495 output tokens.

### Persian handout replay

Use the isolated setup below in a fresh session. Replace the server command with `python $test @inputs --9b --fa94 --serve $book` and use `fa94` in place of `electronics` in the fixture seed command. Check revision `1c1f968f9b4918d27f51497dd769ea625a56f73d`. The server verifies all 94 pages, uses local vectors, checks retrieval for an English CNN query and refuses any other attachment. The local model and service ports are unchanged.

Run the following instead of the four electronics conversations. The HTTP test checks each point and its original quote against themes independently checked on the rendered pages. Keep the saved results private.

```powershell
node $http fa94 $site student.a $activity > "$cache/fa94.ndjson"
if ($LASTEXITCODE) { throw "FA94 conversation failed" }
docker exec $container php $fixture revoke $tag
if ($LASTEXITCODE) { throw "Withdrawal failed" }
node $http revoked $site student.a "$cache/fa94.ndjson"
if ($LASTEXITCODE) { throw "Evidence still visible" }
docker exec $container php $fixture clean $tag
```

| Page | Required evidence |
|---|---|
| 9 | Computational intelligence and intelligent agents |
| 26 | The activation function and output limits |
| 34 | Adjusting neuron parameters to match the desired output |
| 50 | Backpropagation and gradients |
| 59 | Convolutional networks and image processing |
| 94 | More diverse features, and the explicit exception to immediate pooling |

On 16 December 2026 the initial test missed the fifth theme, accepted a question as support for a false claim and returned HTTP 422 for a question about a satellite. The corrected replay returned five points, answered follow-ups in Persian and English, rejected mandatory immediate pooling and withheld an unrelated date. All seven citations opened and access was withdrawn. The four turns dropped from 12 to 8 local calls, from 34,522 to 7,671 input tokens and from 1,937 to 354 output tokens. These counts exclude embedding and warmup. This measures a specific handout and model.

### Setup

Load the pilot's existing local database and API password settings. Supply a disposable test notebook ID as `$book`. Use a separate test ingress with the same Moodle site and gateway secrets. Point its course API to `http://127.0.0.1:19436`. Start the isolated server in its own shell.

```powershell
python $test @inputs --9b --serve $book
```

The service mounts the Assistant and PDF routers under the normal authentication middleware. It limits answer generation to the chosen notebook and the exact attachment revision. It stops after 15 minutes or when the printed stop file is created. The replay budget is 14 local generation and verification requests per process.

In another PowerShell 7 shell, use the same notebook ID, a private output directory and the fixture student credentials. The [real PDF fixture instructions](moodle-plus-assistant-pdf-regression.md) explain the required site and user setup. Only use this fixture on the local test site.

Keep the ordinary pilot on port 18880. The student test uses a second Moodle web container on loopback port 19438 with its own site copy, sessions and caches, sharing the fixture database and read-only file store. Set its wwwroot and server port to match the published port. Verify that its effective mod_mpassistant gateway is forced to http://host.docker.internal:19437 and that this dedicated gateway routes course 2 only to the isolated API on 19436 before submitting questions. The Python network guard covers only the test process. Sending the questions to the regular site can incur provider charges. If interrupted, clean the same fixture tag before shutting down the temporary services.

```powershell
$tag = "assistant-bench-$([DateTimeOffset]::UtcNow.ToUnixTimeMilliseconds())"
$container = "moodleplus-entry-web"
$fixture = "/tmp/$tag.php"
docker cp tests/fixtures/moodle_assistant_real_pdf.php "${container}:$fixture"
if ($LASTEXITCODE) { throw "Fixture copy failed" }
$seed = docker exec $container php $fixture seed $tag $book electronics | ConvertFrom-Json
if ($LASTEXITCODE -or !$seed.cmid) { throw "Fixture setup failed" }
$activity = $seed.cmid
$http = "tests/moodle_plus_assistant_real_http.mjs"
$site = "http://127.0.0.1:19438"
node $http electronics $site student.a $activity > "$cache/lesson.ndjson"
if ($LASTEXITCODE) { throw "Electronics conversation failed" }
foreach ($i in 1..3) {
    node $http contents $site student.a $activity > "$cache/outline$i.ndjson"
    if ($LASTEXITCODE) { throw "Outline conversation failed" }
}
python tests/moodle_plus_assistant_replay_check.py "$cache/lesson.ndjson" "$cache/outline1.ndjson" "$cache/outline2.ndjson" "$cache/outline3.ndjson"
if ($LASTEXITCODE) { throw "Saved answer checks failed" }
Get-Content "$cache/lesson.ndjson", "$cache/outline1.ndjson", "$cache/outline2.ndjson", "$cache/outline3.ndjson" | Set-Content "$cache/all.ndjson" -Encoding utf8
docker exec $container php $fixture revoke $tag
if ($LASTEXITCODE) { throw "Withdrawal failed" }
node $http revoked $site student.a "$cache/all.ndjson"
if ($LASTEXITCODE) { throw "Citation access check failed" }
docker exec $container php $fixture clean $tag
```

The Python replay checker reads the saved results with no model requests. It checks thread separation, activity, question order, turn numbers, citation ordinals, all 31 heading pages and the original Zener questions. A claim about Z1 must include evidence of conduction from the continuation. The server independently checks original page text and the presence of citation coordinates.

On 2026-12-16 the shared prompts at `d1763ae` passed this student replay on Gemma 2 9B. All 107 citations opened and access was withdrawn successfully. Each outline contained 31 headings. The five-point Persian review was followed by a short, single-sentence explanation with one new citation. The figure answer used both pages 4 and 5. The four conversations used 12 local calls with 15,699 input and 677 output tokens. Citation counts vary with supported claims. These checks do not measure teaching depth.

Combine the four NDJSON files, withdraw the tagged fixture source with `revoke`, run the HTTP test's `revoked` profile against the combined file, then use `clean` for the same tag. Check that the original activity remains visible. In each of two runs all 108 citation links opened before withdrawal and withheld excerpts afterwards. Each run of four conversations used 11 local calls. The figure answer still included an English phrase in one Persian response. These local runs leave the separate hosted-model check open.
