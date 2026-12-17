<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

use local_aiquizgen\moodle_plus_access;
use local_aiquizgen\moodle_plus_operations as operations;

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$site = optional_param('scope', 'course', PARAM_ALPHA) === 'site';
$courseid = optional_param('courseid', 0, PARAM_INT);
$activity = $site ? 0 : optional_param('activity', 0, PARAM_INT);
$days = optional_param('days', 30, PARAM_INT);
$days = in_array($days, operations::WINDOWS, true) ? $days : 30;
$download = optional_param('download', 0, PARAM_BOOL);
$detail = !$site && optional_param('detail', 0, PARAM_BOOL);
$search = $detail ? core_text::substr(trim(optional_param('q', '', PARAM_TEXT)), 0, 100) : '';
$page = $detail ? max(0, optional_param('page', 0, PARAM_INT)) : 0;
$pagesize = 25;
$t = static fn(string $key, mixed $value = null): string => get_string('operations_' . $key, 'local_aiquizgen', $value);
$url = new moodle_url('/local/aiquizgen/operations.php', ['scope' => $site ? 'site' : 'course',
    'courseid' => $courseid, 'activity' => $activity, 'days' => $days]);
if ($detail) {
    $url->params(['detail' => 1, 'q' => $search]);
}
$until = time() + 1;
$since = $until - $days * DAYSECS;
$options = [];
$subjects = [];
$summary = [];
$actorrows = [];
$learners = [];
$learnermetrics = ['viewed', 'questions', 'citationpreviews', 'sourceopens', 'grounded', 'abstained', 'unfinished',
    'inputtokens', 'outputtokens', 'incomplete', 'lastquestion'];
$engagementmetrics = ['citationpreviews', 'sourceopens'];
$actormetrics = ['legacyquizzes', 'previews', 'inputtokens', 'outputtokens', 'incomplete'];
$assistantmetrics = ['questions', 'askers', 'grounded', 'abstained', 'unfinished', 'inputtokens', 'outputtokens', 'incomplete'];

if ($site) {
    require_login();
    if (!is_siteadmin() || \core\session\manager::is_loggedinas()) {
        throw new moodle_exception('moodleplusaccessdenied', 'local_aiquizgen');
    }
    admin_externalpage_setup('local_aiquizgen_operations', '', $url->params(), $url);
    $title = $t('site');
    $options[0] = $t('allcourses');
    $courses = $DB->get_records_list('course', 'id', moodle_plus_access::configured_course_ids(), 'fullname, id', '*');
    foreach ($courses as $course) {
        if (!$course->deletioninprogress) {
            $options[$course->id] = format_string($course->fullname, true, ['context' => context_course::instance($course->id)]);
        }
    }
    if (!isset($options[$courseid])) {
        throw new moodle_exception('moodleplusaccessdenied', 'local_aiquizgen');
    }
    $activitymetrics = ['legacyquizzes', 'quizdrafts', 'quizzesreleased', 'transformations', 'outputsreleased'];
    foreach ($options as $id => $label) {
        if ($id && (!$courseid || $id === $courseid)) {
            $subjects[$id] = $label;
            $summary[$id] = operations::site_course($id, $since, $until);
            foreach (operations::site_actors($id, $since, $until) as $row) {
                $actorrows[] = ['course' => $label] + $row;
            }
        }
    }
    $assistantmetrics = ['previews', ...$assistantmetrics];
} else {
    $course = get_course($courseid);
    require_login($course, false);
    $context = context_course::instance($courseid);
    if (!operations::can_view_course($context)) {
        throw new moodle_exception('moodleplusaccessdenied', 'local_aiquizgen');
    }
    $PAGE->set_context($context);
    $PAGE->set_url($url);
    $PAGE->set_pagelayout('incourse');
    $title = $t('course');
    $PAGE->set_title($title);
    $PAGE->set_heading($course->fullname);
    $options[0] = $t('allassistants');
    foreach (operations::assistants($course) as $cm) {
        $options[$cm->id] = format_string($cm->name, true, ['context' => $cm->context]);
    }
    $summary[$courseid] = operations::teacher_course($course, $activity, $since, $until, $detail);
    $learners = $summary[$courseid]['learners'] ?? [];
    if ($search !== '') {
        $term = core_text::strtolower($search);
        $learners = array_filter($learners, static fn($row) => strpos(core_text::strtolower($row->name), $term) !== false);
    }
    $subjects[$courseid] = $options[$activity];
    $activitymetrics = ['eligible', 'viewers', 'askers'];
    $assistantmetrics = ['questions', 'grounded', 'abstained', 'unfinished', 'inputtokens', 'outputtokens', 'incomplete'];
}
$PAGE->set_cacheable(false);

$learner_value = static function(string $metric, mixed $value, bool $csv = false) use ($t): string|int {
    if ($metric === 'lastquestion') {
        return $value ? ($csv ? gmdate(DATE_ATOM, $value) : userdate($value, get_string('strftimedatetimeshort', 'langconfig'))) : '';
    }
    if ($value === null) {
        return $t('unknown');
    }
    if ($metric === 'viewed') {
        return $t($value ? 'opened' : 'notrecorded');
    }
    return $csv ? (int)$value : format_float((int)$value, 0, true, true);
};

if ($download) {
    require_sesskey();
    $columns = [$t('coursename'), $t($site ? 'actor' : 'assistantname'), $t('days'), $t('metric'), $t('value')];
    $rows = [];
    $csvlabel = static function(string $value): string {
        $value = html_to_text($value, 0, false);
        return preg_match('/^\s*[=+@-]/u', $value) ? "'" . $value : $value;
    };
    if ($detail) {
        $columns = [$t('coursename'), $t('assistantname'), $t('learnerid'), $t('learner'), $t('days'),
            ...array_map($t, $learnermetrics)];
        foreach ($learners as $learner) {
            $values = array_map(static fn($metric) => $learner_value($metric, $learner->$metric, true), $learnermetrics);
            $rows[] = [$csvlabel(format_string($course->fullname)), $csvlabel($options[$activity]), $learner->id,
                $csvlabel(s($learner->name)), $days, ...$values];
        }
        \core\dataformat::download_data('moodle-plus-learner-participation', 'csv', $columns, $rows);
        exit;
    }
    foreach ($summary as $key => $metrics) {
        $courselabel = $csvlabel($site ? $subjects[$key] : format_string($course->fullname));
        $subject = $site ? '' : $csvlabel($subjects[$key]);
        foreach ([...$activitymetrics, ...$assistantmetrics, ...$engagementmetrics] as $metric) {
            $value = $metrics[$metric] ?? null;
            $rows[] = [$courselabel, $subject, $days, $t($metric), $value === null ? $t('unknown') : (int)$value];
        }
    }
    foreach ($actorrows as $row) {
        foreach ($actormetrics as $metric) {
            $value = $row[$metric];
            $rows[] = [$csvlabel($row['course']), $csvlabel(s($row['actor'])), $days, $t($metric),
                $value === null ? $t('unknown') : (int)$value];
        }
    }
    \core\dataformat::download_data('moodle-plus-operations', 'csv', $columns, $rows);
    exit;
}

echo $OUTPUT->header();
echo \local_aiquizgen\guide::script($site ? 'site' : ($detail ? 'learners' : 'reports'));
echo $OUTPUT->heading($title);
if (!$site) {
    $other = new moodle_url($url);
    if ($detail) {
        $other->remove_params('detail', 'q');
    } else {
        $other->param('detail', 1);
    }
    echo html_writer::div(html_writer::link(new moodle_url('/local/aiquizgen/moodleplus.php', ['id' => $courseid]),
        get_string('pluginname', 'local_aiquizgen')) . html_writer::link($other, $t($detail ? 'overview' : 'learners'),
        ['class' => 'btn btn-outline-primary btn-sm']), 'd-flex flex-wrap gap-3 align-items-center mb-3');
}
$filter = $site ? 'courseid' : 'activity';
$label = $site ? 'coursename' : 'assistantname';
$periods = array_combine(operations::WINDOWS, array_map(static fn($n) => $t('lastdays', $n), operations::WINDOWS));
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $url->out_omit_querystring(), 'class' => 'd-flex flex-wrap gap-3 align-items-end mb-4']);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'scope', 'value' => $site ? 'site' : 'course']);
if (!$site) {
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'courseid', 'value' => $courseid]);
}
if ($detail) {
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'detail', 'value' => 1]);
}
echo html_writer::div(html_writer::label($t($label), 'mp-report-subject', true, ['class' => 'd-block']) .
    html_writer::select($options, $filter, $site ? $courseid : $activity, false, ['id' => 'mp-report-subject', 'class' => 'form-select']));
echo html_writer::div(html_writer::label($t('days'), 'mp-report-days', true, ['class' => 'd-block']) .
    html_writer::select($periods, 'days', $days, false, ['id' => 'mp-report-days', 'class' => 'form-select']));
if ($detail) {
    echo html_writer::div(html_writer::label($t('searchlearners'), 'mp-learner-search', true, ['class' => 'd-block']) .
        html_writer::empty_tag('input', ['id' => 'mp-learner-search', 'name' => 'q', 'class' => 'form-control',
            'type' => 'search', 'maxlength' => 100, 'dir' => 'auto', 'value' => $search]));
}
echo html_writer::tag('button', get_string('filter'), ['type' => 'submit', 'class' => 'btn btn-primary']);
echo html_writer::link(new moodle_url($url, ['download' => 1, 'sesskey' => sesskey()]), $t('download'),
    ['class' => 'btn btn-outline-secondary']);
echo html_writer::end_tag('form');

if (!$summary) {
    echo $OUTPUT->notification($t('empty'), 'info');
}
$render = static function(string $heading, array $metrics) use ($summary, $subjects, $label, $t, $OUTPUT): void {
    echo $OUTPUT->heading($t($heading), 3);
    $table = new html_table();
    $table->attributes['class'] = 'generaltable';
    $table->head = [$t($label), ...array_map($t, $metrics)];
    foreach ($summary as $id => $row) {
        $cells = [html_writer::tag('bdi', $subjects[$id])];
        foreach ($metrics as $metric) {
            $value = $row[$metric] ?? null;
            $cells[] = $value === null ? $t('unknown') : format_float((int)$value, 0, true, true);
        }
        $table->data[] = $cells;
    }
    echo html_writer::div(html_writer::table($table), 'table-responsive mb-4');
};
if ($detail) {
    echo $OUTPUT->heading($t('learners'), 3);
    echo html_writer::tag('p', $t('logcoverage'), ['class' => 'text-muted']);
    if (!$learners) {
        echo $OUTPUT->notification($t('nolearners'), 'info');
    } else {
        $page = min($page, intdiv(count($learners) - 1, $pagesize));
        $table = new html_table();
        $table->responsive = false;
        $table->attributes['class'] = 'generaltable';
        $table->attributes['style'] = 'min-width: 66rem';
        $headings = ['viewed', 'shortquestions', 'citationpreviews', 'sourceopens', 'shortgrounded', 'abstained', 'shortunfinished',
            'shortinput', 'shortoutput', 'shortgaps', 'lastquestion'];
        $table->head = [$t('learner'), ...array_map($t, $headings)];
        foreach (array_slice($learners, $page * $pagesize, $pagesize) as $learner) {
            $name = html_writer::tag('bdi', s($learner->name));
            if ($learner->reviewable) {
                $name = html_writer::link(new moodle_url('/mod/mpassistant/review.php', [
                    'courseid' => $courseid, 'learner' => $learner->id, 'activity' => $activity, 'days' => $days,
                ]), $name, ['aria-label' => $t('reviewlearner', $learner->name)]);
            }
            $cells = [$name . html_writer::div('#' . $learner->id, 'small text-muted')];
            foreach ($learnermetrics as $metric) {
                $cells[] = s((string)$learner_value($metric, $learner->$metric));
            }
            $table->data[] = $cells;
        }
        echo html_writer::div(html_writer::table($table), 'table-responsive mb-4',
            ['tabindex' => '0', 'role' => 'region', 'aria-label' => $t('learners')]);
        echo $OUTPUT->paging_bar(count($learners), $page, $pagesize, $url);
        echo html_writer::tag('p', $t('citationcoverage'), ['class' => 'text-muted']);
        echo html_writer::tag('p', $t('measurement'), ['class' => 'text-muted']);
    }
} else if ($summary) {
    $render($site ? 'content' : 'participation', $activitymetrics);
    if (!$site) {
        echo html_writer::tag('p', $t('logcoverage'), ['class' => 'text-muted']);
    }
    $render('assistantusage', $assistantmetrics);
    echo html_writer::tag('p', $t('measurement'), ['class' => 'text-muted']);
    $render('citationengagement', $engagementmetrics);
    echo html_writer::tag('p', $t('citationcoverage'), ['class' => 'text-muted']);
    if ($site && $actorrows) {
        echo $OUTPUT->heading($t('actorusage'), 3);
        echo html_writer::tag('p', $t('actorscope'), ['class' => 'text-muted']);
        $table = new html_table();
        $table->attributes['class'] = 'generaltable';
        $table->head = [$t('coursename'), $t('actor'), ...array_map($t, $actormetrics)];
        foreach ($actorrows as $row) {
            $cells = [html_writer::tag('bdi', $row['course']), html_writer::tag('bdi', s($row['actor']))];
            foreach ($actormetrics as $metric) {
                $cells[] = $row[$metric] === null ? $t('unknown') : format_float((int)$row[$metric], 0, true, true);
            }
            $table->data[] = $cells;
        }
        echo html_writer::div(html_writer::table($table), 'table-responsive mb-4');
    }
}
echo $OUTPUT->footer();
