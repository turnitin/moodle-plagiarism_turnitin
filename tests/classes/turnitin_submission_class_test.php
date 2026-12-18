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
 * Unit tests for plagiarism/turnitin/classes/turnitin_submission.class.php.
 *
 * @package   plagiarism_turnitin
 * @copyright 2026 Turnitin
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_turnitin;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/plagiarism/turnitin/lib.php');
require_once($CFG->dirroot . '/plagiarism/turnitin/tests/lib_test.php');

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests that requeuing a submission is restricted to errored rows and to tutors on the submission's module.
 *
 * Requeuing a text_content row that already has an externalid makes the cron call delete_tii_submission()
 * when plagiarism_report_gen = 0, so an unauthorised requeue would irreversibly delete the student's paper.
 */
#[CoversClass('\turnitin_submission')]
final class turnitin_submission_class_test extends \advanced_testcase {

    /** @var array course, assign, student and teacher */
    private $setup;

    /** @var \stdClass */
    private $cm;

    /** @var string */
    private const REQUEUE_EVENT = \plagiarism_turnitin\event\submission_requeued::class;

    /** @var \stdClass */
    private $assignsubmission;

    public function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();

        $libtest = new lib_test('create_assign_with_student_and_teacher');
        $this->setup = $libtest->create_assign_with_student_and_teacher(['assignsubmission_onlinetext_enabled' => 1]);
        $this->cm = get_coursemodule_from_instance('assign', $this->setup['assign']->id);

        $this->assignsubmission = (object)[
            'assignment' => $this->setup['assign']->id,
            'userid' => $this->setup['student']->id,
            'status' => 'submitted',
            'timecreated' => time(),
            'timemodified' => time(),
            'latest' => 1,
            'attemptnumber' => 0,
        ];
        $this->assignsubmission->id = $DB->insert_record('assign_submission', $this->assignsubmission);
        $DB->insert_record('assignsubmission_onlinetext', (object)[
            'assignment' => $this->setup['assign']->id,
            'submission' => $this->assignsubmission->id,
            'onlinetext' => 'Student essay',
            'onlineformat' => FORMAT_HTML,
        ]);
    }

    /**
     * Insert a text_content plagiarism file for the student that has already been sent to Turnitin.
     *
     * @param string $statuscode
     * @return int
     */
    private function create_text_submission(string $statuscode, int $externalid = 123456789): int {
        global $DB;

        // The externalid column has a unique index, so callers creating several rows must vary it.
        return $DB->insert_record('plagiarism_turnitin_files', (object)[
            'cm' => $this->cm->id,
            'userid' => $this->setup['student']->id,
            'identifier' => sha1('Student essay'),
            'statuscode' => $statuscode,
            'similarityscore' => 12,
            'externalid' => $externalid,
            'attempt' => 1,
            'transmatch' => 0,
            'lastmodified' => time(),
            'submissiontype' => 'text_content',
            'itemid' => $this->assignsubmission->id,
            'submitter' => $this->setup['student']->id,
        ]);
    }

    /**
     * Return the events that are (or, when $match is false, are not) instances of the given class.
     *
     * @param array $events
     * @param string $class
     * @param bool $match
     * @return array
     */
    private function filter_events(array $events, string $class, bool $match = true): array {
        return array_values(array_filter($events, fn($event) => ($event instanceof $class) === $match));
    }

    public function test_only_errored_submissions_can_be_requeued(): void {
        foreach (['success', 'queued', 'pending', 'deleted'] as $i => $statuscode) {
            $submission = new \turnitin_submission($this->create_text_submission($statuscode, 1000 + $i));
            $this->assertFalse($submission->can_be_requeued(), $statuscode);
        }

        $submission = new \turnitin_submission($this->create_text_submission('error', 2000));
        $this->assertTrue($submission->can_be_requeued());
    }

    public function test_missing_submission_cannot_be_requeued(): void {
        $submission = new \turnitin_submission(999999);
        $this->assertFalse($submission->can_be_requeued());
        $this->assertFalse($submission->current_user_can_requeue());
        $this->assertFalse($submission->recreate_submission_event());
    }

    public function test_only_tutor_on_submission_module_can_requeue(): void {
        $id = $this->create_text_submission('error');

        $this->setUser(get_admin());
        $this->assertTrue((new \turnitin_submission($id))->current_user_can_requeue());

        $this->setUser($this->setup['student']);
        $this->assertFalse((new \turnitin_submission($id))->current_user_can_requeue());

        $otherstudent = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($otherstudent->id, $this->setup['course']->id, 'student');
        $this->setUser($otherstudent);
        $this->assertFalse((new \turnitin_submission($id))->current_user_can_requeue());

        // A teacher in a different course must not be able to requeue this course's submissions.
        $othercourse = $this->getDataGenerator()->create_course();
        $otherteacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($otherteacher->id, $othercourse->id, 'editingteacher');
        $this->setUser($otherteacher);
        $this->assertFalse((new \turnitin_submission($id))->current_user_can_requeue());

        $this->setUser($this->setup['teacher']);
        $this->assertTrue((new \turnitin_submission($id))->current_user_can_requeue());
    }

    public function test_tutor_cannot_requeue_non_errored_submission(): void {
        $this->setUser($this->setup['teacher']);

        foreach (['success', 'deleted'] as $i => $statuscode) {
            $this->assertFalse((new \turnitin_submission($this->create_text_submission($statuscode, 1000 + $i)))
                ->current_user_can_requeue(), $statuscode);
        }
    }

    public function test_recreate_does_not_requeue_non_errored_submission(): void {
        global $DB;

        $sink = $this->redirectEvents();
        foreach (['success', 'deleted'] as $i => $statuscode) {
            $id = $this->create_text_submission($statuscode, 1000 + $i);

            $this->assertFalse((new \turnitin_submission($id))->recreate_submission_event());
            $this->assertEquals($statuscode, $DB->get_field('plagiarism_turnitin_files', 'statuscode', ['id' => $id]));
        }
        $this->assertCount(0, $sink->get_events());
        $sink->close();
    }

    public function test_tutor_requeue_of_errored_text_submission_preserves_externalid(): void {
        global $DB;

        $this->setUser($this->setup['teacher']);
        $id = $this->create_text_submission('error');
        $submission = new \turnitin_submission($id);

        $sink = $this->redirectEvents();
        $this->assertTrue($submission->current_user_can_requeue());
        $this->assertTrue($submission->recreate_submission_event());
        $events = $sink->get_events();
        $sink->close();

        $this->assertCount(1, $events);
        $this->assertEquals($this->setup['student']->id, $events[0]->userid);

        // The externalid is kept so the cron deletes and recreates the paper when plagiarism_report_gen = 0.
        $record = $DB->get_record('plagiarism_turnitin_files', ['id' => $id]);
        $this->assertEquals('queued', $record->statuscode);
        $this->assertEquals(123456789, $record->externalid);
    }

    public function test_recreate_submission_events_requires_siteadmin(): void {
        global $DB;

        $id = $this->create_text_submission('error', 3001);

        // Even a non-siteadmin user granted moodle/site:config must be rejected.
        $delegatedadmin = $this->getDataGenerator()->create_user();
        $roleid = create_role('Delegated config', 'delegatedconfig', '');
        assign_capability('moodle/site:config', CAP_ALLOW, $roleid, \context_system::instance()->id, true);
        role_assign($roleid, $delegatedadmin->id, \context_system::instance()->id);
        accesslib_clear_all_caches_for_unit_testing();

        foreach ([$this->setup['student'], $this->setup['teacher'], $delegatedadmin] as $user) {
            $this->setUser($user);
            try {
                \turnitin_submission::recreate_submission_events([$id]);
                $this->fail('Expected moodle_exception for non-siteadmin user.');
            } catch (\moodle_exception $e) {
                $this->assertEquals('accessdenied', $e->errorcode);
            }
        }

        $this->assertEquals('error', $DB->get_field('plagiarism_turnitin_files', 'statuscode', ['id' => $id]));
    }

    public function test_recreate_submission_events_processes_first_batch_and_reports_remaining(): void {
        global $DB;

        $this->setAdminUser();
        $limit = PLAGIARISM_TURNITIN_RESUBMIT_EVENTS_LIMIT;
        $this->assertSame(100, $limit);
        $ids = [];
        for ($i = 0; $i < $limit + 5; $i++) {
            $ids[] = $this->create_text_submission('error', 4000 + $i);
        }

        $sink = $this->redirectEvents();
        $result = \turnitin_submission::recreate_submission_events($ids);
        $this->assertCount(100, $this->filter_events($sink->get_events(), self::REQUEUE_EVENT, false));
        $this->assertCount(100, $this->filter_events($sink->get_events(), self::REQUEUE_EVENT));
        $sink->close();

        $this->assertSame(['success' => true, 'errors' => [], 'requeued' => $limit, 'remaining' => 5], $result);
        foreach (array_slice($ids, 0, $limit) as $id) {
            $this->assertEquals('queued', $DB->get_field('plagiarism_turnitin_files', 'statuscode', ['id' => $id]));
        }
        $remainingids = array_slice($ids, $limit);
        foreach ($remainingids as $id) {
            $this->assertEquals('error', $DB->get_field('plagiarism_turnitin_files', 'statuscode', ['id' => $id]));
        }

        // Resubmitting again picks up the rest.
        $sink = $this->redirectEvents();
        $result = \turnitin_submission::recreate_submission_events($remainingids);
        $this->assertCount(5, $this->filter_events($sink->get_events(), self::REQUEUE_EVENT, false));
        $this->assertCount(5, $this->filter_events($sink->get_events(), self::REQUEUE_EVENT));
        $sink->close();
        $this->assertSame(['success' => true, 'errors' => [], 'requeued' => 5, 'remaining' => 0], $result);
        foreach ($remainingids as $id) {
            $this->assertEquals('queued', $DB->get_field('plagiarism_turnitin_files', 'statuscode', ['id' => $id]));
        }
    }

    public function test_resubmit_limit_counts_unique_attempts_including_failures(): void {
        global $DB;

        $this->setAdminUser();
        $ids = [];
        for ($i = 0; $i < PLAGIARISM_TURNITIN_RESUBMIT_EVENTS_LIMIT; $i++) {
            $ids[] = $this->create_text_submission('deleted', 6000 + $i);
        }
        $remainingid = $this->create_text_submission('error', 7000);
        $requestedids = array_merge([$ids[0]], $ids, [$remainingid]);

        $sink = $this->redirectEvents();
        $result = \turnitin_submission::recreate_submission_events($requestedids);
        $this->assertCount(0, $sink->get_events());
        $sink->close();

        $this->assertSame([
            'success' => false,
            'errors' => $ids,
            'requeued' => 0,
            'remaining' => 1,
        ], $result);
        $this->assertEquals('error', $DB->get_field('plagiarism_turnitin_files', 'statuscode', ['id' => $remainingid]));

        $sink = $this->redirectEvents();
        $result = \turnitin_submission::recreate_submission_events([$remainingid]);
        $this->assertCount(1, $this->filter_events($sink->get_events(), self::REQUEUE_EVENT, false));
        $this->assertCount(1, $this->filter_events($sink->get_events(), self::REQUEUE_EVENT));
        $sink->close();
        $this->assertSame(['success' => true, 'errors' => [], 'requeued' => 1, 'remaining' => 0], $result);
        $this->assertEquals('queued', $DB->get_field('plagiarism_turnitin_files', 'statuscode', ['id' => $remainingid]));
    }

    public function test_delete_error_submission_requires_sesskey(): void {
        global $DB;

        $this->setAdminUser();
        $id = $this->create_text_submission('error');

        foreach ([null, 'invalid'] as $sesskey) {
            $_POST = is_null($sesskey) ? [] : ['sesskey' => $sesskey];
            try {
                \turnitin_submission::delete_error_submission($id);
                $this->fail('Expected moodle_exception for missing or invalid sesskey.');
            } catch (\moodle_exception $e) {
                $this->assertEquals(is_null($sesskey) ? 'missingparam' : 'invalidsesskey', $e->errorcode);
            }
            $this->assertEquals('error', $DB->get_field('plagiarism_turnitin_files', 'statuscode', ['id' => $id]));
        }
    }

    public function test_delete_error_submission_marks_errored_submission_deleted(): void {
        global $DB;

        $this->setAdminUser();
        $id = $this->create_text_submission('error');
        $_POST['sesskey'] = sesskey();

        $this->assertTrue(\turnitin_submission::delete_error_submission($id));
        $this->assertEquals('deleted', $DB->get_field('plagiarism_turnitin_files', 'statuscode', ['id' => $id]));
    }

    public function test_delete_error_submission_ignores_non_errored_submissions(): void {
        global $DB;

        $this->setAdminUser();
        $_POST['sesskey'] = sesskey();

        foreach (['success', 'queued', 'pending'] as $i => $statuscode) {
            $id = $this->create_text_submission($statuscode, 8000 + $i);
            $this->assertFalse(\turnitin_submission::delete_error_submission($id), $statuscode);
            $this->assertEquals($statuscode, $DB->get_field('plagiarism_turnitin_files', 'statuscode', ['id' => $id]));
        }

        $this->assertFalse(\turnitin_submission::delete_error_submission(0));
        $this->assertFalse(\turnitin_submission::delete_error_submission(999999));
    }

    public function test_recreate_submission_events_requeues_only_errored_and_deduplicates(): void {
        global $DB;

        $this->setAdminUser();
        $erroredid = $this->create_text_submission('error', 5001);
        $successid = $this->create_text_submission('success', 5002);
        $deletedid = $this->create_text_submission('deleted', 5003);

        $result = \turnitin_submission::recreate_submission_events([$erroredid, $erroredid]);
        $this->assertSame(['success' => true, 'errors' => [], 'requeued' => 1, 'remaining' => 0], $result);
        $this->assertEquals('queued', $DB->get_field('plagiarism_turnitin_files', 'statuscode', ['id' => $erroredid]));

        $erroredid2 = $this->create_text_submission('error', 5004);
        $mixedresult = \turnitin_submission::recreate_submission_events([$erroredid2, $successid, $deletedid]);
        $this->assertSame(['success' => false, 'errors' => [$successid, $deletedid], 'requeued' => 1, 'remaining' => 0],
            $mixedresult);
        $this->assertEquals('queued', $DB->get_field('plagiarism_turnitin_files', 'statuscode', ['id' => $erroredid2]));
        $this->assertEquals('success', $DB->get_field('plagiarism_turnitin_files', 'statuscode', ['id' => $successid]));
        $this->assertEquals('deleted', $DB->get_field('plagiarism_turnitin_files', 'statuscode', ['id' => $deletedid]));
    }

    public function test_delete_error_submission_triggers_event(): void {
        $this->setAdminUser();
        $id = $this->create_text_submission('error');
        $_POST['sesskey'] = sesskey();

        $sink = $this->redirectEvents();
        $this->assertTrue(\turnitin_submission::delete_error_submission($id));
        $events = $sink->get_events();
        $sink->close();

        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(\plagiarism_turnitin\event\error_submission_deleted::class, $event);
        $this->assertEquals($id, $event->objectid);
        $this->assertEquals(get_admin()->id, $event->userid);
        $this->assertEquals($this->setup['student']->id, $event->relateduserid);
        $this->assertEquals(\context_module::instance($this->cm->id), $event->get_context());
        $this->assertEquals($this->cm->id, $event->other['cm']);
        $this->assertEquals('error', $event->other['oldstatuscode']);
        $this->assertEquals('d', $event->crud);
    }

    public function test_delete_error_submission_without_change_triggers_no_event(): void {
        $this->setAdminUser();
        $_POST['sesskey'] = sesskey();
        $id = $this->create_text_submission('success');

        $sink = $this->redirectEvents();
        $this->assertFalse(\turnitin_submission::delete_error_submission($id));
        $this->assertFalse(\turnitin_submission::delete_error_submission(999999));
        $this->assertCount(0, $sink->get_events());
        $sink->close();
    }

    public function test_bulk_resubmit_triggers_requeued_event_per_success(): void {
        $this->setAdminUser();
        $erroredid = $this->create_text_submission('error', 9001);
        $erroredid2 = $this->create_text_submission('error', 9002);
        $successid = $this->create_text_submission('success', 9003);

        $sink = $this->redirectEvents();
        \turnitin_submission::recreate_submission_events([$erroredid, $successid, $erroredid2]);
        $events = $this->filter_events($sink->get_events(), self::REQUEUE_EVENT);
        $sink->close();

        $this->assertCount(2, $events);
        $this->assertEquals([$erroredid, $erroredid2], array_map(fn($e) => $e->objectid, $events));
        foreach ($events as $event) {
            $this->assertTrue($event->other['bulk']);
            $this->assertEquals($this->cm->id, $event->other['cm']);
            $this->assertEquals($this->setup['student']->id, $event->relateduserid);
            $this->assertEquals(\context_module::instance($this->cm->id), $event->get_context());
        }
    }

    public function test_log_requeued_single(): void {
        $this->setUser($this->setup['teacher']);
        $id = $this->create_text_submission('error');
        $submission = new \turnitin_submission($id);

        $sink = $this->redirectEvents();
        $submission->log_requeued(false);
        $events = $sink->get_events();
        $sink->close();

        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertInstanceOf(self::REQUEUE_EVENT, $event);
        $this->assertFalse($event->other['bulk']);
        $this->assertEquals(\core\event\base::LEVEL_TEACHING, $event->edulevel);
        $this->assertEquals($this->setup['teacher']->id, $event->userid);
        $this->assertEquals($this->setup['course']->id, $event->courseid);
    }

    public function test_requeued_event_validates_required_data(): void {
        $this->expectException(\coding_exception::class);
        \plagiarism_turnitin\event\submission_requeued::create([
            'objectid' => 1,
            'context' => \context_module::instance($this->cm->id),
            'relateduserid' => $this->setup['student']->id,
            'other' => ['cm' => $this->cm->id],
        ]);
    }

    public function test_error_submission_deleted_event_validates_required_data(): void {
        $this->expectException(\coding_exception::class);
        \plagiarism_turnitin\event\error_submission_deleted::create([
            'objectid' => 1,
            'context' => \context_system::instance(),
            'other' => ['cm' => $this->cm->id, 'oldstatuscode' => 'error'],
        ]);
    }
}
