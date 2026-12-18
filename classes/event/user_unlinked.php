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
 * Event triggered when a Moodle user is unlinked from their Turnitin account.
 *
 * @property-read array $other {
 *      - int oldturnitinuid: the Turnitin user id before unlinking.
 *      - bool mappingdeleted: whether the mapping row was deleted rather than reset.
 * }
 *
 * @package   plagiarism_turnitin
 * @copyright 2026 Turnitin
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class user_unlinked extends \core\event\base {
    /**
     * Init method.
     *
     * @return void
     */
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'plagiarism_turnitin_users';
    }

    /**
     * Return localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventuserunlinked', 'plagiarism_turnitin');
    }

    /**
     * Returns description of what happened.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '$this->userid' unlinked the user with id '$this->relateduserid' from Turnitin " .
            "(Turnitin user mapping id '$this->objectid').";
    }

    /**
     * Get URL related to the action.
     *
     * @return \moodle_url
     */
    public function get_url() {
        return new \moodle_url('/plagiarism/turnitin/settings.php', ['do' => 'unlinkusers']);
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
        if (!isset($this->other['oldturnitinuid'])) {
            throw new \coding_exception('The \'oldturnitinuid\' value must be set in other.');
        }
        if (!isset($this->other['mappingdeleted'])) {
            throw new \coding_exception('The \'mappingdeleted\' value must be set in other.');
        }
    }

    /**
     * Object id mapping for backup/restore.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'plagiarism_turnitin_users', 'restore' => self::NOT_MAPPED];
    }

    /**
     * Other data mapping for backup/restore.
     *
     * @return bool
     */
    public static function get_other_mapping() {
        return false;
    }
}
