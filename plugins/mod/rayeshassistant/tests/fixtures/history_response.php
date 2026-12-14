<?php
// Run with php plugins/mod/rayeshassistant/tests/fixtures/history_response.php.
// This fixture exercises persistence and replay through the public history interface.
namespace {
    if (PHP_SAPI !== 'cli') {
        exit(1);
    }
    define('DAYSECS', 86400);
    final class history_database {
        public array $rows = [];
        public function insert_record(string $table, object $record): int {
            $record->id = count($this->rows) + 1;
            $this->rows[$record->id] = $record;
            return $record->id;
        }
        public function get_records_select(string $table, string $where, array $params, mixed ...$unused): array {
            return array_filter($this->rows, static fn($row) =>
                $row->assistantid === $params[0] && $row->userid === $params[1] && $row->timecreated > $params[2]);
        }
    }
    function check(bool $valid, string $message): void {
        if (!$valid) {
            throw new \RuntimeException($message);
        }
    }
}
namespace core\lock {
    final class lock_config {
        public static function get_lock_factory(string $type): self {
            return new self();
        }
        public function get_lock(string $key, int $timeout): self {
            return $this;
        }
        public function release(): void {}
    }
}
namespace mod_rayeshassistant {
    final class activity {
        public static int $retentiondays = 7;
        public static function require_view(int $cmid): array {
            return ['instance' => (object) ['id' => 1, 'mode' => 'explain', 'retentiondays' => self::$retentiondays],
                'course' => (object) ['id' => 3]];
        }
        public static function refresh_view(int $cmid): array {
            return self::require_view($cmid);
        }
        public static function publication_ids(int $id): array {
            return [5];
        }
    }
    final class assessment_policy {
        public static bool $blocked = false;
        public static function blocks(int $courseid): bool {
            return self::$blocked;
        }
    }
    final class answer {
        public static function release_buffered(int $cmid, array $response): array {
            return $response;
        }
        public static function outcome(string $status, string $mode): array {
            return ['status' => $status, 'mode' => $mode, 'citations' => []];
        }
    }
}
namespace local_rayeshcore {
    final class course_knowledge {
        public static bool $available = true;
        public static function reauthorize_history(int $courseid, array $turns, array $scope): array {
            return array_map(static fn($anchors) => self::$available ? $anchors : [], $turns);
        }
    }
}
namespace {
    $clarification = '/classes/assistant_clarification.php';
    $checkout = dirname(__DIR__, 5) . $clarification;
    require is_file($checkout) ? $checkout : dirname(__DIR__, 4) . '/local/aiquizgen' . $clarification;
    require __DIR__ . '/../../classes/conversation_history.php';
    $DB = new history_database();
    $USER = (object) ['id' => 2];
    $anchor = ['publicationId' => 5, 'artifactRevisionId' => 9, 'sourceRevisionId' => 1,
        'fingerprint' => str_repeat('a', 64), 'startMs' => 0, 'endMs' => 1000, 'language' => 'fa',
        'text' => 'Private source passage', 'cmid' => 4];
    $response = ['status' => 'grounded', 'mode' => 'explain', 'citations' => [$anchor],
        'answer' => 'Course explanation [1].', 'general' => 'Additional general explanation.'];
    \mod_rayeshassistant\conversation_history::remember(12, 'Explain the course concept', $response);
    $history = \mod_rayeshassistant\conversation_history::read(12);
    check($history[0]['response']['answer'] === $response['answer'], 'Generated answer was lost on replay.');
    check($history[0]['response']['general'] === $response['general'], 'Supplement was lost on replay.');
    check(!str_contains($DB->rows[1]->citationsjson, 'Private source passage'), 'Raw source duplicated in anchor storage.');

    $clarify = ['status' => 'clarify', 'mode' => 'explain', 'citations' => [$anchor], 'clarification' => 'comparison'];
    \mod_rayeshassistant\conversation_history::remember(12, 'System', $clarify);
    check(\mod_rayeshassistant\conversation_history::read(12)[1]['response']['clarification'] === $clarify['clarification'],
        'The clarification option was lost on replay.');
    $DB->rows[2]->answerjson = json_encode(['clarification' => 'Legacy free-form clarification.'], JSON_THROW_ON_ERROR);
    check(\mod_rayeshassistant\conversation_history::read(12)[1]['response']['clarification'] === 'details',
        'Replay used free-form clarification from older history.');
    \local_rayeshcore\course_knowledge::$available = false;
    foreach (\mod_rayeshassistant\conversation_history::read(12) as $turn) {
        check($turn['response'] === \mod_rayeshassistant\answer::outcome('historyrestricted', 'explain'),
            'Revoked source access exposed retained answer text.');
    }
    \local_rayeshcore\course_knowledge::$available = true;
    $DB->rows[1]->answerjson = null;
    $legacy = \mod_rayeshassistant\conversation_history::read(12)[0]['response'];
    check($legacy['status'] === 'grounded' && !isset($legacy['answer']), 'Legacy history failed to replay.');

    \mod_rayeshassistant\assessment_policy::$blocked = true;
    check(\mod_rayeshassistant\conversation_history::read(12) === [], 'Protected assessment exposed stored answers.');
    \mod_rayeshassistant\assessment_policy::$blocked = false;
    $USER->id = 7;
    check(\mod_rayeshassistant\conversation_history::read(12) === [], 'Another user could read retained answers.');
    $USER->id = 2;
    \mod_rayeshassistant\activity::$retentiondays = 0;
    \mod_rayeshassistant\conversation_history::remember(12, 'Disabled history', $response);
    check(count($DB->rows) === 2 && \mod_rayeshassistant\conversation_history::read(12) === [],
        'Disabled retention stored or displayed an answer.');
    echo "History response fixture passed.\n";
}
