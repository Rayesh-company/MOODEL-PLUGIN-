<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\course_knowledge;
use mod_rayeshassistant\activity;
use mod_rayeshassistant\assessment_policy;
use mod_rayeshassistant\generated_explain;

require_once(__DIR__ . '/../../config.php');

$cmid = required_param('id', PARAM_INT);
$publication = required_param('publication', PARAM_INT);
$fingerprint = required_param('fingerprint', PARAM_RAW);
$PAGE->set_url(new moodle_url('/mod/rayeshassistant/transcript.php', ['id' => $cmid, 'publication' => $publication]));
$PAGE->set_cacheable(false);
$access = activity::require_view($cmid);
$PAGE->set_context($access['context']);
$courseid = (int) $access['course']->id;
if ($access['instance']->mode !== 'explain' || generated_explain::pilot_publication($cmid) !== $publication
        || !in_array($publication, activity::publication_ids((int) $access['instance']->id), true)
        || assessment_policy::blocks($courseid) || !preg_match('/\A[0-9a-f]{64}\z/', $fingerprint)) {
    throw new moodle_exception('transcriptunavailable', 'mod_rayeshassistant');
}
$manifest = course_knowledge::assistant_evidence($courseid, $publication);
$anchor = $manifest['anchors'][0] ?? null;
if (!$anchor || $anchor['fingerprint'] !== $fingerprint) {
    throw new moodle_exception('transcriptunavailable', 'mod_rayeshassistant');
}

redirect(new moodle_url('/mod/resource/view.php', ['id' => $anchor['cmid'], 'redirect' => 1]));
