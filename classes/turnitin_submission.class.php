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
 * Defines turnitin_submission class
 *
 * @package   plagiarism_turnitin
 * @copyright 2012 iParadigms LLC *
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class turnitin_submission {

    /**
     * @var int
     */
    private $id;
    /**
     * @var array|mixed
     */
    private $data;
    /**
     * @var false|mixed|stdClass
     */
    private $submissiondata;
    /**
     * @var false|stdClass
     */
    private $cm;

    /**
     * Class turnitin_submission constructor.
     *
     * @param int $id
     * @param stdClass $data
     * @throws coding_exception
     * @throws dml_exception
     */
    public function __construct($id, $data = []) {
        global $DB;

        $this->id = $id;
        $this->data = $data;
        $this->submissiondata = $DB->get_record('plagiarism_turnitin_files', ['id' => $id]);
        $this->cm = empty($this->submissiondata) ? false : get_coursemodule_from_id('', $this->submissiondata->cm);
    }

    /**
     * Whether this submission is in a state that may be requeued for the cron.
     *
     * Only errored submissions are eligible, matching the only places resubmission is offered in the UI.
     * Requeuing any other row is destructive: the cron may delete the existing Turnitin paper (and its
     * GradeMark feedback) before recreating it, and rows an administrator marked 'deleted' would be revived.
     *
     * @return bool
     */
    public function can_be_requeued() {
        return !empty($this->submissiondata) && !empty($this->cm)
            && $this->submissiondata->statuscode === 'error';
    }

    /**
     * Whether the current user may requeue this submission from the activity.
     *
     * @return bool
     */
    public function current_user_can_requeue() {
        if (!$this->can_be_requeued()) {
            return false;
        }

        if (is_siteadmin()) {
            return true;
        }

        $moduleclass = "turnitin_".$this->cm->modname;
        $moduleobject = new $moduleclass;

        return $moduleobject->is_tutor(context_module::instance($this->cm->id));
    }

    /**
     * Mark an errored submission as deleted.
     *
     * Only rows currently in the 'error' state are changed, so completed originality reports
     * cannot be hidden from students through this action.
     *
     * @param int $id The plagiarism_turnitin_files id.
     * @return bool true if the submission was marked as deleted.
     * @throws moodle_exception If the sesskey is invalid.
     */
    public static function delete_error_submission(int $id): bool {
        global $DB;

        require_sesskey();

        $conditions = ['id' => $id, 'statuscode' => 'error'];
        $row = ($id > 0) ? $DB->get_record('plagiarism_turnitin_files', $conditions, 'id, cm, userid, statuscode') : false;
        if (!$row) {
            return false;
        }

        $deleted = $DB->set_field('plagiarism_turnitin_files', 'statuscode', 'deleted', [
            'id' => $id,
            'statuscode' => 'error',
        ]);

        if ($deleted) {
            $cm = get_coursemodule_from_id('', $row->cm);
            $context = $cm ? context_module::instance($cm->id) : context_system::instance();
            \plagiarism_turnitin\event\error_submission_deleted::create([
                'objectid' => $row->id,
                'context' => $context,
                'relateduserid' => $row->userid,
                'other' => ['cm' => $row->cm, 'oldstatuscode' => $row->statuscode],
            ])->trigger();
        }

        return $deleted;
    }

    /**
     * Record that this submission was requeued.
     *
     * @param bool $bulk Whether this was part of a bulk resubmission.
     * @return void
     */
    public function log_requeued(bool $bulk): void {
        \plagiarism_turnitin\event\submission_requeued::create([
            'objectid' => $this->id,
            'context' => context_module::instance($this->cm->id),
            'relateduserid' => $this->submissiondata->userid,
            'other' => ['cm' => $this->cm->id, 'bulk' => $bulk],
        ])->trigger();
    }

    /**
     * Requeue a batch of errored submissions for a site administrator.
     *
     * At most PLAGIARISM_TURNITIN_RESUBMIT_EVENTS_LIMIT unique ids are processed per call so a single request
     * cannot flood the cron or the Turnitin API. Any ids beyond the limit are left untouched and reported back
     * as 'remaining' so the administrator can resubmit them in a further request.
     *
     * @param array $submissionids
     * @return array success, errors (ids that could not be requeued), requeued (count) and remaining (count).
     * @throws moodle_exception
     */
    public static function recreate_submission_events(array $submissionids) {
        if (!is_siteadmin()) {
            throw new \moodle_exception('accessdenied', 'admin');
        }

        $submissionids = array_values(array_unique(array_map('intval', $submissionids)));
        $batch = array_slice($submissionids, 0, PLAGIARISM_TURNITIN_RESUBMIT_EVENTS_LIMIT);
        $remaining = count($submissionids) - count($batch);

        $errors = [];
        foreach ($batch as $submissionid) {
            $tiisubmission = new self($submissionid);
            if ($tiisubmission->recreate_submission_event()) {
                $tiisubmission->log_requeued(true);
            } else {
                $errors[] = $submissionid;
            }
        }
        $requeued = count($batch) - count($errors);

        $logstring = "Bulk resubmission: ".$requeued." submission(s) requeued, ".count($errors)." failed";
        if ($remaining > 0) {
            $logstring .= ", ".$remaining." not processed (limit ".PLAGIARISM_TURNITIN_RESUBMIT_EVENTS_LIMIT." per request)";
        }
        plagiarism_turnitin_activitylog($logstring.".", "PP_RESUBMIT_EVENTS");

        return [
            'success' => empty($errors),
            'errors' => $errors,
            'requeued' => $requeued,
            'remaining' => $remaining,
        ];
    }

    /**
     * Get all relevant submission data to requeue submission for the cron to process.
     *
     * Callers are responsible for checking the current user is permitted to requeue this submission.
     *
     * @return bool false if the submission is not eligible to be requeued.
     */
    public function recreate_submission_event() {
        global $DB;

        if (!$this->can_be_requeued()) {
            return false;
        }

        // Create module object.
        $moduleclass = "turnitin_".$this->cm->modname;
        $moduleobject = new $moduleclass;

        // Some data depends on submission type.
        switch ($this->submissiondata->submissiontype) {
            case 'file':
                $file = $this->get_file_info();

                // Collate data and trigger new event for the cron to process.
                $params = [
                    'context' => context_module::instance($this->cm->id),
                    'courseid' => $this->cm->course,
                    'objectid' => $file->get_itemid(),
                    'userid' => $this->submissiondata->userid,
                    'other' => [
                        'content' => '',
                        'pathnamehashes' => [$this->submissiondata->identifier],
                    ],
                ];
                // Forum attachments need the discussion id to be set.
                if ($this->cm->modname == "forum") {
                    $discussionid = $moduleobject->get_discussionid($this->data['forumdata']);
                    $params['other']['discussionid'] = $discussionid;
                    $params['other']['triggeredfrom'] = 'turnitin_recreate_submission_event';
                }

                $event = $moduleobject->create_file_event($params);
                if ($this->cm->modname != "forum") {
                    $event->set_legacy_files([$this->submissiondata->identifier => $file]);
                }
                $event->trigger();

                break;

            case 'text_content':
                // Get the actual text content.
                $onlinetextdata = $moduleobject->get_onlinetext($this->submissiondata->userid, $this->cm);

                // Collate data and trigger new event for the cron to process.
                $params = [
                    'context' => context_module::instance($this->cm->id),
                    'courseid' => $this->cm->course,
                    'objectid' => $onlinetextdata->itemid,
                    'userid' => $this->submissiondata->userid,
                    'other' => [
                        'pathnamehashes' => [],
                        'content' => trim($onlinetextdata->onlinetext),
                        'format' => $onlinetextdata->onlineformat,
                    ],
                ];

                $event = $moduleobject->create_text_event($params, $this->cm);
                $event->trigger();

                break;

            case 'forum_post':
                $discussionid = $moduleobject->get_discussionid($this->data['forumdata']);
                $content = base64_decode($this->data['forumpost']);

                $forum = $DB->get_record("forum", ["id" => $this->cm->instance]);

                // Some forum types don't pass in certain values on main forum page.
                if ((empty($discussionid)) && ($forum->type == 'blog' || $forum->type == 'single')) {
                    $discussion = $DB->get_record_sql('SELECT FD.id
                                                                FROM {forum_posts} FP JOIN {forum_discussions} FD
                                                                ON FP.discussion = FD.id
                                                                WHERE FD.forum = ? AND FD.course = ?
                                                                AND FP.userid = ? AND FP.message = ? ',
                                                                [$forum->id, $forum->course,
                                                                    $this->submissiondata->userid, $content, ]
                                                                );
                    $discussionid = $discussion->id;
                }

                $submission = $DB->get_record_select('forum_posts',
                                                " userid = ? AND message = ? AND discussion = ? ",
                                                [$this->submissiondata->userid, $content, $discussionid]);

                // Collate data and trigger new event for the cron to process.
                $params = [
                    'context' => context_module::instance($this->cm->id),
                    'courseid' => $this->cm->course,
                    'objectid' => $submission->id,
                    'userid' => $this->submissiondata->userid,
                    'other' => [
                        'pathnamehashes' => [],
                        'content' => trim($content),
                        'discussionid' => $discussionid,
                        'triggeredfrom' => 'turnitin_recreate_submission_event',
                    ],
                ];
                $event = \mod_forum\event\assessable_uploaded::create($params);
                $event->trigger();

                break;
        }

        $submissiondata = new stdClass();
        $submissiondata->id = $this->id;
        $submissiondata->statuscode = 'queued';

        return $DB->update_record('plagiarism_turnitin_files', $submissiondata);
    }

    /**
     * Get the file information from Moodle. We really specifically only need the itemid.
     */
    public function get_file_info() {
        $fs = get_file_storage();

        if (!$file = $fs->get_file_by_hash($this->submissiondata->identifier)) {
            return false;
        }

        return $file;
    }
}
