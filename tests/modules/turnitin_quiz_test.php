<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Unit tests for (some of) plagiarism/turnitin/classes/modules/turnitin_quiz.class.php.
 *
 * @package    plagiarism_turnitin
 * @copyright  2017 Turnitin
 * @copyright  2022 The University of Southern Queensland
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_turnitin;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/plagiarism/turnitin/lib.php');

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests for Turnitin quiz class.
 *
 * @package plagiarism_turnitin
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass('\turnitin_quiz')]
final class turnitin_quiz_test extends \advanced_testcase {
    /**
     * Proves that essay response marks are correctly updated.
     * @copyright 2014 Tim Hunt
     */
    public function test_update_mark(): void {
        global $DB;

        $this->resetAfterTest();

        // Create a user, course, and quiz activity with an essay question.
        // Lifted largely from mod_quiz_attempt_testcase.
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_quiz');
        $quiz = $generator->create_instance([
            'course' => $course->id,
            'grade' => 100,
            'sumgrades' => 1,
            'layout' => '1,0',
        ]);

        $quizsettingsclass = '\mod_quiz\quiz_settings';
        $quizattemptclass = '\mod_quiz\quiz_attempt';

        $quizobj = $quizsettingsclass::create($quiz->id, $user->id);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour($quizobj->get_quiz()->preferredbehaviour);

        $questiongenerator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $cat = $questiongenerator->create_question_category();
        $question = $questiongenerator->create_question('essay', null, ['category' => $cat->id]);
        quiz_add_quiz_question($question->id, $quiz, 1, 1);   // 1 mark for the question.

        // Start and finish an attempt at the quiz.
        $timenow = time();
        $attempt = quiz_create_attempt($quizobj, 1, false, $timenow, false, $user->id);
        quiz_start_new_attempt($quizobj, $quba, $attempt, 1, $timenow);
        quiz_attempt_save_started($quizobj, $quba, $attempt);
        $attemptobj = $quizattemptclass::create($attempt->id);
        $attemptobj->process_submit($timenow, false);
        $attemptobj->process_grade_submission($timenow);

        // Expect no marks or grade for the attempt yet.
        $attemptobj = $quizattemptclass::create($attempt->id);
        $this->assertEquals(0.0, $attemptobj->get_sum_marks());
        $grade = quiz_get_best_grade($quiz, $user->id);
        $this->assertEquals(0.0, $grade);

        // Now update the grade of the essay question through the Turnitin quiz class.
        $tiiquiz = new \turnitin_quiz;
        $answer = $attemptobj->get_question_attempt(1)->get_response_summary();
        $slot = 1;
        $identifier = sha1($answer.$slot);
        $tiiquiz->update_mark($attempt->id, $identifier, $user->id, 75, $quiz->grade);

        // Reload the attempt and check the total marks and grade are as we expect it.
        $attemptobj = $quizattemptclass::create($attempt->id);
        $this->assertEquals(0.75, $attemptobj->get_sum_marks());
        $grade = quiz_get_best_grade($quiz, $user->id);
        $this->assertEquals(75.0, $grade);

        $otherquiz = $generator->create_instance(['course' => $course->id, 'grade' => 10]);
        $cm = get_coursemodule_from_instance('quiz', $quiz->id, 0, false, MUST_EXIST);
        $othercm = get_coursemodule_from_instance('quiz', $otherquiz->id, 0, false, MUST_EXIST);
        $record = (object)[
            'cm' => $cm->id,
            'userid' => $user->id,
            'identifier' => $identifier,
            'externalid' => '12345',
            'itemid' => $attempt->id,
            'grade' => 75,
            'submissiontype' => 'quiz_answer',
        ];
        $record->id = $DB->insert_record('plagiarism_turnitin_files', $record);
        $submission = new \Integrations\PhpSdk\TiiSubmission();
        $submission->setSubmissionId(12345);
        $submission->setGrade(40);

        $plugin = new \plagiarism_plugin_turnitin();
        $update = new \ReflectionMethod($plugin, 'update_submission');
        $update->setAccessible(true);

        try {
            $update->invoke($plugin, $othercm, $record->id, $submission);
            $this->fail('A submission must not be updated using another quiz.');
        } catch (\moodle_exception $e) {
            $this->assertEquals('nopermissions', $e->errorcode);
        }
        $this->assertEquals(75, $DB->get_field('plagiarism_turnitin_files', 'grade', ['id' => $record->id]));
        $this->assertEquals(0.75, $quizattemptclass::create($attempt->id)->get_sum_marks());

        $submission->setSubmissionId(54321);
        try {
            $update->invoke($plugin, $cm, $record->id, $submission);
            $this->fail('A response must match the local submission.');
        } catch (\moodle_exception $e) {
            $this->assertEquals('nopermissions', $e->errorcode);
        }
        $this->assertEquals(75, $DB->get_field('plagiarism_turnitin_files', 'grade', ['id' => $record->id]));
        $this->assertEquals(0.75, $quizattemptclass::create($attempt->id)->get_sum_marks());

        $submission->setSubmissionId(12345);
        $otheruser = $this->getDataGenerator()->create_user();
        try {
            $update->invoke($plugin, $cm, $record->id, $submission, $otheruser->id);
            $this->fail('An owner-initiated refresh must still belong to the same user.');
        } catch (\moodle_exception $e) {
            $this->assertEquals('nopermissions', $e->errorcode);
        }
        $this->assertEquals(75, $DB->get_field('plagiarism_turnitin_files', 'grade', ['id' => $record->id]));
        $this->assertEquals(0.75, $quizattemptclass::create($attempt->id)->get_sum_marks());

        // An owner refresh does not change quiz marks.
        $this->assertTrue($update->invoke($plugin, $cm, $record->id, $submission, $user->id));
        $this->assertEquals(75, $DB->get_field('plagiarism_turnitin_files', 'grade', ['id' => $record->id]));
        $this->assertEquals(0.75, $quizattemptclass::create($attempt->id)->get_sum_marks());
        $this->assertEquals(75.0, quiz_get_best_grade($quiz, $user->id));

        $this->assertTrue($update->invoke($plugin, $cm, $record->id, $submission));
        $this->assertEquals(40, $DB->get_field('plagiarism_turnitin_files', 'grade', ['id' => $record->id]));
        $this->assertEquals(0.4, $quizattemptclass::create($attempt->id)->get_sum_marks());
        $this->assertEquals(40.0, quiz_get_best_grade($quiz, $user->id));
    }
}
