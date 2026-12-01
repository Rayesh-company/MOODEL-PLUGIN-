<?php
// This file is part of Moodle - http://moodle.org/
// GNU General Public License, version 3 or later.

namespace local_aiquizgen;

defined('MOODLE_INTERNAL') || die();

/** @covers \local_aiquizgen\learning_sources */
final class learning_sources_test extends \advanced_testcase {
    public function test_course_isolation_and_hidden_page(): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $other = $generator->create_course();
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $shown = $generator->create_module('page', ['course' => $course->id, 'content' => 'Visible evidence']);
        $hidden = $generator->create_module('page', ['course' => $course->id, 'visible' => 0, 'content' => 'Hidden answer']);
        $foreign = $generator->create_module('page', ['course' => $other->id, 'content' => 'Other course secret']);
        $this->setUser($student);
        $this->assertNotNull(learning_sources::cm($course->id, $shown->cmid, $student->id));
        $this->assertNull(learning_sources::cm($course->id, $hidden->cmid, $student->id));
        $this->assertNull(learning_sources::cm($course->id, $foreign->cmid, $student->id));
        $sources = learning_sources::sources($course->id, $student->id);
        $this->assertArrayHasKey('page:' . $shown->cmid, $sources);
        $this->assertArrayNotHasKey('page:' . $hidden->cmid, $sources);
        $this->assertArrayNotHasKey('page:' . $foreign->cmid, $sources);
    }
}
