<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

use mod_mpassistant\activity;
use mod_mpassistant\assistant;
use mod_mpassistant\conversation_history;
use mod_mpassistant\event\citation_original_opened;
use mod_mpassistant\event\citation_previewed;
use mod_mpassistant\preview;

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$turnid = required_param('turn', PARAM_INT);
$ordinal = required_param('citation', PARAM_INT);
$open = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($open) {
    require_sesskey();
}
$access = activity::require_view($id);
$previewtoken = optional_param('preview', '', PARAM_ALPHANUM);
$preview = $previewtoken !== '' ? preview::load($access, $previewtoken) : null;
$access['preview'] = $preview;
$instance = $access['instance'];
$PAGE->set_cacheable(false);
$params = ['id' => $id, 'turn' => $turnid, 'citation' => $ordinal];
if ($preview) {
    $params['preview'] = $preview->token;
}
$url = new moodle_url('/mod/mpassistant/citation.php', $params);
$PAGE->set_url($url);

if (($preview && !$preview->can_access($access)) || assistant::blocked($access)) {
    throw new moodle_exception('activityunavailable', 'mod_mpassistant');
}
if ($ordinal < 1 || $turnid < 1) {
    throw new moodle_exception('activityunavailable', 'mod_mpassistant');
}
$scope = assistant::scope($access);
$turn = null;
if ($scope && $preview) {
    foreach ($preview->recent($scope) as $thread => $rows) {
        $turn = array_column($rows, null, 'id')[$turnid] ?? null;
        if ($turn) {
            break;
        }
    }
} else if ($scope) {
    $turn = conversation_history::retained($instance, $scope, $turnid);
    $thread = $turn['thread'] ?? null;
}
$ref = $turn['citations'][$ordinal - 1] ?? null;
$source = $ref ? ($scope[$ref['key']] ?? null) : null;
if (!$source || ($open ? empty($source['url']) : (!$source['excerpt'] && empty($source['url'])))) {
    throw new moodle_exception('activityunavailable', 'mod_mpassistant');
}

if (!$preview && !activity::is_staff($access['context']) && !\core\session\manager::is_loggedinas()) {
    $data = ['objectid' => $instance->id, 'context' => $access['context']];
    if ($open) {
        citation_original_opened::create($data)->trigger();
    } else if ($source['excerpt'] && $_SERVER['REQUEST_METHOD'] === 'GET') {
        citation_previewed::create($data)->trigger();
    }
}
if ($open) {
    redirect($source['url']);
}

$config = json_decode($instance->settingsjson, true, flags: JSON_THROW_ON_ERROR);
$language = $config['language'];
$labels = require __DIR__ . '/labels.php';
$t = $labels[$language] ?? $labels['en'];
$backparams = ['id' => $id, 'thread' => $thread];
if ($preview) {
    $backparams['preview'] = $preview->token;
} else {
    $backparams['focus'] = $turnid;
}
$back = new moodle_url('/mod/mpassistant/view.php', $backparams, 'mp-turn-' . $turnid);
$PAGE->set_cm($access['cm'], $access['course'], $instance);
$PAGE->set_context($access['context']);
$PAGE->set_title($t['citationtitle']);
$PAGE->set_heading($access['course']->fullname);
echo $OUTPUT->header();
echo html_writer::start_div('mp-dialogue mp-citation-page',
    ['lang' => $language, 'dir' => in_array($language, ['ar', 'fa'], true) ? 'rtl' : 'ltr']);
echo html_writer::div(html_writer::link($back, $t['backturn']), 'mb-3');
echo html_writer::tag('h2', s($t['citationtitle']));
echo html_writer::tag('h3', s($source['title']), ['dir' => 'auto', 'class' => 'h5']);
if (!empty($ref['reviewed'])) {
    echo html_writer::tag('p', s($t['reviewedscan']), ['class' => 'small']);
} else if (!empty($ref['partial'])) {
    echo html_writer::tag('p', s($t['partialpdf']), ['class' => 'small']);
}
if ($source['excerpt']) {
    $location = $ref['page'] ? $t['page'] . ' ' . $ref['page'] : '¶ ' . $ref['paragraph'];
    echo html_writer::tag('p', s($location), ['class' => 'small text-muted']);
    echo html_writer::div(html_writer::tag('blockquote', s($ref['quote']), ['dir' => 'auto']), 'mp-ref mb-3');
}
if (!empty($source['url'])) {
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out_omit_querystring(), 'class' => 'mp-citation-actions']);
    foreach ($params + ['sesskey' => sesskey()] as $name => $value) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
    }
    echo html_writer::tag('button', s($t['open']), ['type' => 'submit', 'class' => 'btn btn-primary']);
    echo html_writer::end_tag('form');
}
echo html_writer::end_div();
echo $OUTPUT->footer();
