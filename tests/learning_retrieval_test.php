<?php
// This file is part of Moodle - http://moodle.org/
// GNU General Public License, version 3 or later.

namespace local_aiquizgen;

defined('MOODLE_INTERNAL') || die();

/** @covers \local_aiquizgen\learning_retrieval */
final class learning_retrieval_test extends \advanced_testcase {
    public function test_persian_normalisation_and_evidence(): void {
        $sources = [
            ['name' => 'Lecture 1', 'url' => '/mod/page/view.php?id=1', 'text' => 'کربن دی‌اکسید در فتوسنتز مصرف می‌شود.'],
            ['name' => 'Lecture 2', 'url' => '/mod/page/view.php?id=2', 'text' => 'موضوع این درس هندسه است.'],
        ];
        $results = learning_retrieval::rank('كربن در فتوسنتز چگونه مصرف می‌شود؟', $sources);
        $this->assertCount(1, $results);
        $this->assertSame($sources[0]['text'], $results[0]['text']);
        $this->assertSame($sources[0]['url'], $results[0]['url']);
    }

    public function test_missing_evidence_and_untrusted_indices(): void {
        $sources = [['name' => 'Page', 'url' => '/mod/page/view.php?id=1', 'text' => 'Photosynthesis uses light.']];
        $this->assertSame([], learning_retrieval::rank('quantum gravity', $sources));
        $candidates = learning_retrieval::rank('What is photosynthesis?', $sources);
        $this->assertCount(1, $candidates);
        $this->assertSame([], learning_retrieval::select($candidates, [-1, 900, '0', ['malicious']]));
        $this->assertSame($candidates, learning_retrieval::select($candidates, [0, 0]));
    }
}
