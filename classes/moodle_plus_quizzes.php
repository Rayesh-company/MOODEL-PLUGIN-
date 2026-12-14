<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_aiquizgen;

/** Stores typed Quiz Drafts and protects them with current source permissions. */
final class moodle_plus_quizzes {
    public const TABLE = 'local_aiquizgen_mpquiz';

    public function __construct(private readonly \stdClass $course) {
    }

    /** Return gateway-only draft records with Moodle source access checked. */
    public function get(string $notebook, int $id): ?\stdClass {
        global $DB;
        $row = $DB->get_record(self::TABLE, ['id' => $id, 'courseid' => $this->course->id, 'notebookid' => $notebook]);
        return $row && $this->current($notebook, self::decode($row->proof)) ? $row : null;
    }

    /** A local request key makes retries safe after the result has been stored. */
    public function find(string $notebook, string $key): ?\stdClass {
        global $DB;
        $id = $DB->get_field(self::TABLE, 'id', ['courseid' => $this->course->id, 'notebookid' => $notebook, 'requestkey' => $key]);
        return $id ? $this->get($notebook, (int) $id) : null;
    }

    /** List metadata and gateway-only source proofs, without question text. */
    public function list(string $notebook): array {
        global $DB;
        $rows = $DB->get_records(self::TABLE, ['courseid' => $this->course->id, 'notebookid' => $notebook],
            'id DESC', 'id, proof, title, revision, approved, cmid, released', 0, 100);
        $result = [];
        foreach ($rows as $row) {
            if ($this->current($notebook, self::decode($row->proof))) {
                $result[] = self::describe($row, false);
            }
        }
        return $result;
    }

    /** Persist the exact source proof, settings, and Open Notebook Profile used by the run. */
    public function create(string $notebook, array $data): ?\stdClass {
        global $DB;
        $lock = self::lock('request-' . $this->course->id . '-' . $data['key']);
        if (!$lock) {
            throw new \RuntimeException('quiz creation lock');
        }
        try {
            $existing = $this->find($notebook, $data['key']);
            if ($existing) {
                return $existing;
            }
            if (!$this->current($notebook, $data['proof'])) {
                return null;
            }
            $questions = moodle_plus_quiz_questions::clean($data['questions']);
            $row = (object) [
                'courseid' => $this->course->id, 'notebookid' => $notebook, 'requestkey' => $data['key'],
                'title' => \core_text::substr($data['snapshot']['title'], 0, 255), 'revision' => 1, 'approved' => 0,
                'proof' => self::encode($data['proof']), 'selection' => self::encode($data['selection']),
                'options' => self::encode($data['options']), 'snapshot' => self::encode($data['snapshot']),
                'questions' => self::encode($questions), 'cmid' => 0, 'released' => 0, 'timecreated' => time(),
            ];
            $row->id = $DB->insert_record(self::TABLE, $row);
            return $row;
        } finally {
            $lock->release();
        }
    }

    /** Replace the reviewed list or approve the exact current revision. */
    public function review(string $notebook, int $id, int $revision, ?array $questions): array {
        global $DB;
        $lock = self::lock((string) $id);
        if (!$lock) {
            return ['status' => 409];
        }
        try {
            $row = $this->get($notebook, $id);
            if (!$row) {
                return ['status' => 404];
            }
            if ((int) $row->revision !== $revision || $row->cmid) {
                return ['status' => 409];
            }
            if ($questions === null) {
                $row->approved = $revision;
            } else {
                $row->questions = self::encode(moodle_plus_quiz_questions::clean($questions));
                $row->revision = $revision + 1;
                $row->approved = 0;
            }
            $DB->update_record(self::TABLE, $row);
            return ['status' => 200, 'draft' => self::describe($row)];
        } finally {
            $lock->release();
        }
    }

    private function current(string $notebook, array $proof): bool {
        return !empty($proof['moodle'])
            ? (new moodle_plus_outputs($this->course))->sources_are_current($notebook, $proof['moodle'])
            : !empty($proof['notebook']);
    }

    public static function lock(string $key): ?\core\lock\lock {
        return \core\lock\lock_config::get_lock_factory('local_aiquizgen_mpquiz')->get_lock($key, 5) ?: null;
    }

    public static function encode(array $value): string {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public static function decode(string $value): array {
        return json_decode($value, true, 16, JSON_THROW_ON_ERROR);
    }

    /** Include private generation context only on the gateway connection. */
    public static function describe(\stdClass $row, bool $detail = true): array {
        $data = [
            'id' => (int) $row->id, 'title' => $row->title, 'revision' => (int) $row->revision,
            'approved' => (int) $row->approved, 'proof' => self::decode($row->proof),
            'cmid' => (int) $row->cmid, 'released' => (bool) $row->released,
        ];
        if ($detail) {
            foreach (['selection', 'options', 'snapshot', 'questions'] as $name) {
                $data[$name] = self::decode($row->$name);
            }
        }
        return $data;
    }
}
