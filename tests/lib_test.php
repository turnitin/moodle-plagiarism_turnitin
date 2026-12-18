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
 * Unit tests for (some of) plagiarism/turnitin/lib.php.
 *
 * @package    plagiarism_turnitin
 * @copyright  2017 Turnitin
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_turnitin;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/plagiarism/turnitin/lib.php');
require_once($CFG->dirroot . '/mod/assign/externallib.php');

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * Tests for API comms class
 *
 * @package turnitin
 */
#[CoversFunction('plagiarism_turnitin\plagiarism_plugin_turnitin::is_plugin_configured')]
#[CoversFunction('plagiarism_turnitin\plagiarism_plugin_turnitin::check_group_submission')]
#[CoversFunction('plagiarism_turnitin\plagiarism_plugin_turnitin::plagiarism_get_report_gen_speed_params')]
#[CoversFunction('plagiarism_turnitin\plagiarism_plugin_turnitin::plagiarism_set_config')]
#[CoversFunction('plagiarism_turnitin\plagiarism_plugin_turnitin::set_config_logged')]
#[CoversFunction('plagiarism_turnitin\plagiarism_plugin_turnitin::is_lti_launch_enabled')]
#[CoversFunction('plagiarism_turnitin\plagiarism_plugin_turnitin::get_rubric_select_options')]
final class lib_test extends \advanced_testcase {

    /**
     * Learners cannot refresh another user's submission or use another activity.
     */
    public function test_update_grade_from_tii_rejects_mismatched_submission(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $otherquiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('quiz', $quiz->id, 0, false, MUST_EXIST);
        $othercm = get_coursemodule_from_instance('quiz', $otherquiz->id, 0, false, MUST_EXIST);
        $owner = $this->getDataGenerator()->create_user();
        $otheruser = $this->getDataGenerator()->create_user();
        $record = (object)[
            'cm' => $cm->id,
            'userid' => $owner->id,
            'identifier' => 'test',
            'externalid' => '12345',
            'grade' => 40,
        ];
        $record->id = $DB->insert_record('plagiarism_turnitin_files', $record);
        $plugin = new \plagiarism_plugin_turnitin();

        foreach ([[$owner, $othercm], [$otheruser, $cm]] as [$user, $requestedcm]) {
            $this->setUser($user);
            try {
                $plugin->update_grade_from_tii($requestedcm, 12345);
                $this->fail('A mismatched submission must be rejected before contacting Turnitin.');
            } catch (\moodle_exception $e) {
                $this->assertEquals('nopermissions', $e->errorcode);
            }
            $this->assertEquals(40, $DB->get_field('plagiarism_turnitin_files', 'grade', ['id' => $record->id]));
        }
    }

    /**
     * A workshop submission cannot be used to change another workshop's gradebook.
     */
    public function test_workshop_grade_refresh_rejects_other_activity(): void {
        global $CFG, $DB;

        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $workshop = $this->getDataGenerator()->create_module('workshop', ['course' => $course->id]);
        $otherworkshop = $this->getDataGenerator()->create_module('workshop', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('workshop', $workshop->id, 0, false, MUST_EXIST);
        $othercm = get_coursemodule_from_instance('workshop', $otherworkshop->id, 0, false, MUST_EXIST);
        $owner = $this->getDataGenerator()->create_user();
        $this->setUser($owner);

        $record = (object)[
            'cm' => $cm->id,
            'userid' => $owner->id,
            'identifier' => 'workshop-answer',
            'externalid' => '23456',
            'grade' => 30,
            'submissiontype' => 'text_content',
        ];
        $record->id = $DB->insert_record('plagiarism_turnitin_files', $record);
        grade_update('mod/workshop', $course->id, 'mod', 'workshop', $otherworkshop->id, 0,
            (object)['userid' => $owner->id, 'rawgrade' => 20]);
        grade_update('mod/workshop', $course->id, 'mod', 'workshop', $workshop->id, 0,
            (object)['userid' => $owner->id, 'rawgrade' => 30]);
        $gradeitem = $DB->get_record('grade_items', [
            'courseid' => $course->id,
            'itemmodule' => 'workshop',
            'iteminstance' => $otherworkshop->id,
            'itemnumber' => 0,
        ], '*', MUST_EXIST);
        $gradebefore = $DB->get_record('grade_grades',
            ['itemid' => $gradeitem->id, 'userid' => $owner->id], '*', MUST_EXIST);

        $plugin = new \plagiarism_plugin_turnitin();
        try {
            $plugin->update_grade_from_tii($othercm, 23456);
            $this->fail('A workshop submission must not be refreshed using another workshop.');
        } catch (\moodle_exception $e) {
            $this->assertEquals('nopermissions', $e->errorcode);
        }

        $submission = new \Integrations\PhpSdk\TiiSubmission();
        $submission->setSubmissionId(23456);
        $submission->setGrade(80);
        $update = new \ReflectionMethod($plugin, 'update_submission');
        $update->setAccessible(true);
        try {
            $update->invoke($plugin, $othercm, $record->id, $submission, $owner->id);
            $this->fail('The shared update must reject a different workshop.');
        } catch (\moodle_exception $e) {
            $this->assertEquals('nopermissions', $e->errorcode);
        }

        $this->assertEquals(30, $DB->get_field('plagiarism_turnitin_files', 'grade', ['id' => $record->id]));
        $this->assertEquals($gradebefore, $DB->get_record('grade_grades', ['id' => $gradebefore->id], '*', MUST_EXIST));

        $ownitem = $DB->get_record('grade_items', [
            'courseid' => $course->id,
            'itemmodule' => 'workshop',
            'iteminstance' => $workshop->id,
            'itemnumber' => 0,
        ], '*', MUST_EXIST);
        $owngradebefore = $DB->get_record('grade_grades',
            ['itemid' => $ownitem->id, 'userid' => $owner->id], '*', MUST_EXIST);

        // An owner refresh only updates metadata.
        $submission->setOverallSimilarity(55);
        $this->assertTrue($update->invoke($plugin, $cm, $record->id, $submission, $owner->id));
        $this->assertEquals(55, $DB->get_field('plagiarism_turnitin_files', 'similarityscore', ['id' => $record->id]));
        $this->assertEquals(30, $DB->get_field('plagiarism_turnitin_files', 'grade', ['id' => $record->id]));
        $this->assertEquals($owngradebefore, $DB->get_record('grade_grades', ['id' => $owngradebefore->id], '*', MUST_EXIST));

        // A grader refresh writes the gradebook.
        $this->assertTrue($update->invoke($plugin, $cm, $record->id, $submission, null));
        $this->assertEquals(80, $DB->get_field('plagiarism_turnitin_files', 'grade', ['id' => $record->id]));
        $this->assertEquals(80, $DB->get_field('grade_grades', 'rawgrade',
            ['itemid' => $ownitem->id, 'userid' => $owner->id], MUST_EXIST));
        $this->assertEquals($gradebefore, $DB->get_record('grade_grades', ['id' => $gradebefore->id], '*', MUST_EXIST));
    }

    /**
     * An owner refresh on an assignment never writes Moodle grades, and a later grader refresh still does.
     */
    public function test_assign_owner_refresh_is_metadata_only(): void {
        global $CFG, $DB;

        require_once($CFG->libdir . '/gradelib.php');
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'grade' => 100]);
        $cm = get_coursemodule_from_instance('assign', $assign->id, 0, false, MUST_EXIST);
        $owner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');

        $assignsubmissionid = $DB->insert_record('assign_submission', (object)[
            'assignment' => $assign->id,
            'userid' => $owner->id,
            'timecreated' => time(),
            'timemodified' => time(),
            'status' => 'submitted',
            'groupid' => 0,
            'attemptnumber' => 0,
            'latest' => 1,
        ]);
        $DB->insert_record('assignsubmission_onlinetext', (object)[
            'assignment' => $assign->id,
            'submission' => $assignsubmissionid,
            'onlinetext' => 'answer',
            'onlineformat' => FORMAT_HTML,
        ]);

        $record = (object)[
            'cm' => $cm->id,
            'userid' => $owner->id,
            'identifier' => sha1('text_content cm'.$cm->id.' itemid'.$assignsubmissionid.' answer'),
            'externalid' => '56789',
            'submissiontype' => 'text_content',
        ];
        $record->id = $DB->insert_record('plagiarism_turnitin_files', $record);

        $gradeitem = $DB->get_record('grade_items', [
            'courseid' => $course->id,
            'itemmodule' => 'assign',
            'iteminstance' => $assign->id,
            'itemnumber' => 0,
        ], '*', MUST_EXIST);

        $submission = new \Integrations\PhpSdk\TiiSubmission();
        $submission->setSubmissionId(56789);
        $submission->setGrade(70);
        $submission->setOverallSimilarity(25);

        $plugin = new \plagiarism_plugin_turnitin();
        $update = new \ReflectionMethod($plugin, 'update_submission');
        $update->setAccessible(true);

        $this->setUser($owner);
        $this->assertTrue($update->invoke($plugin, $cm, $record->id, $submission, $owner->id));
        $this->assertEquals(25, $DB->get_field('plagiarism_turnitin_files', 'similarityscore', ['id' => $record->id]));
        $this->assertNull($DB->get_field('plagiarism_turnitin_files', 'grade', ['id' => $record->id]));
        $this->assertFalse($DB->record_exists('assign_grades', ['assignment' => $assign->id]));
        $this->assertFalse($DB->record_exists_select('grade_grades',
            'itemid = ? AND userid = ? AND rawgrade IS NOT NULL', [$gradeitem->id, $owner->id]));

        $this->setUser($teacher);
        $this->assertTrue($update->invoke($plugin, $cm, $record->id, $submission, null));
        $this->assertEquals(70, $DB->get_field('plagiarism_turnitin_files', 'grade', ['id' => $record->id]));
        $assigngrade = $DB->get_record('assign_grades', ['assignment' => $assign->id, 'userid' => $owner->id],
            '*', MUST_EXIST);
        $this->assertEquals(70, $assigngrade->grade);
        $this->assertEquals($teacher->id, $assigngrade->grader);
        $this->assertEquals(70, $DB->get_field('grade_grades', 'rawgrade',
            ['itemid' => $gradeitem->id, 'userid' => $owner->id], MUST_EXIST));
    }

    /**
     * Invalid submissions are reported without preventing later submissions in the batch from updating.
     */
    public function test_submission_batch_continues_after_invalid_records(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $workshop = $this->getDataGenerator()->create_module('workshop', ['course' => $course->id]);
        $otherworkshop = $this->getDataGenerator()->create_module('workshop', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('workshop', $workshop->id, 0, false, MUST_EXIST);
        $othercm = get_coursemodule_from_instance('workshop', $otherworkshop->id, 0, false, MUST_EXIST);
        $owner = $this->getDataGenerator()->create_user();
        $otherrecord = (object)[
            'cm' => $othercm->id,
            'userid' => $owner->id,
            'identifier' => 'other-workshop-answer',
            'externalid' => '34567',
            'similarityscore' => 10,
        ];
        $otherrecord->id = $DB->insert_record('plagiarism_turnitin_files', $otherrecord);
        $record = (object)[
            'cm' => $cm->id,
            'userid' => $owner->id,
            'identifier' => 'workshop-answer',
            'externalid' => '45678',
            'similarityscore' => 10,
        ];
        $record->id = $DB->insert_record('plagiarism_turnitin_files', $record);

        $missing = new \Integrations\PhpSdk\TiiSubmission();
        $missing->setSubmissionId(12345);
        $mismatched = new \Integrations\PhpSdk\TiiSubmission();
        $mismatched->setSubmissionId(34567);
        $mismatched->setOverallSimilarity(80);
        $valid = new \Integrations\PhpSdk\TiiSubmission();
        $valid->setSubmissionId(45678);
        $valid->setOverallSimilarity(40);

        $comms = $this->getMockBuilder(\turnitin_comms::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['handle_exceptions'])
            ->getMock();
        $comms->expects($this->exactly(2))->method('handle_exceptions')
            ->with($this->isInstanceOf(\Exception::class), 'tiisubmissiongeterror', false);
        $plugin = new \plagiarism_plugin_turnitin();
        $updatebatch = new \ReflectionMethod($plugin, 'update_submission_batch');
        $updatebatch->setAccessible(true);

        $this->assertFalse($updatebatch->invoke($plugin, $cm, [$missing, $mismatched, $valid], $comms));
        $this->assertEquals(10, $DB->get_field('plagiarism_turnitin_files', 'similarityscore', ['id' => $otherrecord->id]));
        $this->assertEquals(40, $DB->get_field('plagiarism_turnitin_files', 'similarityscore', ['id' => $record->id]));
    }

    /**
     * Graders must have a teacher role in the course and the activity grading capability.
     */
    public function test_is_course_grader(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('quiz', $quiz->id, 0, false, MUST_EXIST);
        $coursecontext = \context_course::instance($course->id);
        $modulecontext = \context_module::instance($cm->id);
        $teacherrole = $DB->get_record('role', ['shortname' => 'teacher'], '*', MUST_EXIST);
        $editingrole = $DB->get_record('role', ['shortname' => 'editingteacher'], '*', MUST_EXIST);
        $studentrole = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
        $teacher = $this->getDataGenerator()->create_user();
        $editingteacher = $this->getDataGenerator()->create_user();
        $student = $this->getDataGenerator()->create_user();
        $activityteacher = $this->getDataGenerator()->create_user();
        role_assign($teacherrole->id, $teacher->id, $coursecontext->id);
        role_assign($editingrole->id, $editingteacher->id, $coursecontext->id);
        role_assign($studentrole->id, $student->id, $coursecontext->id);
        role_assign($teacherrole->id, $activityteacher->id, $modulecontext->id);
        assign_capability('mod/quiz:grade', CAP_ALLOW, $studentrole->id, $modulecontext->id, true);
        accesslib_clear_all_caches_for_unit_testing();

        $plugin = new \plagiarism_plugin_turnitin();
        $this->assertTrue($plugin->is_course_grader($cm, $teacher->id));
        $this->assertTrue($plugin->is_course_grader($cm, $editingteacher->id));
        $this->assertFalse($plugin->is_course_grader($cm, $student->id));
        $this->assertFalse($plugin->is_course_grader($cm, $activityteacher->id));

        assign_capability('mod/quiz:grade', CAP_PROHIBIT, $teacherrole->id, $modulecontext->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertFalse($plugin->is_course_grader($cm, $teacher->id));
    }

    /**
     * Forum and workshop graders need the activity grading capability, not the report viewing capability.
     */
    public function test_is_course_grader_uses_grading_capability(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $teacherrole = $DB->get_record('role', ['shortname' => 'teacher'], '*', MUST_EXIST);
        $plugin = new \plagiarism_plugin_turnitin();

        $capabilities = ['forum' => 'mod/forum:grade', 'workshop' => 'mod/workshop:overridegrades'];
        foreach ($capabilities as $modname => $capability) {
            $module = $this->getDataGenerator()->create_module($modname, ['course' => $course->id]);
            $cm = get_coursemodule_from_instance($modname, $module->id, 0, false, MUST_EXIST);
            $modulecontext = \context_module::instance($cm->id);
            $this->assertTrue($plugin->is_course_grader($cm, $teacher->id), $modname);

            assign_capability($capability, CAP_PROHIBIT, $teacherrole->id, $modulecontext->id, true);
            assign_capability('plagiarism/turnitin:viewfullreport', CAP_ALLOW, $teacherrole->id, $modulecontext->id, true);
            accesslib_clear_all_caches_for_unit_testing();
            $this->assertTrue(has_capability('plagiarism/turnitin:viewfullreport', $modulecontext, $teacher->id));
            $this->assertFalse($plugin->is_course_grader($cm, $teacher->id), $modname);
        }
    }

    /**
     * Only the submission owner or a course grader may refresh a submission.
     */
    public function test_can_refresh_submission(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('assign', $assign->id, 0, false, MUST_EXIST);
        $owner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $otherstudent = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $grader = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $categoryteacher = $this->getDataGenerator()->create_user();
        $editingrole = $DB->get_record('role', ['shortname' => 'editingteacher'], '*', MUST_EXIST);
        role_assign($editingrole->id, $categoryteacher->id, \context_coursecat::instance($course->category)->id);
        accesslib_clear_all_caches_for_unit_testing();

        $plugin = new \plagiarism_plugin_turnitin();
        $this->assertTrue($plugin->can_refresh_submission($cm, $owner->id, $owner->id));
        $this->assertFalse($plugin->can_refresh_submission($cm, $owner->id, $otherstudent->id));
        $this->assertTrue($plugin->can_refresh_submission($cm, $owner->id, $grader->id));
        $this->assertFalse($plugin->can_refresh_submission($cm, $owner->id, $categoryteacher->id));
    }

    /**
     * The document viewer role follows the activity's tutor check in the module context.
     */
    public function test_get_dv_role(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('assign', $assign->id, 0, false, MUST_EXIST);
        $forumcm = get_coursemodule_from_instance('forum', $forum->id, 0, false, MUST_EXIST);
        $modulecontext = \context_module::instance($cm->id);
        $teacherrole = $DB->get_record('role', ['shortname' => 'teacher'], '*', MUST_EXIST);

        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'teacher');
        $editingteacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $activityteacher = $this->getDataGenerator()->create_user();
        role_assign($teacherrole->id, $activityteacher->id, $modulecontext->id);

        $plugin = new \plagiarism_plugin_turnitin();

        $this->setUser($teacher);
        $this->assertEquals('Instructor', $plugin->get_dv_role($cm));
        // Forums use plagiarism/turnitin:viewfullreport, which non-editing teachers lack by default.
        $this->assertEquals('Learner', $plugin->get_dv_role($forumcm));

        $this->setUser($editingteacher);
        $this->assertEquals('Instructor', $plugin->get_dv_role($forumcm));

        $this->setUser($student);
        $this->assertEquals('Learner', $plugin->get_dv_role($cm));
        $this->assertEquals('Learner', $plugin->get_dv_role($forumcm));

        // A grader granted only on the activity is an Instructor for that activity.
        $this->setUser($activityteacher);
        $this->assertEquals('Instructor', $plugin->get_dv_role($cm));

        // A course grader prohibited from grading this activity is a Learner for it.
        assign_capability('mod/assign:grade', CAP_PROHIBIT, $teacherrole->id, $modulecontext->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->setUser($teacher);
        $this->assertEquals('Learner', $plugin->get_dv_role($cm));
    }

    /**
     * A document viewer launch is bound to a paper in the requested activity, and Learners to their own paper.
     */
    public function test_can_launch_dv(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $otherassign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('assign', $assign->id, 0, false, MUST_EXIST);
        $othercm = get_coursemodule_from_instance('assign', $otherassign->id, 0, false, MUST_EXIST);
        $owner = $this->getDataGenerator()->create_user();
        $otherstudent = $this->getDataGenerator()->create_user();
        $teacher = $this->getDataGenerator()->create_user();

        $DB->insert_record('plagiarism_turnitin_files', (object)[
            'cm' => $cm->id,
            'userid' => $owner->id,
            'identifier' => 'paper',
            'externalid' => '34567',
        ]);
        $DB->insert_record('plagiarism_turnitin_files', (object)[
            'cm' => $othercm->id,
            'userid' => $owner->id,
            'identifier' => 'otherpaper',
            'externalid' => '45678',
        ]);

        $plugin = new \plagiarism_plugin_turnitin();

        // Learners may only launch their own paper in the requested activity.
        $this->assertTrue($plugin->can_launch_dv($cm, 34567, $owner->id, 'Learner'));
        $this->assertFalse($plugin->can_launch_dv($cm, 34567, $otherstudent->id, 'Learner'));
        $this->assertFalse($plugin->can_launch_dv($cm, 45678, $owner->id, 'Learner'));

        // Instructors may launch any paper, but only in the requested activity.
        $this->assertTrue($plugin->can_launch_dv($cm, 34567, $teacher->id, 'Instructor'));
        $this->assertFalse($plugin->can_launch_dv($cm, 45678, $teacher->id, 'Instructor'));

        // An unknown paper is always rejected.
        $this->assertFalse($plugin->can_launch_dv($cm, 99999, $owner->id, 'Learner'));
        $this->assertFalse($plugin->can_launch_dv($cm, 99999, $teacher->id, 'Instructor'));
    }

    /**
     * Activity log lines identify the acting user and, outside CLI, the request IP.
     */
    public function test_activitylog_actor(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $this->assertSame('[User ID: '.$user->id.', IP: n/a (CLI)]', plagiarism_turnitin_activitylog_actor());
    }

    /**
     * Test that LTI tool launches are only enabled when the UI would show the launch link.
     *
     * @return void
     */
    public function test_is_lti_launch_enabled(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $cm = get_coursemodule_from_instance('assign', $assign->id, 0, false, MUST_EXIST);
        $plugin = new \plagiarism_plugin_turnitin();
        $tools = ['peermark_manager', 'peermark_reviews', 'rubric_view'];

        $setcmconfig = function($name, $value, $cmid) use ($DB) {
            $DB->delete_records('plagiarism_turnitin_config', ['cm' => $cmid, 'name' => $name]);
            $DB->insert_record('plagiarism_turnitin_config', (object)[
                'cm' => $cmid,
                'name' => $name,
                'value' => $value,
                'config_hash' => $cmid . '_' . $name,
            ]);
        };

        set_config('plagiarism_turnitin_enablepeermark', 1, 'plagiarism_turnitin');
        set_config('plagiarism_turnitin_usegrademark', 1, 'plagiarism_turnitin');

        // Turnitin not set on the module.
        foreach ($tools as $tool) {
            $this->assertFalse($plugin->is_lti_launch_enabled($cm, $tool));
        }

        // Turnitin disabled on the module.
        $setcmconfig('use_turnitin', '0', $cm->id);
        foreach ($tools as $tool) {
            $this->assertFalse($plugin->is_lti_launch_enabled($cm, $tool));
        }

        $setcmconfig('use_turnitin', '1', $cm->id);

        // PeerMark disabled site-wide.
        set_config('plagiarism_turnitin_enablepeermark', 0, 'plagiarism_turnitin');
        $this->assertFalse($plugin->is_lti_launch_enabled($cm, 'peermark_manager'));
        $this->assertFalse($plugin->is_lti_launch_enabled($cm, 'peermark_reviews'));

        // PeerMark enabled, no Turnitin assignment yet.
        set_config('plagiarism_turnitin_enablepeermark', 1, 'plagiarism_turnitin');
        $this->assertTrue($plugin->is_lti_launch_enabled($cm, 'peermark_manager'));
        $this->assertFalse($plugin->is_lti_launch_enabled($cm, 'peermark_reviews'));

        // GradeMark disabled site-wide.
        set_config('plagiarism_turnitin_usegrademark', 0, 'plagiarism_turnitin');
        $setcmconfig('plagiarism_rubric', '123', $cm->id);
        $setcmconfig('turnitin_assignid', '456', $cm->id);
        $this->assertFalse($plugin->is_lti_launch_enabled($cm, 'rubric_view'));

        // PeerMark enabled with a Turnitin assignment.
        $this->assertTrue($plugin->is_lti_launch_enabled($cm, 'peermark_manager'));
        $this->assertTrue($plugin->is_lti_launch_enabled($cm, 'peermark_reviews'));

        // GradeMark enabled, rubric and assignment set.
        set_config('plagiarism_turnitin_usegrademark', 1, 'plagiarism_turnitin');
        $this->assertTrue($plugin->is_lti_launch_enabled($cm, 'rubric_view'));

        // No rubric attached.
        $DB->delete_records('plagiarism_turnitin_config', ['cm' => $cm->id, 'name' => 'plagiarism_rubric']);
        $this->assertFalse($plugin->is_lti_launch_enabled($cm, 'rubric_view'));

        // Rubric attached but no Turnitin assignment.
        $setcmconfig('plagiarism_rubric', '123', $cm->id);
        $DB->delete_records('plagiarism_turnitin_config', ['cm' => $cm->id, 'name' => 'turnitin_assignid']);
        $this->assertFalse($plugin->is_lti_launch_enabled($cm, 'rubric_view'));

        // Unknown tool.
        $this->assertFalse($plugin->is_lti_launch_enabled($cm, 'unknown_tool'));

        // Site-wide locked use_turnitin overrides the module value.
        $setcmconfig('use_turnitin', '0', $cm->id);
        $this->assertFalse($plugin->is_lti_launch_enabled($cm, 'peermark_manager'));
        $setcmconfig('use_turnitin', '1', null);
        $setcmconfig('use_turnitin_lock', '1', null);
        $this->assertTrue($plugin->is_lti_launch_enabled($cm, 'peermark_manager'));
    }

    /**
     * Refreshing the rubric select without a valid sesskey must be rejected before any Turnitin call.
     *
     * @return void
     */
    public function test_get_rubric_select_options_requires_sesskey(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        $plugin = new \plagiarism_plugin_turnitin();
        $_SERVER['REQUEST_METHOD'] = 'POST';

        foreach ([null, 'invalid'] as $sesskey) {
            $_POST = is_null($sesskey) ? [] : ['sesskey' => $sesskey];
            try {
                $plugin->get_rubric_select_options($course->id, 0, 'assign');
                $this->fail('Expected moodle_exception for missing or invalid sesskey.');
            } catch (\moodle_exception $e) {
                $this->assertEquals(is_null($sesskey) ? 'missingparam' : 'invalidsesskey', $e->errorcode);
            }
            $this->assertFalse($DB->record_exists('plagiarism_turnitin_users', ['userid' => $teacher->id]));
        }
    }

    /**
     * Refreshing the rubric select via GET must be rejected even with a valid sesskey.
     *
     * @return void
     */
    public function test_get_rubric_select_options_requires_post(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        $plugin = new \plagiarism_plugin_turnitin();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = ['sesskey' => sesskey()];

        try {
            $plugin->get_rubric_select_options($course->id, 0, 'assign');
            $this->fail('Expected moodle_exception for GET request.');
        } catch (\moodle_exception $e) {
            $this->assertEquals('invalidrequest', $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('plagiarism_turnitin_users', ['userid' => $teacher->id]));
    }

    /**
     * Users who cannot update the course get no rubric options and trigger no Turnitin calls.
     *
     * @return void
     */
    public function test_get_rubric_select_options_requires_course_update(): void {
        global $DB;

        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        $plugin = new \plagiarism_plugin_turnitin();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['sesskey' => sesskey()];

        $this->assertSame([], $plugin->get_rubric_select_options($course->id, 0, 'assign'));
        $this->assertFalse($DB->record_exists('plagiarism_turnitin_users', ['userid' => $student->id]));
    }

    /**
     * Test that the plugin is configured correctly.
     *
     * @return void
     */
    public function test_is_plugin_configured(): void {
        $this->resetAfterTest();

        $plagiarismturnitin = new \plagiarism_plugin_turnitin();

        // Check if plugin is configured with no plugin config set.
        $ispluginconfigured = $plagiarismturnitin->is_plugin_configured();
        $this->assertEquals(false, $ispluginconfigured);

        // Check if plugin is configured with only account id set.
        set_config('plagiarism_turnitin_accountid', '1001', 'plagiarism_turnitin');
        $ispluginconfigured = $plagiarismturnitin->is_plugin_configured();
        $this->assertEquals(false, $ispluginconfigured);

        // Check if plugin is configured with account id and apiurl set.
        set_config('plagiarism_turnitin_apiurl', 'http://www.test.com', 'plagiarism_turnitin');
        $ispluginconfigured = $plagiarismturnitin->is_plugin_configured();
        $this->assertEquals(false, $ispluginconfigured);

        // Check if plugin is configured with account id, apiurl and secretkey set.
        set_config('plagiarism_turnitin_secretkey', 'ABCDEFGH', 'plagiarism_turnitin');
        $ispluginconfigured = $plagiarismturnitin->is_plugin_configured();
        $this->assertEquals(true, $ispluginconfigured);
    }

    /**
     * Test that group submissions are correctly checked.
     *
     * @return void
     * @throws \coding_exception
     * @throws \moodle_exception
     */
    public function test_check_group_submission(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/assign/tests/base_test.php');

        $this->resetAfterTest(true);

        $result = $this->create_assign_with_student_and_teacher([
            'assignsubmission_onlinetext_enabled' => 1,
            'teamsubmission' => 1,
        ]);
        $assignmodule = $result['assign'];
        $student = $result['student'];
        $course = $result['course'];
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $cm = get_coursemodule_from_instance('assign', $assignmodule->id);
        $context = \context_module::instance($cm->id);
        $assign = new \testable_assign($context, $cm, $course);

        groups_add_member($group, $student);

        $this->setUser($student);
        $submission = $assign->get_group_submission($student->id, $group->id, true);
        $submission->status = ASSIGN_SUBMISSION_STATUS_SUBMITTED;
        $assign->testable_update_submission($submission, $student->id, true, false);
        $data = new \stdClass();
        $data->onlinetext_editor = ['itemid' => file_get_unused_draft_itemid(),
                                         'text' => 'Submission text',
                                         'format' => FORMAT_MOODLE, ];
        $plugin = $assign->get_submission_plugin_by_type('onlinetext');
        $plugin->save($submission, $data);

        $plagiarismturnitin = new \plagiarism_plugin_turnitin();
        $response = $plagiarismturnitin->check_group_submission($cm, $student->id);

        // Test should pass as we return the correct group ID.
        $this->assertEquals($group->id, $response);

        // Test a non-group submission.
        $result = $this->create_assign_with_student_and_teacher([
            'assignsubmission_onlinetext_enabled' => 1,
            'teamsubmission' => 0,
        ]);
        $assignmodule = $result['assign'];
        $student = $result['student'];
        $course = $result['course'];
        $cm = get_coursemodule_from_instance('assign', $assignmodule->id);
        $context = \context_module::instance($cm->id);
        $assign = new \testable_assign($context, $cm, $course);

        $this->setUser($student);
        $submission = $assign->get_user_submission($student->id, true);
        $submission->status = ASSIGN_SUBMISSION_STATUS_SUBMITTED;
        $assign->testable_update_submission($submission, $student->id, true, false);
        $data = new \stdClass();
        $data->onlinetext_editor = ['itemid' => file_get_unused_draft_itemid(),
                                         'text' => 'Submission text',
                                         'format' => FORMAT_MOODLE, ];
        $plugin = $assign->get_submission_plugin_by_type('onlinetext');
        $plugin->save($submission, $data);

        $plagiarismturnitin = new \plagiarism_plugin_turnitin();
        $response = $plagiarismturnitin->check_group_submission($cm, $student->id);

        // Test should pass as we return false when checking the group ID.
        $this->assertFalse($response);
    }

    /**
     * Create a a course, assignment module instance, student and teacher and enrol them in
     * the course.
     *
     * @param array $params parameters to be provided to the assignment module creation
     * @return array containing the course, assignment module, student and teacher
     */
    public function create_assign_with_student_and_teacher($params = []) {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $params = array_merge([
            'course' => $course->id,
            'name' => 'assignment',
            'intro' => 'assignment intro text',
        ], $params);

        // Create a course and assignment and users.
        $assign = $this->getDataGenerator()->create_module('assign', $params);

        $cm = get_coursemodule_from_instance('assign', $assign->id);
        $context = \context_module::instance($cm->id);

        $student = $this->getDataGenerator()->create_user();
        $studentrole = $DB->get_record('role', ['shortname' => 'student']);
        $this->getDataGenerator()->enrol_user($student->id, $course->id, $studentrole->id);
        $teacher = $this->getDataGenerator()->create_user();
        $teacherrole = $DB->get_record('role', ['shortname' => 'teacher']);
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, $teacherrole->id);

        assign_capability('mod/assign:view', CAP_ALLOW, $teacherrole->id, $context->id, true);
        assign_capability('mod/assign:viewgrades', CAP_ALLOW, $teacherrole->id, $context->id, true);
        assign_capability('mod/assign:grade', CAP_ALLOW, $teacherrole->id, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();

        return [
            'course' => $course,
            'assign' => $assign,
            'student' => $student,
            'teacher' => $teacher,
        ];
    }

    /**
     * Test that the data returned from the report gen speed param function is what we expect.
     */
    public function test_plagiarism_get_report_gen_speed_params(): void {
        $this->resetAfterTest();

        $expected = new \stdClass();
        $expected->num_resubmissions = 3;
        $expected->num_hours = 24;

        $plagiarismturnitin = new \plagiarism_plugin_turnitin();
        $response = $plagiarismturnitin->plagiarism_get_report_gen_speed_params();

        $this->assertEquals($expected, $response);
    }

    /**
     * Test that the set config function saves a config.
     */
    public function test_plagiarism_set_config(): void {
        $this->resetAfterTest();

        $plagiarismturnitin = new \plagiarism_plugin_turnitin();

        // Check that we can set config value when a full property name is given.
        $data = new \stdClass();
        $data->plagiarism_turnitin_accountid = 123456789;
        $property = "plagiarism_turnitin_accountid";

        $plagiarismturnitin->plagiarism_set_config($data, $property);

        // Get the config.
        $config = $plagiarismturnitin->plagiarism_turnitin_admin_config();

        $this->assertEquals(123456789, $config->plagiarism_turnitin_accountid);

        // Check that we can set config value when a partial property name is given.
        $data = new \stdClass();
        $data->secretkey = "Test";
        $property = "secretkey";
        $plagiarismturnitin->plagiarism_set_config($data, $property);

        // Get the config.
        $config = $plagiarismturnitin->plagiarism_turnitin_admin_config();

        $this->assertEquals("Test", $config->plagiarism_turnitin_secretkey);

        // Check that an undefined property does not set a config value.
        $data = new \stdClass();
        $data->test = "Test";
        $property = "NotTest";
        $plagiarismturnitin->plagiarism_set_config($data, $property);

        // Get the config.
        $config = $plagiarismturnitin->plagiarism_turnitin_admin_config();

        if (method_exists($this, 'assertObjectNotHasProperty')) {
            $this->assertObjectNotHasProperty("plagiarism_turnitin_test", $config);
        } else {
            $this->assertObjectNotHasAttribute("plagiarism_turnitin_test", $config);
        }
    }

    /**
     * Seed an existing site default so save_default_settings() exercises both the update and insert paths.
     *
     * @return \plagiarism_plugin_turnitin
     */
    private function seed_default_settings(): \plagiarism_plugin_turnitin {
        global $DB;

        $DB->insert_record('plagiarism_turnitin_config', (object)[
            'cm' => null,
            'name' => 'use_turnitin',
            'value' => '0',
            'config_hash' => '_use_turnitin',
        ]);

        return new \plagiarism_plugin_turnitin();
    }

    /**
     * Saving default settings without a valid sesskey must not change the site defaults.
     */
    public function test_save_default_settings_requires_sesskey(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $plugin = $this->seed_default_settings();
        $_SERVER['REQUEST_METHOD'] = 'POST';

        foreach ([null, 'invalid'] as $sesskey) {
            $_POST = ['use_turnitin' => '1'];
            if (!is_null($sesskey)) {
                $_POST['sesskey'] = $sesskey;
            }
            try {
                $plugin->save_default_settings($plugin->get_settings());
                $this->fail('Expected moodle_exception for missing or invalid sesskey.');
            } catch (\moodle_exception $e) {
                $this->assertEquals(is_null($sesskey) ? 'missingparam' : 'invalidsesskey', $e->errorcode);
            }
            $this->assertEquals(1, $DB->count_records('plagiarism_turnitin_config'));
            $this->assertEquals('0', $DB->get_field('plagiarism_turnitin_config', 'value',
                ['cm' => null, 'name' => 'use_turnitin']));
        }
    }

    /**
     * Saving default settings via GET must be rejected even with a valid sesskey.
     */
    public function test_save_default_settings_requires_post(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $plugin = $this->seed_default_settings();
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = ['use_turnitin' => '1', 'sesskey' => sesskey()];

        try {
            $plugin->save_default_settings($plugin->get_settings());
            $this->fail('Expected moodle_exception for GET request.');
        } catch (\moodle_exception $e) {
            $this->assertEquals('invalidrequest', $e->errorcode);
        }
        $this->assertEquals(1, $DB->count_records('plagiarism_turnitin_config'));
        $this->assertEquals('0', $DB->get_field('plagiarism_turnitin_config', 'value',
            ['cm' => null, 'name' => 'use_turnitin']));
    }

    /**
     * A valid POST with sesskey updates existing defaults and inserts new ones, including lock settings.
     */
    public function test_save_default_settings_saves_defaults(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $plugin = $this->seed_default_settings();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'sesskey' => sesskey(),
            'use_turnitin' => '1',
            'use_turnitin_lock' => '1',
            'plagiarism_locked_message' => 'Locked by admin',
        ];

        $plugin->save_default_settings($plugin->get_settings());

        $defaults = $DB->get_records_menu('plagiarism_turnitin_config', ['cm' => null], '', 'name,value');
        $this->assertCount(count($plugin->get_settings_fields()) * 2 + 1, $defaults);
        $this->assertEquals('1', $defaults['use_turnitin']);
        $this->assertEquals('1', $defaults['use_turnitin_lock']);
        $this->assertEquals('Locked by admin', $defaults['plagiarism_locked_message']);
        $this->assertEquals(1, $DB->count_records('plagiarism_turnitin_config', ['cm' => null, 'name' => 'use_turnitin']));
    }

    /**
     * Changing a default setting triggers exactly one default_setting_updated event with old and new values.
     */
    public function test_save_default_settings_triggers_event_per_changed_field(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $plugin = $this->seed_default_settings();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['sesskey' => sesskey()];

        // First save inserts every field with an empty value; only use_turnitin ('0' => '') changes.
        $sink = $this->redirectEvents();
        $plugin->save_default_settings($plugin->get_settings());
        $events = $sink->get_events();
        $sink->close();
        $this->assertCount(1, $events);
        $this->assertEquals('use_turnitin', $events[0]->other['name']);

        $_POST = ['sesskey' => sesskey(), 'use_turnitin' => '1'];
        $sink = $this->redirectEvents();
        $plugin->save_default_settings($plugin->get_settings());
        $events = $sink->get_events();
        $sink->close();

        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(\plagiarism_turnitin\event\default_setting_updated::class, $event);
        $configid = $DB->get_field('plagiarism_turnitin_config', 'id', ['cm' => null, 'name' => 'use_turnitin']);
        $this->assertEquals($configid, $event->objectid);
        $this->assertEquals(get_admin()->id, $event->userid);
        $this->assertEquals(\context_system::instance(), $event->get_context());
        $this->assertSame(['name' => 'use_turnitin', 'oldvalue' => '', 'value' => '1'], $event->other);

        // Re-saving the same values triggers nothing.
        $sink = $this->redirectEvents();
        $plugin->save_default_settings($plugin->get_settings());
        $this->assertCount(0, $sink->get_events());
        $sink->close();
    }

    /**
     * Default changes are written to the diagnostic activity log with actor, values and timestamp.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_save_default_settings_writes_activity_log(): void {
        global $CFG, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('plagiarism_turnitin_enablediagnostic', 1, 'plagiarism_turnitin');
        $originaltempdir = $CFG->tempdir;
        $CFG->tempdir = make_request_directory();
        $oldpost = $_POST;
        $oldmethod = $_SERVER['REQUEST_METHOD'] ?? null;

        try {
            $plugin = $this->seed_default_settings();
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = [
                'sesskey' => sesskey(),
                'use_turnitin' => '1',
                'plagiarism_locked_message' => 'Contact "support"',
            ];
            $plugin->save_default_settings($plugin->get_settings());

            $logfile = $CFG->tempdir.'/plagiarism_turnitin/logs/activitylog_'.gmdate('Y-m-d').'.txt';
            $this->assertFileExists($logfile);
            $lines = file($logfile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $this->assertCount(2, $lines);
            $prefix = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} [+-]\d{4} '.
                '\(DEFAULT_SETTING_UPDATED\) \[User ID: '.$USER->id.', IP: n\/a \(CLI\)\] - '.
                'Default setting changed by Moodle user ID '.$USER->id.': /';
            $this->assertMatchesRegularExpression($prefix, $lines[0]);
            $this->assertStringContainsString('use_turnitin from "0" to "1".', $lines[0]);
            $this->assertMatchesRegularExpression($prefix, $lines[1]);
            $this->assertStringContainsString('plagiarism_locked_message from null to "Contact \\"support\\"".', $lines[1]);

            $plugin->save_default_settings($plugin->get_settings());
            $this->assertSame($lines, file($logfile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        } finally {
            $CFG->tempdir = $originaltempdir;
            $_POST = $oldpost;
            if ($oldmethod === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $oldmethod;
            }
        }
    }

    /**
     * Changing a plugin config value writes one config_log row attributed to the current user.
     */
    public function test_set_config_logged_writes_config_log(): void {
        global $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('plagiarism_turnitin_accountid', '1001', 'plagiarism_turnitin');

        $sink = $this->redirectEvents();
        \plagiarism_plugin_turnitin::set_config_logged('plagiarism_turnitin_accountid', '2002');
        $events = $sink->get_events();
        $sink->close();

        $logs = $DB->get_records('config_log', ['plugin' => 'plagiarism_turnitin', 'name' => 'plagiarism_turnitin_accountid']);
        $this->assertCount(1, $logs);
        $log = reset($logs);
        $this->assertEquals('1001', $log->oldvalue);
        $this->assertEquals('2002', $log->value);
        $this->assertEquals($USER->id, $log->userid);
        $this->assertEquals('2002', get_config('plagiarism_turnitin', 'plagiarism_turnitin_accountid'));
        $this->assertCount(1, $events);
        $this->assertInstanceOf(\core\event\config_log_created::class, $events[0]);

        // Unchanged value: no row.
        \plagiarism_plugin_turnitin::set_config_logged('plagiarism_turnitin_accountid', '2002');
        $conditions = ['plugin' => 'plagiarism_turnitin', 'name' => 'plagiarism_turnitin_accountid'];
        $this->assertEquals(1, $DB->count_records('config_log', $conditions));
    }

    /**
     * Secrets are masked in config_log and never appear in any log or event.
     */
    public function test_set_config_logged_masks_secrets(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        unset_config('plagiarism_turnitin_secretkey', 'plagiarism_turnitin');

        $sink = $this->redirectEvents();
        $data = (object)['plagiarism_turnitin_secretkey' => 'FirstSecret123', 'plagiarism_turnitin_pseudosalt' => 'SaltySalt'];
        \plagiarism_plugin_turnitin::plagiarism_set_config($data, 'plagiarism_turnitin_secretkey');
        \plagiarism_plugin_turnitin::plagiarism_set_config($data, 'plagiarism_turnitin_pseudosalt');
        $data->plagiarism_turnitin_secretkey = 'SecondSecret456';
        \plagiarism_plugin_turnitin::plagiarism_set_config($data, 'plagiarism_turnitin_secretkey');
        $events = $sink->get_events();
        $sink->close();

        $this->assertEquals('SecondSecret456', get_config('plagiarism_turnitin', 'plagiarism_turnitin_secretkey'));
        $logs = array_values($DB->get_records('config_log', ['plugin' => 'plagiarism_turnitin'], 'id ASC'));
        $this->assertCount(3, $logs);
        $this->assertNull($logs[0]->oldvalue);
        $this->assertEquals('********', $logs[0]->value);
        $this->assertNull($logs[1]->oldvalue);
        $this->assertEquals('********', $logs[1]->value);
        $this->assertEquals('********', $logs[2]->oldvalue);
        $this->assertEquals('********', $logs[2]->value);
        $this->assertCount(3, $events);

        $serialised = json_encode($logs) . json_encode(array_map(fn($e) => $e->get_data(), $events));
        foreach (['FirstSecret123', 'SecondSecret456', 'SaltySalt'] as $secret) {
            $this->assertStringNotContainsString($secret, $serialised);
        }
    }

    /**
     * The default_setting_updated event requires the setting name and values.
     */
    public function test_default_setting_updated_event_validates_required_data(): void {
        $this->resetAfterTest();
        $this->expectException(\coding_exception::class);
        \plagiarism_turnitin\event\default_setting_updated::create([
            'objectid' => 1,
            'context' => \context_system::instance(),
            'other' => ['name' => 'use_turnitin', 'value' => '1'],
        ]);
    }
}
