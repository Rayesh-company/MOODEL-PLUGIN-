<?php
namespace local_rayeshcore;

/** Retrieve and cache AvalAI embeddings for exact, released Moodle revisions. */
final class avalai_embeddings {
    private const MODEL = 'models/gemini-embedding-001';
    private const DIMENSIONS = 256;
    // Increment when the provider changes the meaning of vectors under the same model name and dimensions.
    private const SPACE_REVISION = 1;

    private static function key(int $courseid, array $identity): string {
        return hash('sha256', implode('/', [$courseid, $identity['publicationId'],
            $identity['artifactRevisionId'], $identity['sourceRevisionId'], $identity['fingerprint']]));
    }

    private static function cached_vectors(\cache $cache, string $key, array $space): ?array {
        $entry = $cache->get($key);
        if (($entry['space'] ?? null) !== $space || !is_array($entry['vectors'] ?? null)) {
            return null;
        }
        return $entry['vectors'];
    }

    public static function forget(int $courseid, array $identity): void {
        \cache::make('local_rayeshcore', 'avalaivectors')->delete(self::key($courseid, $identity));
    }

    public static function document(int $courseid, array $snapshot, ?callable $beforedispatch = null): array {
        $key = self::key($courseid, $snapshot);
        $cache = \cache::make('local_rayeshcore', 'avalaivectors');
        $space = [self::MODEL, self::DIMENSIONS, self::SPACE_REVISION];
        $vectors = self::cached_vectors($cache, $key, $space);
        if ($vectors !== null) {
            return $vectors;
        }
        $lock = null;
        if ($beforedispatch !== null) {
            // Search reauthorizes source access inside the fill. Indexing already holds the source lock,
            // so it does not wait on a search fill that may need that lock.
            $lock = \core\lock\lock_config::get_lock_factory('local_rayeshcore_embedding_fill')->get_lock($key, 10);
            if (!$lock) {
                throw new \moodle_exception('processingunavailable', 'local_rayeshcore');
            }
        }
        try {
            // Another request may have finished the build while this request waited for the lock.
            $vectors = self::cached_vectors($cache, $key, $space);
            if ($vectors === null) {
                $vectors = self::vectors(array_column($snapshot['segments'], 'text'), 'RETRIEVAL_DOCUMENT', $beforedispatch);
                $cache->set($key, ['space' => $space, 'vectors' => $vectors]);
            }
            return $vectors;
        } finally {
            $lock?->release();
        }
    }

    public static function vectors(array $texts, string $task, ?callable $beforedispatch = null): array {
        $vectors = [];
        foreach (array_chunk($texts, 16) as $batch) {
            $requests = array_map(static fn($text) => ['model' => self::MODEL, 'taskType' => $task,
                'outputDimensionality' => self::DIMENSIONS, 'content' => ['parts' => [['text' => $text]]]], $batch);
            $result = \local_aiquizgen\ai_service::embed_batch($requests, $beforedispatch);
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
