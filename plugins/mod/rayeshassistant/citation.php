<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use mod_rayeshassistant\citation_link;

require_once(__DIR__ . '/../../config.php');

$cmid = required_param('id', PARAM_INT);
['access' => $access, 'citation' => $citation, 'destination' => $destination, 'transcript' => $transcript] =
    citation_link::open_request($cmid);
$course = $access['course'];
$instance = $access['instance'];
if (optional_param('source', false, PARAM_BOOL)) {
    if (!$destination) {
        throw new moodle_exception('citationunavailable', 'mod_rayeshassistant');
    }
    require_once($CFG->libdir . '/filelib.php');
    // Reauthorize a reused citation URL on each request, including browser range requests.
    header_register_callback(static function (): void {
        header('Cache-Control: private, no-store');
    });
    header('X-Content-Type-Options: nosniff');
    send_stored_file($destination['file'], 0);
}
$transcriptview = !empty($transcript['segments']);
$title = get_string($transcriptview ? 'citationtranscriptheading' : 'citationheading', 'mod_rayeshassistant');
$PAGE->set_url($transcriptview ? $transcript['url'] : citation_link::url($cmid, $citation));
$PAGE->set_pagelayout('incourse');
$PAGE->set_activity_record($instance);
$PAGE->set_title($title);
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $access['context']]));
$source = new moodle_url('/mod/resource/view.php', ['id' => $citation['cmid']]);
$assistant = new moodle_url('/mod/rayeshassistant/view.php', ['id' => $cmid]);

if ($transcriptview) {
    header_register_callback(static function (): void {
        header('Cache-Control: private, no-store');
    });
}
echo $OUTPUT->header();
echo html_writer::start_tag('section', ['id' => 'rayesh-citation', 'aria-labelledby' => 'citation-heading']);
if ($transcriptview) {
    echo html_writer::tag('h2', s($title), ['id' => 'citation-heading']);
    $target = citation_link::transcript_anchor($citation);
    echo html_writer::start_tag('ol', ['class' => 'list-unstyled']);
    foreach ($transcript['segments'] as $segment) {
        $id = citation_link::transcript_anchor($segment);
        $heading = ['id' => $id, 'class' => 'h5', 'dir' => 'ltr'];
        if ($id === $target) {
            $heading += ['tabindex' => '-1', 'autofocus' => 'autofocus'];
        }
        echo html_writer::start_tag('li');
        echo html_writer::tag('h3', s(citation_link::range($segment)), $heading);
        echo html_writer::tag('p', nl2br(s($segment['text'])), ['lang' => $segment['language'], 'dir' => 'auto']);
        echo html_writer::end_tag('li');
    }
    echo html_writer::end_tag('ol');
} else {
    echo html_writer::tag('h2', s($title), ['id' => 'citation-heading', 'tabindex' => '-1', 'autofocus' => 'autofocus']);
    echo html_writer::tag('p', s(citation_link::range($citation)), ['id' => 'citation-location']);
    echo html_writer::tag('blockquote', nl2br(s($citation['text'])),
        ['lang' => $citation['language'], 'dir' => 'auto', 'class' => 'mb-3']);
}
$links = [
    html_writer::link($source, get_string('citationnative', 'mod_rayeshassistant'), ['id' => 'citation-source']),
    html_writer::link($assistant, get_string('citationback', 'mod_rayeshassistant')),
];
if ($destination) {
    $links[] = html_writer::link($destination['url'], get_string('citationopenat', 'mod_rayeshassistant'),
        ['id' => 'citation-source-at']);
}
if ($transcript && !$transcriptview) {
    $links[] = html_writer::link($transcript['url'], get_string('citationtranscript', 'mod_rayeshassistant'),
        ['id' => 'citation-transcript']);
}
echo html_writer::alist($links, ['class' => 'list-unstyled']);
echo html_writer::end_tag('section');
echo $OUTPUT->footer();
