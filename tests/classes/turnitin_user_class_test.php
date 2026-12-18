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
 * Unit tests for (some of) plagiarism/turnitin/classes/modules/turnitin_user.class.php.
 *
 * @package    plagiarism_turnitin
 * @copyright  2018 Turnitin
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace plagiarism_turnitin;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/plagiarism/turnitin/tests/generator/lib.php');
require_once($CFG->dirroot . '/plagiarism/turnitin/lib.php');
require_once($CFG->dirroot . '/plagiarism/turnitin/classes/turnitin_user.class.php');
require_once($CFG->dirroot . '/mod/assign/externallib.php');

/**
 * Tests for Turnitin user class
 *
 * @package turnitin
 */
final class turnitin_user_class_test extends plagiarism_turnitin_test_lib {

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject|(turnitin_comms&\PHPUnit\Framework\MockObject\MockObject)
     */
    public $faketiicomms;

    /**
     * Set Overwrite mtrace to avoid output during the tests.
     */
    public function setUp(): void {
        parent::setUp();

        // Stub a fake tii comms.
        $this->faketiicomms = $this->getMockBuilder(turnitin_comms::class)
            ->disableOriginalConstructor()
            ->getMock();
    }

    /**
     * Test that we can get a Moodle use.
     *
     * @covers \turnitin_user::get_moodle_user
     * @return void
     */
    public function test_get_moodle_user(): void {
        $this->resetAfterTest();

        $student = $this->getDataGenerator()->create_user();

        $turnitinuser = new \turnitin_user(0, null, null, null, null);
        $response = $turnitinuser->get_moodle_user($student->id);

        // Check that we have an object back with user details. No need to check all params.
        $this->assertEquals($student->id, $response->id);
        $this->assertEquals('username1', $response->username);
    }

    /**
     * Test that we can get a pseudo domain.
     *
     * @covers \turnitin_user::get_pseudo_domain
     * @return void
     */
    public function test_get_pseudo_domain(): void {
        $this->resetAfterTest();

        $response = \turnitin_user::get_pseudo_domain();
        $this->assertEquals(PLAGIARISM_TURNITIN_DEFAULT_PSEUDO_DOMAIN, $response);
    }

    /**
     * Test that we can get a pseudo first name.
     *
     * @covers \turnitin_user::get_pseudo_firstname
     * @return void
     */
    public function test_get_pseudo_firstname(): void {
        $this->resetAfterTest();

        $turnitinuser = new \turnitin_user(0, null, null, null, null);
        $response = $turnitinuser->get_pseudo_firstname();
        $this->assertEquals(PLAGIARISM_TURNITIN_DEFAULT_PSEUDO_FIRSTNAME, $response);
    }

    /**
     * Test that we can get a pseudo last name.
     *
     * @covers \turnitin_user::get_pseudo_lastname
     * @return void
     * @throws dml_exception
     */
    public function test_get_pseudo_lastname(): void {
        global $DB;
        $this->resetAfterTest();

        $student = $this->getDataGenerator()->create_user();
        $DB->insert_record('user_info_data', ['userid' => $student->id, 'fieldid' => 1, 'data' => 'Student', 'dataformat' => 0]);

        set_config('plagiarism_turnitin_pseudolastname', 1, 'plagiarism_turnitin');
        set_config('plagiarism_turnitin_lastnamegen', 1, 'plagiarism_turnitin');

        $turnitinuser = new \turnitin_user($student->id, null, null, null, null);
        $response = $turnitinuser->get_pseudo_lastname();
        $this->assertEquals(PLAGIARISM_TURNITIN_DEFAULT_PSEUDO_FIRSTNAME, $response);
    }

    /**
     * Test that we can get unlink a user from Turnitin.
     *
     * @covers \turnitin_user::unlink_user
     * @return void
     * @throws dml_exception
     */
    public function test_unlink_user(): void {
        global $DB;

        $this->resetAfterTest();

        $roles = ["Learner"];
        $testuser = $this->make_test_users(1, $roles, 1);

        // Check that we have a user.
        $count = $DB->count_records('plagiarism_turnitin_users');
        $this->assertEquals(1, $count);

        // Unlink the user.
        $turnitinuser = new \turnitin_user(0, null, null, null, null);
        $turnitinuser->unlink_user($testuser["joins"][0]);

        // We should have a Turnitin user ID of 0.
        $user = $DB->get_record('plagiarism_turnitin_users', ['id' => $testuser["joins"][0]]);
        $this->assertEquals(0, $user->turnitin_uid);
    }

    /**
     * Unlinking users must be rejected without a valid sesskey.
     *
     * @covers \turnitin_user::process_unlink_relink_users
     * @return void
     */
    public function test_process_unlink_relink_users_requires_sesskey(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $testuser = $this->make_test_users(1, ["Learner"]);
        $tiiid = $testuser["joins"][0];
        $_SERVER['REQUEST_METHOD'] = 'POST';

        foreach ([null, 'invalid'] as $sesskey) {
            $_POST = is_null($sesskey) ? [] : ['sesskey' => $sesskey];
            try {
                \turnitin_user::process_unlink_relink_users([$tiiid], false);
                $this->fail('Expected moodle_exception for missing or invalid sesskey.');
            } catch (\moodle_exception $e) {
                $this->assertEquals(is_null($sesskey) ? 'missingparam' : 'invalidsesskey', $e->errorcode);
            }
            $this->assertEquals(1, $DB->get_field('plagiarism_turnitin_users', 'turnitin_uid', ['id' => $tiiid]));
        }
    }

    /**
     * Unlinking users must be rejected for non-POST requests.
     *
     * @covers \turnitin_user::process_unlink_relink_users
     * @return void
     */
    public function test_process_unlink_relink_users_requires_post(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $testuser = $this->make_test_users(1, ["Learner"]);
        $tiiid = $testuser["joins"][0];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET['sesskey'] = sesskey();

        try {
            \turnitin_user::process_unlink_relink_users([$tiiid], false);
            $this->fail('Expected moodle_exception for GET request.');
        } catch (\moodle_exception $e) {
            $this->assertEquals('invalidrequest', $e->errorcode);
        }
        $this->assertEquals(1, $DB->get_field('plagiarism_turnitin_users', 'turnitin_uid', ['id' => $tiiid]));
    }

    /**
     * A valid POST unlinks existing users, removes orphaned mappings and ignores unknown ids.
     *
     * @covers \turnitin_user::process_unlink_relink_users
     * @return void
     */
    public function test_process_unlink_relink_users_unlinks_users(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $testuser = $this->make_test_users(2, ["Learner", "Learner"]);
        $orphanid = $DB->insert_record('plagiarism_turnitin_users', (object)[
            'userid' => 999999,
            'turnitin_uid' => 3,
            'user_agreement_accepted' => 1,
        ]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['sesskey'] = sesskey();

        \turnitin_user::process_unlink_relink_users([$testuser["joins"][0], $orphanid, 999999], false);

        $this->assertEquals(0, $DB->get_field('plagiarism_turnitin_users', 'turnitin_uid', ['id' => $testuser["joins"][0]]));
        $this->assertEquals(2, $DB->get_field('plagiarism_turnitin_users', 'turnitin_uid', ['id' => $testuser["joins"][1]]));
        $this->assertFalse($DB->record_exists('plagiarism_turnitin_users', ['id' => $orphanid]));
    }

    /**
     * Unlinking triggers one user_unlinked event per mapping, recording whether the mapping was deleted.
     *
     * @covers \turnitin_user::process_unlink_relink_users
     * @return void
     */
    public function test_process_unlink_relink_users_triggers_events(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $testuser = $this->make_test_users(2, ["Learner", "Learner"]);
        $linkedid = $testuser["joins"][0];
        $linked = $DB->get_record('plagiarism_turnitin_users', ['id' => $linkedid]);

        $softdeletedid = $testuser["joins"][1];
        $softdeleted = $DB->get_record('plagiarism_turnitin_users', ['id' => $softdeletedid]);
        $DB->set_field('user', 'deleted', 1, ['id' => $softdeleted->userid]);

        $orphanid = $DB->insert_record('plagiarism_turnitin_users', (object)[
            'userid' => 999999,
            'turnitin_uid' => 3,
            'user_agreement_accepted' => 1,
        ]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['sesskey'] = sesskey();

        $sink = $this->redirectEvents();
        \turnitin_user::process_unlink_relink_users([$linkedid, $softdeletedid, $orphanid, 888888], false);
        $events = $sink->get_events();
        $sink->close();

        $this->assertCount(3, $events);
        $expected = [
            [$linkedid, $linked->userid, 1, false],
            [$softdeletedid, $softdeleted->userid, 2, true],
            [$orphanid, 999999, 3, true],
        ];
        foreach ($expected as $i => [$objectid, $relateduserid, $olduid, $deleted]) {
            $event = $events[$i];
            $this->assertInstanceOf(\plagiarism_turnitin\event\user_unlinked::class, $event);
            $this->assertEquals($objectid, $event->objectid);
            $this->assertEquals($relateduserid, $event->relateduserid);
            $this->assertEquals(get_admin()->id, $event->userid);
            $this->assertEquals(\context_system::instance(), $event->get_context());
            $this->assertEquals($olduid, $event->other['oldturnitinuid']);
            $this->assertSame($deleted, $event->other['mappingdeleted']);
        }
        $this->assertFalse($DB->record_exists('plagiarism_turnitin_users', ['id' => $softdeletedid]));
    }

    /**
     * Unlinking a mapping that is already unlinked is a no-op and does not trigger a user_unlinked event.
     *
     * @covers \turnitin_user::process_unlink_relink_users
     * @return void
     */
    public function test_process_unlink_relink_users_skips_event_for_already_unlinked(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $testuser = $this->make_test_users(1, ["Learner"]);
        $mappingid = $testuser["joins"][0];
        $DB->set_field('plagiarism_turnitin_users', 'turnitin_uid', 0, ['id' => $mappingid]);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['sesskey'] = sesskey();

        $sink = $this->redirectEvents();
        \turnitin_user::process_unlink_relink_users([$mappingid], false);
        $events = $sink->get_events();
        $sink->close();

        $this->assertCount(0, $events);
        $this->assertTrue($DB->record_exists('plagiarism_turnitin_users', ['id' => $mappingid]));
    }

    /**
     * The user_unlinked event requires the affected user.
     *
     * @covers \plagiarism_turnitin\event\user_unlinked
     * @return void
     */
    public function test_user_unlinked_event_validates_required_data(): void {
        $this->resetAfterTest();
        $this->expectException(\coding_exception::class);
        \plagiarism_turnitin\event\user_unlinked::create([
            'objectid' => 1,
            'context' => \context_system::instance(),
            'other' => ['oldturnitinuid' => 1, 'mappingdeleted' => false],
        ]);
    }

    /**
     * The user_relinked event requires the new Turnitin uid.
     *
     * @covers \plagiarism_turnitin\event\user_relinked
     * @return void
     */
    public function test_user_relinked_event_validates_required_data(): void {
        $this->resetAfterTest();
        $this->expectException(\coding_exception::class);
        \plagiarism_turnitin\event\user_relinked::create([
            'objectid' => 1,
            'context' => \context_system::instance(),
            'relateduserid' => 2,
            'other' => [],
        ]);
    }

    /**
     * Relinking uses the role the mapping was created with, so an Instructor's real-identity account is found
     * again and Learners stay pseudonymised. Unknown or legacy values fall back to Learner.
     *
     * @covers \turnitin_user::get_relink_role
     * @return void
     */
    public function test_get_relink_role(): void {
        $this->assertSame('Instructor', \turnitin_user::get_relink_role((object)['turnitin_utp' => 2]));
        $this->assertSame('Instructor', \turnitin_user::get_relink_role((object)['turnitin_utp' => '2']));
        $this->assertSame('Learner', \turnitin_user::get_relink_role((object)['turnitin_utp' => 1]));
        $this->assertSame('Learner', \turnitin_user::get_relink_role((object)['turnitin_utp' => 0]));
        $this->assertSame('Learner', \turnitin_user::get_relink_role((object)['turnitin_utp' => null]));
        $this->assertSame('Learner', \turnitin_user::get_relink_role((object)[]));
    }

    /**
     * Unlinking keeps turnitin_utp, so the role is still known when the mapping is relinked.
     *
     * @covers \turnitin_user::process_unlink_relink_users
     * @return void
     */
    public function test_unlink_preserves_role_for_relink(): void {
        global $DB;
        $this->resetAfterTest();

        $student = $this->getDataGenerator()->create_user();
        $teacher = $this->getDataGenerator()->create_user();
        $studentmapping = $DB->insert_record('plagiarism_turnitin_users',
            ['userid' => $student->id, 'turnitin_uid' => 1001, 'turnitin_utp' => 1]);
        $teachermapping = $DB->insert_record('plagiarism_turnitin_users',
            ['userid' => $teacher->id, 'turnitin_uid' => 1002, 'turnitin_utp' => 2]);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST['sesskey'] = sesskey();
        \turnitin_user::process_unlink_relink_users([$studentmapping, $teachermapping], false);

        $studentrow = $DB->get_record('plagiarism_turnitin_users', ['id' => $studentmapping]);
        $teacherrow = $DB->get_record('plagiarism_turnitin_users', ['id' => $teachermapping]);
        $this->assertEquals(0, $studentrow->turnitin_uid);
        $this->assertEquals(0, $teacherrow->turnitin_uid);
        $this->assertSame('Learner', \turnitin_user::get_relink_role($studentrow));
        $this->assertSame('Instructor', \turnitin_user::get_relink_role($teacherrow));
    }
}
