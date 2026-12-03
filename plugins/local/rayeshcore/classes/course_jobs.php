<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use core\lock\lock_config;
use local_rayeshcore\privacy\processing_erasure;
use moodle_exception;
use stdClass;

/** Tracks a teacher's durable, course-scoped processing requests. */
final class course_jobs {
    /** @var string[] Moodle question types supported by the quiz drafting contract. */
    private const QUESTION_TYPES = ['truefalse', 'multichoice', 'shortanswer', 'essay', 'match', 'ordering'];
    /** @var string Active cleanup for a job that lost source eligibility. */
    private const SOURCE_CANCELLATION = 'sourcecancelpending';
    /** @var int Limit the first supported source to fit the backend JSON request budget. */
    public const MAX_TEXT_BYTES = 40000;

    /**
     * List supported question types currently available in the native Moodle editor.
     *
     * @return string[] Moodle question type identifiers
     */
    public static function available_question_types(): array {
        global $CFG;

        require_once($CFG->libdir . '/questionlib.php');
        return array_values(array_filter(self::QUESTION_TYPES, static fn(string $type): bool =>
            \question_bank::is_qtype_installed($type) && \question_bank::qtype_enabled($type)));
    }

    /**
     * Queues a processing request against an exact Source Revision.
     *
     * @param int $courseid Moodle course ID
     * @param int $sourceid Source Revision ID
     * @param string|null $submission ID supplied by the rendered form
     * @param int|null $packageid destination Learning Package for a quiz draft
     * @param array|null $configuration validated quiz settings
     * @return int local job ID
     */
    public static function enqueue(
        int $courseid,
        int $sourceid,
        ?string $submission = null,
        ?int $packageid = null,
        ?array $configuration = null,
    ): int {
        $context = studio_access::require_course($courseid);
        require_capability('local/rayeshcore:manageartifacts', $context);
        $submission ??= bin2hex(random_bytes(24));
        if (!preg_match('/\A[0-9a-f]{48}\z/', $submission)) {
            throw new moodle_exception('processinginvalid', 'local_rayeshcore');
        }
        if (($packageid === null) !== ($configuration === null)) {
            throw new moodle_exception('processinginvalid', 'local_rayeshcore');
        }
        if ($packageid !== null) {
            $package = artifact_registry::get_package($courseid, $packageid);
            $configuration = self::validate_configuration($configuration, $package->objective ?? '');
        }
        return self::record_job($courseid, $sourceid, $submission, $packageid, $configuration, 'quiz');
    }

    /** Queue one recording range as a separate media workload. */
    public static function enqueue_media(
        int $courseid,
        int $sourceid,
        string $submission,
        int $packageid,
        string $title,
        string $language,
        int $startms,
        int $endms,
    ): int {
        self::require_media_enabled();
        $recording = media_source::resolve($courseid, $sourceid);
        self::require_approved_recording($recording['fingerprint']);
        artifact_registry::get_package($courseid, $packageid);
        $title = trim($title);
        $endms = $endms ?: $recording['durationms'];
        if (!preg_match('/\A[0-9a-f]{48}\z/', $submission) || $title === '' || \core_text::strlen($title) > 255
                || !in_array($language, ['en', 'fa'], true) || $startms < 0 || $endms <= $startms
                || $endms > $recording['durationms']) {
            throw new moodle_exception('processinginvalid', 'local_rayeshcore');
        }
        return self::record_job($courseid, $sourceid, $submission, $packageid, [
            'title' => $title, 'language' => $language, 'range' => ['startMs' => $startms, 'endMs' => $endms],
        ], 'media');
    }

    /** Require the explicit Moodle-side local media processing setting. */
    public static function require_media_enabled(): void {
        if (!get_config('local_rayeshcore', 'synthetic_media_enabled')) {
            throw new moodle_exception('mediaprocessingdisabled', 'local_rayeshcore');
        }
    }

    /** Approve the exact bytes for the local synthetic processing route. */
    private static function require_approved_recording(string $fingerprint): void {
        if (!self::is_approved_recording($fingerprint)) {
            throw new moodle_exception('mediaunapproved', 'local_rayeshcore');
        }
    }

    /** Check whether this exact digest is approved for the synthetic media lane. */
    public static function is_approved_recording(?string $fingerprint): bool {
        $allowed = preg_split('/\s+/', trim((string) get_config('local_rayeshcore', 'synthetic_media_hashes')));
        return $fingerprint !== null && in_array($fingerprint, $allowed, true);
    }

    /** Write one owner- and workload-scoped admission under the shared course lock. */
    private static function record_job(
        int $courseid,
        int $sourceid,
        string $submission,
        ?int $packageid,
        ?array $configuration,
        string $workload,
    ): int {
        global $DB, $USER;

        $configurationjson = $configuration === null ? null : json_encode($configuration, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $key = substr(hash('sha256', "$courseid:$USER->id:$submission"), 0, 48);
        $lock = lock_config::get_lock_factory('local_rayeshcore_job_admission')->get_lock((string) $courseid, 3);
        if (!$lock) {
            throw new moodle_exception('processingconflict', 'local_rayeshcore');
        }
        try {
            if ($DB->record_exists('local_rayeshcore_erasure', ['requestkey' => $key])) {
                throw new moodle_exception('processingconflict', 'local_rayeshcore');
            }
            $existing = $DB->get_record('local_rayeshcore_jobs', ['requestkey' => $key, 'courseid' => $courseid, 'userid' => $USER->id]);
            if ($existing) {
                if ((int) $existing->sourceid !== $sourceid || (int) $existing->packageid !== (int) $packageid
                        || $existing->configuration !== $configurationjson || $existing->workload !== $workload) {
                    throw new moodle_exception('processingconflict', 'local_rayeshcore');
                }
                return (int) $existing->id;
            }
            if ($DB->count_records_select('local_rayeshcore_jobs', 'courseid = ? AND workload = ? AND state IN (?, ?, ?, ?, ?)',
                    [$courseid, $workload, 'pending', 'queued', 'running', 'cancelpending', self::SOURCE_CANCELLATION])
                    >= ($workload === 'media' ? 2 : 8)) {
                throw new moodle_exception('processingquota', 'local_rayeshcore');
            }
            if ($workload === 'quiz') {
                self::resolve_text($courseid, $sourceid);
            }
            $job = (object) [
                'courseid' => $courseid, 'userid' => $USER->id, 'sourceid' => $sourceid,
                'packageid' => $packageid, 'configuration' => $configurationjson,
                'requestkey' => $key, 'state' => 'pending',
                'workload' => $workload,
                'processingorigin' => processing_erasure::NOT_DISPATCHED,
                'nextdispatch' => time(), 'dispatchtries' => 0, 'timecreated' => time(), 'timemodified' => time(),
            ];
            return (int) $DB->insert_record('local_rayeshcore_jobs', $job);
        } finally {
            $lock->release();
        }
    }

    /**
     * Requests a replacement for one question in a specific current draft revision.
     *
     * @param int $courseid Moodle course ID
     * @param int $revisionid exact revision to regenerate
     * @param int $questionindex zero-based question position
     * @param string $submission ID supplied by the rendered form
     * @return int local job ID
     */
    public static function enqueue_regeneration(int $courseid, int $revisionid, int $questionindex, string $submission): int {
        global $DB;

        $revision = artifact_registry::get_revision($courseid, $revisionid);
        $draft = json_decode($revision->payloadjson, true, flags: JSON_THROW_ON_ERROR);
        if (($draft['kind'] ?? '') !== 'quiz_draft' || !isset($draft['questions'][$questionindex])) {
            throw new moodle_exception('processinginvalid', 'local_rayeshcore');
        }
        $artifact = $DB->get_record('local_rayeshcore_artifacts', ['id' => $revision->artifactid], 'id, title, packageid', MUST_EXIST);
        return self::enqueue($courseid, (int) $draft['sourceRevisionId'], $submission, (int) $artifact->packageid, [
            'title' => $artifact->title, 'language' => $draft['language'], 'count' => 1,
            'types' => [$draft['questions'][$questionindex]['qtype']],
            'baserevision' => $revisionid, 'questionindex' => $questionindex, 'variant' => (int) $revision->revisionno,
        ]);
    }

    /**
     * Lists only the current teacher's jobs within their course.
     *
     * @param int $courseid Moodle course ID
     * @param int|null $packageid selected Learning Package
     * @return array
     */
    public static function list_owned(int $courseid, ?int $packageid = null): array {
        global $DB, $USER;

        studio_access::require_course($courseid);
        $scope = ['courseid' => $courseid, 'userid' => $USER->id];
        if ($packageid !== null) {
            $scope['packageid'] = $packageid;
        }
        return $DB->get_records('local_rayeshcore_jobs', $scope, 'id DESC',
            'id, sourceid, packageid, revisionid, workload, state, timecreated', 0, 100);
    }

    /**
     * Requests cancellation without depending on the browser or a backend receipt.
     *
     * @param int $courseid Moodle course ID
     * @param int $jobid Moodle processing job ID
     */
    public static function request_cancellation(int $courseid, int $jobid): void {
        global $DB, $USER;

        $context = studio_access::require_course($courseid);
        require_capability('local/rayeshcore:manageartifacts', $context);
        $lock = lock_config::get_lock_factory('local_rayeshcore_jobs')->get_lock((string) $jobid, 3);
        if (!$lock) {
            throw new moodle_exception('processingconflict', 'local_rayeshcore');
        }
        try {
            $job = $DB->get_record('local_rayeshcore_jobs', ['id' => $jobid, 'courseid' => $courseid, 'userid' => $USER->id]);
            if (!$job) {
                throw new moodle_exception('processingnotfound', 'local_rayeshcore');
            }
            if (in_array($job->state, ['cancelpending', 'cancelled', self::SOURCE_CANCELLATION], true)) {
                return;
            }
            if (!self::cancellable($job->state)) {
                throw new moodle_exception('processingconflict', 'local_rayeshcore');
            }
            $job->dispatchtries = 0;
            self::save_state($job, 'cancelpending', time());
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether an active local state can receive a new cancellation request.
     *
     * @param string $state canonical state
     * @return bool
     */
    public static function cancellable(string $state): bool {
        return in_array($state, ['pending', 'queued', 'running'], true);
    }

    /**
     * Reconcile a bounded batch using each originating teacher's current access.
     *
     * @param string|null $workload scheduled workload, or null for a mixed diagnostic run
     */
    public static function run_pending(?string $workload = null): void {
        global $DB, $USER;

        if ($workload !== null && !in_array($workload, ['quiz', 'media'], true)) {
            throw new \coding_exception('Unsupported Moodle processing workload.');
        }
        $original = $USER;
        $due = 'nextdispatch <= ? AND state IN (?, ?, ?, ?, ?)';
        $params = [time(), 'pending', 'queued', 'running', 'cancelpending', self::SOURCE_CANCELLATION];
        if ($workload !== null) {
            $due .= ' AND workload = ?';
            $params[] = $workload;
        }
        $jobs = $DB->get_records_select('local_rayeshcore_jobs',
            $due, $params, 'nextdispatch ASC, id ASC', 'id', 0, $workload === 'media' ? 4 : 20);
        $factory = lock_config::get_lock_factory('local_rayeshcore_jobs');
        $deadline = hrtime(true) + 10_000_000_000;
        foreach ($jobs as $job) {
            if (hrtime(true) > $deadline) {
                break;
            }
            $lock = $factory->get_lock((string) $job->id, 0);
            if (!$lock) {
                continue;
            }
            try {
                self::reconcile((int) $job->id);
            } finally {
                \core\session\manager::set_user($original);
                $lock->release();
            }
        }
    }

    /**
     * Checks authority again before dispatch and accepting a result.
     *
     * @param int $id local processing job ID
     */
    private static function reconcile(int $id): void {
        global $DB;

        $job = $DB->get_record('local_rayeshcore_jobs', ['id' => $id]);
        if (!$job || $job->nextdispatch > time()) {
            return;
        }
        if (in_array($job->state, ['cancelpending', self::SOURCE_CANCELLATION], true)) {
            self::reconcile_cancellation($job);
            return;
        }
        if (!self::cancellable($job->state)) {
            return;
        }
        if ($job->processingorigin === null) {
            // A pre-upgrade dispatch may already exist under an unknown installation identity.
            self::save_state($job, 'originunresolved');
            return;
        }

        $actor = $DB->get_record('user', ['id' => $job->userid, 'deleted' => 0, 'suspended' => 0]);
        $media = $job->workload === 'media';
        $recording = null;
        $text = '';
        try {
            if (!$actor) {
                throw new moodle_exception('processinginvalid', 'local_rayeshcore');
            }
            \core\session\manager::set_user($actor);
            $context = studio_access::require_course((int) $job->courseid);
            require_capability('local/rayeshcore:manageartifacts', $context);
            $configuration = $job->configuration === null ? null : json_decode($job->configuration, true, flags: JSON_THROW_ON_ERROR);
            if ($media) {
                self::require_media_enabled();
                $recording = media_source::resolve((int) $job->courseid, (int) $job->sourceid);
                $fingerprint = $recording['fingerprint'];
                self::require_approved_recording($fingerprint);
            } else {
                $text = self::resolve_text((int) $job->courseid, (int) $job->sourceid);
                $fingerprint = hash('sha256', $text);
            }
            if ($configuration !== null) {
                artifact_registry::get_package((int) $job->courseid, (int) $job->packageid);
            }
        } catch (\moodle_exception $exception) {
            if ($exception->errorcode === 'sourcebusy') {
                self::handle_request_error($job, $exception);
            } else {
                self::request_source_cancellation($job);
            }
            return;
        }

        try {
            $receipt = $job->backendid === null
                ? self::dispatch($job, $configuration, $text, $fingerprint)
                : processing_client::status($job->backendid, $job->processingorigin);
            if (
                $receipt['courseId'] !== (string) $job->courseid || $receipt['workload'] !== $job->workload
                || ($job->backendid !== null && $receipt['id'] !== $job->backendid)
            ) {
                self::save_state($job, 'failed');
                return;
            }
            $job->backendid = $receipt['id'];
            $job->dispatchtries = 0;
            if ($receipt['status'] === 'succeeded') {
                source_registry::resolve((int) $job->courseid, (int) $job->sourceid);
                if ($media) {
                    self::require_media_enabled();
                    self::require_approved_recording($fingerprint);
                    $draft = transcript_candidate::validate($receipt['result'], (int) $job->sourceid, $fingerprint,
                        $recording['durationms'], $configuration['range']);
                    self::store_draft($job, 'transcript', $draft, $configuration);
                    return;
                }
                if ($configuration !== null) {
                    self::save_draft($job, $receipt['result'], $text, $fingerprint, $configuration);
                    return;
                }
                if (!self::result_matches($receipt['result'], $job, $fingerprint)) {
                    self::save_state($job, 'failed');
                    return;
                }
            }
            if ($configuration !== null && $receipt['status'] === 'failed') {
                $code = $receipt['result']['code'] ?? '';
                if ($code === 'insufficient_evidence' || $code === 'unsupported_type') {
                    self::save_state($job, $code === 'insufficient_evidence' ? 'insufficientevidence' : 'unsupportedtype');
                    return;
                }
            }
            self::save_state($job, $receipt['status'], time() + MINSECS);
        } catch (moodle_exception $exception) {
            if (in_array($exception->errorcode, ['sourceunavailable', 'sourcechanged', 'sourcewithdrawn',
                    'mediaunsupported', 'mediaunapproved', 'mediaprocessingdisabled'], true)) {
                self::request_source_cancellation($job);
                return;
            }
            if ($exception->errorcode === 'draftedit_conflict') {
                self::save_state($job, 'stale');
                return;
            }
            self::handle_request_error($job, $exception);
        }
    }

    /** Bind the processing destination and send the appropriate workload under the exact Source Revision lock. */
    private static function dispatch(stdClass $job, ?array $configuration, string $text, string $fingerprint): array {
        return source_lifecycle::with_lock((int) $job->sourceid, static function () use ($job, $configuration, $text, $fingerprint): array {
            global $DB;

            $courseid = (int) $job->courseid;
            $sourceid = (int) $job->sourceid;
            $origin = $job->processingorigin;
            if ($origin === processing_erasure::NOT_DISPATCHED) {
                $origin = processing_client::installation_id();
                $DB->set_field('local_rayeshcore_jobs', 'processingorigin', $origin, ['id' => $job->id]);
            }
            if ($job->workload === 'media') {
                self::require_media_enabled();
                $recording = media_source::resolve($courseid, $sourceid);
                self::require_approved_recording($recording['fingerprint']);
                return processing_client::submit_media($courseid, $sourceid, $recording, $configuration, $fingerprint,
                    $job->requestkey, $origin);
            }
            source_registry::resolve($courseid, $sourceid);
            $intent = ['kind' => $configuration === null ? 'quiz_probe' : 'quiz_draft',
                'sourceRevisionId' => $sourceid, 'fingerprint' => $fingerprint, 'text' => $text];
            $intent += array_intersect_key($configuration ?? [], array_flip(['language', 'count', 'types', 'objective', 'variant']));
            return processing_client::submit($courseid, 'quiz', $intent, $job->requestkey, $origin);
        });
    }

    /**
     * Validates requested native formats and takes a snapshot of the Learning Package objective.
     *
     * @param array $configuration teacher selection
     * @param string $objective current educational purpose
     * @return array immutable validated settings
     */
    private static function validate_configuration(array $configuration, string $objective): array {
        $title = trim($configuration['title'] ?? '');
        $language = $configuration['language'] ?? '';
        $count = $configuration['count'] ?? 0;
        $types = $configuration['types'] ?? [];
        if ($title === '' || \core_text::strlen($title) > 255 || !in_array($language, ['en', 'fa'], true)
                || !is_int($count) || $count < 1 || $count > 20 || !is_array($types)
                || array_filter($types, static fn($type): bool => !is_string($type))
                || count(array_unique($types)) !== count($types) || array_diff($types, self::QUESTION_TYPES)
                || strlen($objective) > 12000 || str_contains($objective, "\0")) {
            throw new moodle_exception('processinginvalid', 'local_rayeshcore');
        }
        if (!$types || count($types) > $count) {
            throw new moodle_exception('processingtypecount', 'local_rayeshcore');
        }
        if (array_diff($types, self::available_question_types())) {
            throw new moodle_exception('processingunsupportedtype', 'local_rayeshcore');
        }
        $snapshot = ['title' => $title, 'language' => $language, 'count' => $count, 'types' => array_values($types), 'objective' => $objective];
        if (isset($configuration['baserevision'])) {
            $snapshot += [
                'baserevision' => (int) $configuration['baserevision'], 'questionindex' => (int) $configuration['questionindex'],
                'variant' => (int) $configuration['variant'],
            ];
        }
        return $snapshot;
    }

    /**
     * Stores a validated result, Artifact and completion together for restart-safe reconciliation.
     *
     * @param stdClass $job processing record
     * @param mixed $result worker completion candidate
     * @param string $text exact currently available source
     * @param string $fingerprint source fingerprint
     * @param array $configuration quiz settings
     */
    private static function save_draft(stdClass $job, mixed $result, string $text, string $fingerprint, array $configuration): void {
        if (!is_array($result)) {
            throw new moodle_exception('artifactinvalid', 'local_rayeshcore');
        }
        $draft = quiz_draft::validate($result, (int) $job->sourceid, $fingerprint, $text, $configuration);
        self::store_draft($job, 'quiz', $draft, $configuration);
    }

    /** Commit an Artifact Revision and its completed Job together. */
    private static function store_draft(stdClass $job, string $kind, array $draft, array $configuration): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            if (isset($configuration['baserevision'])) {
                $revision = draft_editor::apply_regeneration((int) $job->courseid, $configuration['baserevision'],
                    $configuration['questionindex'], $draft['questions'][0]);
            } else {
                $artifact = artifact_registry::create_artifact((int) $job->courseid, (int) $job->packageid, $kind, $configuration['title']);
                $revision = artifact_registry::add_revision((int) $job->courseid, (int) $artifact->id, $draft, [(int) $job->sourceid]);
            }
            $job->revisionid = $revision->id;
            self::save_state($job, 'succeeded');
            $transaction->allow_commit();
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
    }

    /**
     * Queues cleanup without sending source data again even if its submit receipt was lost.
     *
     * @param stdClass $job active job with an inaccessible source or actor
     */
    private static function request_source_cancellation(stdClass $job): void {
        $job->dispatchtries = 0;
        self::save_state($job, self::SOURCE_CANCELLATION, time());
    }

    /**
     * Submits or retries a durable cancellation intent before processing other changes.
     *
     * @param stdClass $job owned job with recorded cancellation intent
     */
    private static function reconcile_cancellation(stdClass $job): void {
        $sourceineligible = $job->state === self::SOURCE_CANCELLATION;
        if ($job->processingorigin === null) {
            self::save_state($job, 'originunresolved');
            return;
        }
        try {
            $origin = $job->processingorigin === processing_erasure::NOT_DISPATCHED ? null : $job->processingorigin;
            $receipt = $job->backendid === null ? processing_client::cancel_submission($job->requestkey, $origin)
                : processing_client::cancel($job->backendid, $origin);
            if ($receipt['status'] !== 'cancelled'
                || (isset($receipt['courseId']) && $receipt['courseId'] !== (string) $job->courseid)
                || ($job->backendid !== null && ($receipt['id'] ?? null) !== $job->backendid)) {
                self::save_state($job, 'failed');
                return;
            }
            $job->backendid = $receipt['id'] ?? $job->backendid;
            self::save_state($job, $sourceineligible ? 'sourceunavailable' : 'cancelled');
        } catch (moodle_exception $exception) {
            if ($exception->errorcode === 'processingconflict') {
                if ($sourceineligible) {
                    self::save_state($job, 'sourceunavailable');
                } else {
                    self::save_state($job, $job->backendid === null ? 'pending' : 'running', time());
                }
                return;
            }
            self::handle_request_error($job, $exception);
        }
    }

    /**
     * Retries service outages with capped spacing and preserves the submission key.
     *
     * @param stdClass $job processing record
     * @param moodle_exception $exception redacted API outcome
     */
    private static function handle_request_error(stdClass $job, moodle_exception $exception): void {
        $job->dispatchtries = min($job->dispatchtries + 1, 6);
        $retryable = in_array($exception->errorcode, ['processingunavailable', 'processingquota', 'sourcebusy'], true);
        $retrydelay = min(2 ** $job->dispatchtries * MINSECS, 15 * MINSECS);
        self::save_state($job, $retryable ? $job->state : 'failed', time() + $retrydelay);
    }

    /**
     * Saves the receipt state without storing course content or service errors.
     *
     * @param stdClass $job current job
     * @param string $state canonical state
     * @param int $next next reconciliation time
     */
    private static function save_state(stdClass $job, string $state, int $next = 0): void {
        global $DB;

        $DB->update_record('local_rayeshcore_jobs', (object) [
            'id' => $job->id, 'backendid' => $job->backendid, 'state' => $state,
            'revisionid' => $job->revisionid,
            'dispatchtries' => $job->dispatchtries, 'nextdispatch' => $next, 'timemodified' => time(),
        ]);
    }

    /**
     * Retrieves explicitly supported text from the exact selected revision.
     *
     * @param int $courseid Moodle course ID
     * @param int $sourceid Source Revision ID
     * @return string UTF-8 bytes
     */
    private static function resolve_text(int $courseid, int $sourceid): string {
        $file = source_registry::resolve($courseid, $sourceid);
        if ($file->get_mimetype() !== 'text/plain' || $file->get_filesize() > self::MAX_TEXT_BYTES) {
            throw new moodle_exception('processinginvalid', 'local_rayeshcore');
        }
        $text = $file->get_content();
        if (trim($text) === '' || str_contains($text, "\0") || preg_match('//u', $text) !== 1) {
            throw new moodle_exception('processinginvalid', 'local_rayeshcore');
        }
        return $text;
    }

    /**
     * Validates that a completion corresponds to the authorized input.
     *
     * @param mixed $result processor output
     * @param stdClass $job current job
     * @param string $fingerprint expected SHA-256
     * @return bool
     */
    private static function result_matches(mixed $result, stdClass $job, string $fingerprint): bool {
        return is_array($result) && ($result['kind'] ?? '') === 'quiz_probe'
            && ($result['sourceRevisionId'] ?? null) === (int) $job->sourceid
            && ($result['fingerprint'] ?? '') === $fingerprint;
    }
}
