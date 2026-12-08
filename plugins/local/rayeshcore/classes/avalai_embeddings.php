<?php
namespace local_rayeshcore;

/** Retrieve and cache AvalAI embeddings for exact, released Moodle revisions. */
final class avalai_embeddings {
    private const MODEL = 'models/gemini-embedding-001';
    private const DIMENSIONS = 256;

    private static function key(int $courseid, array $identity): string {
        return hash('sha256', implode('/', [self::MODEL, self::DIMENSIONS, $courseid, $identity['publicationId'],
            $identity['artifactRevisionId'], $identity['sourceRevisionId'], $identity['fingerprint']]));
    }

    public static function forget(int $courseid, array $identity): void {
        \cache::make('local_rayeshcore', 'avalaivectors')->delete(self::key($courseid, $identity));
    }

    public static function document(int $courseid, array $snapshot): array {
        $key = self::key($courseid, $snapshot);
        $cache = \cache::make('local_rayeshcore', 'avalaivectors');
        $vectors = $cache->get($key);
        if ($vectors === false) {
            $vectors = self::vectors(array_column($snapshot['segments'], 'text'), 'RETRIEVAL_DOCUMENT');
            $cache->set($key, $vectors);
        }
        return $vectors;
    }

    public static function vectors(array $texts, string $task): array {
        $vectors = [];
        foreach (array_chunk($texts, 16) as $batch) {
            $requests = array_map(static fn($text) => ['model' => self::MODEL, 'taskType' => $task,
                'outputDimensionality' => self::DIMENSIONS, 'content' => ['parts' => [['text' => $text]]]], $batch);
            $result = \local_aiquizgen\ai_service::embed_batch($requests);
            if (count($result) !== count($batch)) {
                throw new \moodle_exception('processingunavailable', 'local_rayeshcore');
            }
            foreach ($result as $embedding) {
                $values = $embedding['values'] ?? [];
                if (!is_array($values) || !array_is_list($values) || count($values) !== self::DIMENSIONS ||
                        count(array_filter($values, static fn($v) => is_float($v) || is_int($v))) !== self::DIMENSIONS) {
                    throw new \moodle_exception('processingunavailable', 'local_rayeshcore');
                }
                $norm = sqrt(array_sum(array_map(static fn($v) => $v * $v, $values)));
                if (!is_finite($norm) || $norm <= 0) {
                    throw new \moodle_exception('processingunavailable', 'local_rayeshcore');
                }
                $vectors[] = array_map(static fn($v) => $v / $norm, $values);
            }
        }
        return $vectors;
    }
}
