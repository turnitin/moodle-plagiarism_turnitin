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

namespace plagiarism_turnitin\event;

/**
 * Event triggered when an errored Turnitin submission is requeued for sending.
 *
 * @property-read array $other {
 *      - int cm: the course module id of the submission.
 *      - bool bulk: whether this was part of a bulk resubmission.
 * }
 *
 * @package   plagiarism_turnitin
 * @copyright 2026 Turnitin
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class submission_requeued extends \core\event\base {
    /**
     * Init method.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        $this->data['objecttable'] = 'plagiarism_turnitin_files';
    }

    /**
     * Return localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventsubmissionrequeued', 'plagiarism_turnitin');
    }

    /**
     * Returns description of what happened.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '$this->userid' requeued the Turnitin file with id '$this->objectid' " .
            "belonging to the user with id '$this->relateduserid' in the course module with id '$this->contextinstanceid'.";
    }

    /**
     * Get URL related to the action.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/plagiarism/turnitin/settings.php', ['do' => 'errors']);
    }

    /**
     * Custom validation.
     *
     * @return void
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();

        if (!isset($this->objectid)) {
            throw new \coding_exception('The \'objectid\' must be set.');
        }
        if (!isset($this->relateduserid)) {
            throw new \coding_exception('The \'relateduserid\' must be set.');
        }
        if (!isset($this->other['cm'])) {
            throw new \coding_exception('The \'cm\' value must be set in other.');
        }
        if (!isset($this->other['bulk'])) {
            throw new \coding_exception('The \'bulk\' value must be set in other.');
        }
    }

    /**
     * Object id mapping for backup/restore.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'plagiarism_turnitin_files', 'restore' => self::NOT_MAPPED];
    }

    /**
     * Other data mapping for backup/restore.
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['cm' => ['db' => 'course_modules', 'restore' => 'course_module']];
    }
}
