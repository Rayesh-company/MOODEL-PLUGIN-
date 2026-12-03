import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdirSync, writeFileSync } from 'node:fs';
import { resolve } from 'node:path';

const speechVersion = '1.52.0';
const sampleRateHz = 16_000;
const bytesPerSample = 2;
const maxDurationMs = 60_000;
const maxBytes = 2 * 1024 * 1024;
const format = { mimeType: 'audio/wav', codec: 'pcm_s16le', sampleRateHz, channels: 1, bitsPerSample: 16 };
const corpus = [
    {
        id: 'persian-geometry',
        utterances: [
            { language: 'fa', text: 'برای یافتن مساحت دایره، شعاع را اندازه می‌گیریم.' },
            { language: 'fa', text: 'مساحت دایره برابر با عدد پی ضربدر مربع شعاع است.' },
        ],
        expectedTerms: [{ language: 'fa', text: 'مساحت دایره' }, { language: 'fa', text: 'شعاع' }],
    },
    {
        id: 'mixed-gradient',
        utterances: [
            { language: 'fa', text: 'مشتق آهنگ تغییر تابع را نشان می‌دهد.' },
            { durationMs: 1200 },
            { language: 'en', text: 'Gradient descent uses a learning rate.' },
            { language: 'fa', text: 'نرخ یادگیری اندازهٔ گام را تعیین می‌کند.' },
        ],
        expectedTerms: [
            { language: 'fa', text: 'مشتق' },
            { language: 'en', text: 'Gradient descent' },
            { language: 'en', text: 'learning rate' },
            { language: 'fa', text: 'نرخ یادگیری' },
        ],
    },
];

/** Execute an exact local command without a shell or network access. */
function run([program, ...prefix], args, input) {
    const result = spawnSync(program, [...prefix, ...args], { input, maxBuffer: 8 * maxBytes, timeout: 30_000 });
    if (result.error) {
        throw result.error;
    }
    if (result.status !== 0) {
        throw new Error(`${program} exited ${result.status}: ${result.stderr.toString('utf8').trim()}`);
    }
    return result.stdout;
}

/** eSpeak may be native or an explicit local wrapper such as WSL. */
function speechCommand() {
    const command = JSON.parse(process.env.RAYESH_ESPEAK_COMMAND ?? '["espeak-ng"]');
    assert.ok(Array.isArray(command) && command.length > 0 && command.every((arg) => typeof arg === 'string' && arg));
    const version = run(command, ['--version']).toString('utf8').match(/eSpeak NG text-to-speech: ([\d.]+)/)?.[1];
    assert.equal(version, speechVersion, `Use the pinned eSpeak NG ${speechVersion} build.`);
    return command;
}

function pcmFrames(ms) {
    return ms * (sampleRateHz / 1000);
}

/** Normalizes resampled speech to whole milliseconds for exact manifest ranges. */
function speechPcm(speech, ffmpeg, item) {
    const spoken = run(speech, ['-v', item.language, '-s', '135', '--stdout', '--stdin'], Buffer.from(`${item.text}\n`, 'utf8'));
    const raw = run(ffmpeg, ['-hide_banner', '-loglevel', 'error', '-i', 'pipe:0', '-map', '0:a:0', '-ar', String(sampleRateHz),
        '-ac', '1', '-codec:a', 'pcm_s16le', '-f', 's16le', 'pipe:1'], spoken);
    assert.ok(raw.length > 0 && raw.length % bytesPerSample === 0, 'Synthesized audio did not contain complete PCM frames.');
    const durationMs = Math.ceil(raw.length / (bytesPerSample * pcmFrames(1)));
    const pcm = Buffer.alloc(pcmFrames(durationMs) * bytesPerSample);
    raw.copy(pcm);
    return { durationMs, pcm };
}

/** Write only the RIFF format and data chunks so tool metadata never enters the recording. */
function wave(pcm) {
    const header = Buffer.alloc(44);
    header.write('RIFF', 0);
    header.writeUInt32LE(36 + pcm.length, 4);
    header.write('WAVEfmt ', 8);
    header.writeUInt32LE(16, 16);
    header.writeUInt16LE(1, 20);
    header.writeUInt16LE(format.channels, 22);
    header.writeUInt32LE(sampleRateHz, 24);
    header.writeUInt32LE(sampleRateHz * bytesPerSample, 28);
    header.writeUInt16LE(bytesPerSample, 32);
    header.writeUInt16LE(format.bitsPerSample, 34);
    header.write('data', 36);
    header.writeUInt32LE(pcm.length, 40);
    return Buffer.concat([header, pcm]);
}

function recording(speech, ffmpeg, clip) {
    const segments = [];
    const missingRanges = [];
    const buffers = [];
    let startMs = 0;
    for (const item of clip.utterances) {
        const { durationMs, pcm } = item.language ? speechPcm(speech, ffmpeg, item) : {
            durationMs: item.durationMs, pcm: Buffer.alloc(pcmFrames(item.durationMs) * bytesPerSample),
        };
        const endMs = startMs + durationMs;
        if (item.language) {
            segments.push({ startMs, endMs, language: item.language, text: item.text });
        } else {
            missingRanges.push({ startMs, endMs });
        }
        buffers.push(pcm);
        startMs = endMs;
    }
    const wav = wave(Buffer.concat(buffers));
    assert.ok(startMs > 0 && startMs <= maxDurationMs && wav.length <= maxBytes);
    for (const { language, text } of clip.expectedTerms) {
        assert.ok(segments.some((segment) => segment.language === language && segment.text.includes(text)), `Missing term: ${text}`);
    }
    return {
        wav,
        metadata: {
            id: clip.id, filename: `${clip.id}.wav`, sha256: createHash('sha256').update(wav).digest('hex'),
            bytes: wav.length, durationMs: startMs, languages: [...new Set(segments.map(({ language }) => language))],
            requestedRange: { startMs: 0, endMs: startMs }, segments, expectedTerms: clip.expectedTerms, missingRanges,
        },
    };
}

function verifyWave(ffprobe, path, metadata) {
    const probe = JSON.parse(run(ffprobe, ['-v', 'error', '-show_entries',
        'stream=codec_name,channels,sample_rate,bits_per_sample:format=format_name,duration,size', '-of', 'json', path]));
    assert.equal(probe.streams.length, 1);
    const stream = probe.streams[0];
    assert.equal(probe.format.format_name, 'wav');
    assert.equal(stream.codec_name, format.codec);
    assert.equal(stream.channels, format.channels);
    assert.equal(Number(stream.sample_rate), sampleRateHz);
    assert.equal(stream.bits_per_sample, format.bitsPerSample);
    assert.equal(Math.round(Number(probe.format.duration) * 1000), metadata.durationMs);
    assert.equal(Number(probe.format.size), metadata.bytes);
}

function verifyReference(wav, metadata) {
    const ranges = [
        ...metadata.segments.map((range) => ({ ...range, speech: true })),
        ...metadata.missingRanges.map((range) => ({ ...range, speech: false })),
    ].sort((a, b) => a.startMs - b.startMs);
    let positionMs = 0;
    for (const { startMs, endMs, speech } of ranges) {
        assert.ok(startMs === positionMs && endMs > startMs, 'Reference ranges overlap or omit audio.');
        const from = 44 + pcmFrames(startMs) * bytesPerSample;
        const to = 44 + pcmFrames(endMs) * bytesPerSample;
        assert.equal(wav.subarray(from, to).some((byte) => byte !== 0), speech, 'Reference range has unexpected signal coverage.');
        positionMs = endMs;
    }
    assert.equal(positionMs, metadata.durationMs);
}

const [output, ...extra] = process.argv.slice(2);
assert.ok(output && extra.length === 0, 'Usage: node generate.mjs OUTPUT_DIRECTORY');
const speech = speechCommand();
const ffmpeg = [process.env.RAYESH_FFMPEG ?? 'ffmpeg'];
const ffprobe = [process.env.RAYESH_FFPROBE ?? 'ffprobe'];
const versions = {
    espeakNg: speechVersion,
    ffmpeg: run(ffmpeg, ['-version']).toString('utf8').split(/\r?\n/, 1)[0].split(' ')[2],
    ffprobe: run(ffprobe, ['-version']).toString('utf8').split(/\r?\n/, 1)[0].split(' ')[2],
};
const recordings = corpus.map((clip) => recording(speech, ffmpeg, clip));
mkdirSync(output, { recursive: true });
for (const { wav, metadata } of recordings) {
    verifyReference(wav, metadata);
    const target = resolve(output, metadata.filename);
    writeFileSync(target, wav, { flag: 'wx' });
    verifyWave(ffprobe, target, metadata);
}
const manifest = { schemaVersion: 1, format, tools: versions, recordings: recordings.map(({ metadata }) => metadata) };
writeFileSync(resolve(output, 'manifest.json'), `${JSON.stringify(manifest, null, 2)}\n`, { flag: 'wx' });
console.log(`Verified ${recordings.length} synthetic WAV recordings and wrote the digest-keyed manifest.`);
