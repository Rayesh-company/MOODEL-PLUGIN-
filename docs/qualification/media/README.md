# Synthetic media qualification

The local corpus contains two original teaching excerpts generated offline with eSpeak NG 1.52.0 and normalized with FFmpeg. Use it to verify the transfer and transcript contracts in the pinned Moodle 5.3.1 qualification stack. [eSpeak NG 1.52.0](https://github.com/espeak-ng/espeak-ng/releases/tag/1.52.0) · [Supported voices](https://github.com/espeak-ng/espeak-ng/blob/master/docs/languages.md)

## Generate the recordings

Use Node.js 22, eSpeak NG 1.52.0 with the `fa` and `en` voice data, FFmpeg and ffprobe. Ensure the binaries are on `PATH`. Use `RAYESH_ESPEAK_COMMAND` with a JSON array of executable and prefix arguments for a local wrapper such as WSL. `RAYESH_FFMPEG` and `RAYESH_FFPROBE` can point to specific binaries. Supply an empty output directory outside the repository.

```sh
node docs/qualification/media/generate.mjs /path/to/empty/output
```

The generator verifies the format with ffprobe and verifies that the manifest intervals partition the recording. Every reference speech interval contains a signal, and the deliberate gap is silent. It writes the WAV files and a `manifest.json` holding their exact SHA-256 digests, languages, range boundaries, reference text and expected terms. Use the generated WAV files and their matching manifest together. [Verified reference manifest](manifest.json)

## Local media contract

Use a locally stored primary file in a Moodle File activity under `mod_resource/content`, item `0`. The file must have MIME type `audio/wav` and verified RIFF/WAVE PCM signed 16-bit little-endian data, one channel and 16,000 samples per second. The duration limit is 60,000 milliseconds and the complete file limit is 2 MiB. Requested and returned ranges use half-open integer millisecond intervals within the verified recording duration.

Treat source audio as `teacher_only`. At transfer, use the admitted teacher's current course and activity access, the native File permission and Rayesh source-ingest capability, and the exact still-eligible Source Revision. Keep its stream bounded. A withdrawn or replaced source, an inaccessible activity, a forged cross-course selection, an external reference, or an invalid WAV must fail before the receiver reads bytes. Keep processing copies private to the authenticated installation and the job, and remove them when they are no longer required for processing or recovery. [Moodle source guard](../../../plugins/local/rayeshcore/classes/media_source.php) · [Transfer denial fixture](../../../plugins/local/rayeshcore/tests/fixtures/media_source.php)

Use the deterministic synthetic transcription route with an operator-supplied manifest. Look up reference segments by the digest of the bytes actually received. A recording outside the trusted corpus fails closed. Keep source bytes, expected transcripts, filenames and transfer credentials out of operational logs. The corpus contains a full-coverage case and a deliberate unprocessed range that the candidate must report explicitly.

## Evidence from 2 December 2026

| Recording | Languages in order | Duration | Bytes | Expected coverage |
| --- | --- | ---: | ---: | --- |
| `persian-geometry.wav` | Persian | 10,835 ms | 346,764 | Two adjacent speech intervals covering the full recording |
| `mixed-gradient.wav` | Persian, English, Persian | 12,204 ms | 390,572 | Three speech intervals with a deliberate gap from 3,938 to 5,138 ms |

Two runs on Node.js 22.22.0, Ubuntu's eSpeak NG 1.52.0 voice data (`1.52.0+dfsg-5build1`), and Windows FFmpeg and ffprobe 9.1 produced byte-identical WAV files and manifests. Generation and probing took 1.9 and 4.1 seconds on this workstation. The known reference text exercises Persian and English math terminology and timing through the test contract. The timing measures local generation overhead, and the process incurred no external transcription charge. Recognition quality, natural code-switching, pronunciation, speaker variation, live provider latency and price need independent deployment qualification.
