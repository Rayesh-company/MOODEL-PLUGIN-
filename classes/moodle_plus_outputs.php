<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_aiquizgen;

/** Serves authorized source revisions and stores outputs with their dependencies. */
final class moodle_plus_outputs {
    private const TABLE = 'local_aiquizgen_mpoutput';
    private const DEPENDENCY_TABLE = 'local_aiquizgen_mpdep';
    public const MAX_TEXT_BYTES = 262144;
    public const MAX_OUTPUT_BYTES = 524288;
    public const MAX_PDF_BYTES = 12582912;
    public const MAX_PDF_PAGES = 500;
    public const MAX_STREAMED_PDF_BYTES = 100 * 1024 * 1024;
    public const MAX_MEDIA_BYTES = 67108864;

    private readonly moodle_plus_files $files;

    /** @param \stdClass $course The authorized Moodle course */
    public function __construct(private readonly \stdClass $course) {
        $this->files = new moodle_plus_files($course);
    }

    /** Get exact source revisions and optionally prepare their full usable text. */
    public function sources(string $notebook, array $ids, bool $prepare = false): array {
        $items = [];
        $size = 0;
        foreach ($ids as $id) {
            $reference = $this->files->reference($id, $notebook);
            if (!$reference) {
                return ['status' => 404];
            }
            $meta = $reference['metadata'];
            $item = ['id' => $meta['id'], 'revision' => $meta['revision'], 'filename' => $meta['filename']];
            if ($prepare) {
                $file = $reference['file'];
                if ($file->get_mimetype() !== 'text/plain') {
                    return ['status' => 415];
                }
                $size += $file->get_filesize();
                if ($size > self::MAX_TEXT_BYTES) {
                    return ['status' => 413];
                }
                $text = $file->get_content();
                if (!preg_match('//u', $text)) {
                    return ['status' => 415];
                }
                if (str_starts_with($text, "\xEF\xBB\xBF")) {
                    $text = substr($text, 3);
                }
                $item['text'] = str_replace(["\r\n", "\r"], "\n", $text);
            }
            $items[] = $item;
        }
        return ['status' => 200, 'sources' => $items];
    }

    /** Relay only the requested, currently accessible PDF revision over the private gateway connection. */
    public function pdf(string $notebook, int $id, string $revision, bool $stream = false): array {
        $reference = $this->files->reference($id, $notebook);
        if (!$reference || !hash_equals($reference['metadata']['revision'], $revision)) {
            return ['status' => 404];
        }
        $file = $reference['file'];
        if ($file->get_mimetype() !== 'application/pdf') {
            return ['status' => 415];
        }
        if ($file->get_filesize() > ($stream ? self::MAX_STREAMED_PDF_BYTES : self::MAX_PDF_BYTES)) {
            return ['status' => 413];
        }
        if ($stream) {
            return ['status' => 200, 'file' => $file];
        }
        return ['status' => 200, 'pdf' => base64_encode($file->get_content()), 'filename' => $file->get_filename()];
    }

    /** Resolve an exact authorized recording revision before opening its bytes. */
    public function media(string $notebook, int $id, string $revision): array {
        $reference = $this->files->reference($id, $notebook);
        if (!$reference || !hash_equals($reference['metadata']['revision'], $revision)) {
            return ['status' => 404];
        }
        $file = $reference['file'];
        $mime = $file->get_mimetype();
        if (!str_starts_with($mime, 'audio/') && !str_starts_with($mime, 'video/') && $mime !== 'application/ogg') {
            return ['status' => 415];
        }
        if ($file->get_filesize() > self::MAX_MEDIA_BYTES) {
            return ['status' => 413];
        }
        return ['status' => 200, 'file' => $file];
    }

    /** Record a generated result after checking that every recorded source is still authorized. */
    public function store(string $notebook, array $proof, array $definition, string $text): ?array {
        global $DB;

        if (!$this->sources_are_current($notebook, $proof)) {
            return null;
        }
        $record = (object) [
            'courseid' => $this->course->id,
            'notebookid' => $notebook,
            'transformationid' => $definition['id'],
            'definitionrev' => $definition['revision'],
            'modelid' => $definition['model'] !== '' ? $definition['model'] : null,
            'title' => \core_text::substr($definition['title'], 0, 255),
            'body' => $text,
            'timecreated' => time(),
        ];
        $transaction = $DB->start_delegated_transaction();
        $record->id = $DB->insert_record(self::TABLE, $record);
        foreach ($proof as $source) {
            $selection = array_intersect_key($source, array_flip(['profile', 'pages', 'mediaRun', 'clips']));
            $DB->insert_record(self::DEPENDENCY_TABLE, (object) [
                'outputid' => $record->id,
                'referenceid' => $source['id'],
                'contenthash' => $source['revision'],
                'sourceselection' => $selection ? json_encode($selection, JSON_THROW_ON_ERROR) : null,
            ]);
        }
        $transaction->allow_commit();
        return self::describe($record);
    }

    /** List metadata only for results whose dependencies can all still be used. */
    public function list(string $notebook): array {
        global $DB;

        $outputs = [];
        $conditions = ['courseid' => $this->course->id, 'notebookid' => $notebook];
        $fields = 'id, title, transformationid, definitionrev, modelid, timecreated';
        foreach ($DB->get_records(self::TABLE, $conditions, 'id DESC', $fields) as $record) {
            if ($this->sources_are_current($notebook, self::proof((int) $record->id))) {
                $outputs[] = self::describe($record);
            }
        }
        return $outputs;
    }

    /** Read output text only after checking all dependencies for this actor. */
    public function read(string $notebook, int $id): ?array {
        global $DB;

        $record = $DB->get_record(self::TABLE, ['id' => $id, 'courseid' => $this->course->id, 'notebookid' => $notebook]);
        if (!$record) {
            return null;
        }
        $proof = self::proof($id);
        if (!$this->sources_are_current($notebook, $proof)) {
            return null;
        }
        return self::describe($record) + [
            'text' => $record->body,
            'pdfSources' => array_values(array_filter($proof, static fn($source) => isset($source['pages']))),
            'mediaSources' => array_values(array_filter($proof, static fn($source) => isset($source['clips']))),
        ];
    }

    /** Return just one cited passage for a released Page with a teacher-enabled evidence link. */
    public function study_excerpt(\stdClass $cm, int $item, string $language): ?array {
        global $DB;

        $receipt = $DB->get_record('local_aiquizgen_mpexport', ['courseid' => $this->course->id, 'cmid' => $cm->id]);
        if (!$receipt || !$receipt->timereleased || $cm->modname !== 'page' || $cm->deletioninprogress) {
            return null;
        }
        $page = $DB->get_record('page', ['id' => $cm->instance, 'course' => $this->course->id]);
        $url = moodle_plus_study::url($cm->id, $item, $language);
        // The native Page is the publication record. A removed link must stop working too.
        if (!$page || !str_contains($page->content, 'href="' . $url->out() . '"')) {
            return null;
        }
        $id = (int) $receipt->outputid;
        $notebook = $DB->get_field(self::TABLE, 'notebookid', ['id' => $id, 'courseid' => $this->course->id]);
        $output = $notebook ? $this->read($notebook, $id) : null;
        if (!$output || !hash_equals($receipt->bodyhash, hash('sha256', $output['text']))) {
            return null;
        }
        $citation = moodle_plus_study::parse($output)['items'][$item]['citation'] ?? null;
        if (!$citation) {
            return null;
        }
        $matches = [];
        foreach (self::proof($id) as $proof) {
            $ref = $this->files->reference($proof['id'], $notebook);
            if (!$ref || !hash_equals($ref['metadata']['revision'], $proof['revision'])) {
                return null;
            }
            $file = $ref['metadata'];
            $filename = preg_replace('/\s+/u', ' ', trim($file['filename']));
            if (str_starts_with($citation, $filename . ' · ')) {
                $matches[] = $file;
            }
        }
        if (count($matches) !== 1) {
            return null;
        }
        $file = $matches[0];
        $source = new \moodle_url('/mod/' . $file['kind'] . '/view.php', ['id' => $file['cmid']]);
        if ($file['kind'] === 'folder') {
            $source = \moodle_url::make_pluginfile_url(\context_module::instance($file['cmid'])->id,
                'mod_folder', 'content', 0, $file['path'], $file['filename'], true);
        }
        return ['citation' => $citation, 'url' => $source];
    }

    /** Return false for a missing, changed, or inaccessible dependency. */
    public function sources_are_current(string $notebook, array $proof): bool {
        if (!$proof) {
            return false;
        }
        $current = $this->sources($notebook, array_column($proof, 'id'));
        if ($current['status'] !== 200 || count($proof) !== count($current['sources'])) {
            return false;
        }
        foreach ($current['sources'] as $index => $source) {
            if ($source['id'] !== $proof[$index]['id'] || !hash_equals($source['revision'], $proof[$index]['revision'])) {
                return false;
            }
        }
        return true;
    }

    /** Retrieve the exact source proof associated with an output. */
    private static function proof(int $id): array {
        global $DB;

        return array_values(array_map(
            static fn($row) => ['id' => (int) $row->referenceid, 'revision' => $row->contenthash]
                + ($row->sourceselection === null ? [] : json_decode($row->sourceselection, true, 4, JSON_THROW_ON_ERROR)),
            $DB->get_records(self::DEPENDENCY_TABLE, ['outputid' => $id], 'id ASC')
        ));
    }

    /** Serialize the result's public metadata without its body or dependency record IDs. */
    private static function describe(\stdClass $record): array {
        return [
            'id' => (int) $record->id,
            'title' => $record->title,
            'transformationId' => $record->transformationid,
            'definitionRevision' => $record->definitionrev,
            'modelId' => $record->modelid,
            'created' => (int) $record->timecreated,
        ];
    }
}
