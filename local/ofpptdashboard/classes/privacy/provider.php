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
 * Privacy API provider for local_ofpptdashboard (CNDP Loi 09-08 / Moodle Privacy API).
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_ofpptdashboard\privacy;

defined('MOODLE_INTERNAL') || die();

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Class provider
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\core_userlist_provider {

    /**
     * Describes personal data stored by local_ofpptdashboard.
     *
     * @param collection $collection
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_ofppt_sessions', [
            'userid'           => 'privacy:metadata:sessions:userid',
            'courseid'         => 'privacy:metadata:sessions:courseid',
            'session_start'    => 'privacy:metadata:sessions:session_start',
            'session_end'      => 'privacy:metadata:sessions:session_end',
            'duration_seconds' => 'privacy:metadata:sessions:duration_seconds',
        ], 'privacy:metadata:sessions');

        $collection->add_database_table('local_ofppt_tickets', [
            'userid'      => 'privacy:metadata:tickets:userid',
            'role_type'   => 'privacy:metadata:tickets:role_type',
            'category'    => 'privacy:metadata:tickets:category',
            'description' => 'privacy:metadata:tickets:description',
            'status'      => 'privacy:metadata:tickets:status',
        ], 'privacy:metadata:tickets');

        $collection->add_database_table('local_ofppt_enote_grades', [
            'userid'          => 'privacy:metadata:enote:userid',
            'enote_matricule' => 'privacy:metadata:enote:matricule',
            'note_cc'         => 'privacy:metadata:enote:note_cc',
            'note_efm'        => 'privacy:metadata:enote:note_efm',
            'note_finale'     => 'privacy:metadata:enote:note_finale',
        ], 'privacy:metadata:enote');

        return $collection;
    }

    /**
     * Returns contexts containing user data.
     *
     * @param int $userid
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        global $DB;
        $contextlist = new contextlist();
        if ($DB->record_exists('local_ofppt_sessions', ['userid' => $userid])
            || $DB->record_exists('local_ofppt_tickets', ['userid' => $userid])
            || $DB->record_exists('local_ofppt_enote_grades', ['userid' => $userid])) {
            $contextlist->add_system_context();
        }
        return $contextlist;
    }

    /**
     * Populates users within a context.
     *
     * @param userlist $userlist
     */
    public static function get_users_in_context(userlist $userlist): void {
        if (!$userlist->get_context() instanceof \context_system) {
            return;
        }
        $userlist->add_from_sql('userid', 'SELECT DISTINCT userid FROM {local_ofppt_sessions}', []);
        $userlist->add_from_sql('userid', 'SELECT DISTINCT userid FROM {local_ofppt_tickets}', []);
        $userlist->add_from_sql('userid', 'SELECT DISTINCT userid FROM {local_ofppt_enote_grades}', []);
    }

    /**
     * Exports personal data for the approved user contexts.
     *
     * @param approved_contextlist $contextlist
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        $userid = (int)$contextlist->get_user()->id;
        $sysctx = \context_system::instance();

        $sessions = array_values($DB->get_records('local_ofppt_sessions', ['userid' => $userid]));
        if (!empty($sessions)) {
            writer::with_context($sysctx)->export_data(['local_ofpptdashboard', 'sessions'], (object)['sessions' => $sessions]);
        }
        $tickets = array_values($DB->get_records('local_ofppt_tickets', ['userid' => $userid]));
        if (!empty($tickets)) {
            writer::with_context($sysctx)->export_data(['local_ofpptdashboard', 'tickets'], (object)['tickets' => $tickets]);
        }
        $grades = array_values($DB->get_records('local_ofppt_enote_grades', ['userid' => $userid]));
        if (!empty($grades)) {
            writer::with_context($sysctx)->export_data(['local_ofpptdashboard', 'enote_grades'], (object)['grades' => $grades]);
        }
    }

    /**
     * Deletes all personal data in a context.
     *
     * @param \context $context
     */
    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;
        if (!$context instanceof \context_system) {
            return;
        }
        $DB->delete_records('local_ofppt_sessions');
        $DB->delete_records('local_ofppt_tickets');
        $DB->delete_records('local_ofppt_enote_grades');
    }

    /**
     * Deletes personal data for a single user.
     *
     * @param approved_contextlist $contextlist
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;
        $userid = (int)$contextlist->get_user()->id;
        $DB->delete_records('local_ofppt_sessions', ['userid' => $userid]);
        $DB->delete_records('local_ofppt_tickets', ['userid' => $userid]);
        $DB->delete_records('local_ofppt_enote_grades', ['userid' => $userid]);
    }

    /**
     * Deletes personal data for multiple users.
     *
     * @param approved_userlist $userlist
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;
        $userids = $userlist->get_userids();
        if (empty($userids)) {
            return;
        }
        list($insql, $inparams) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'privu');
        $DB->delete_records_select('local_ofppt_sessions', "userid $insql", $inparams);
        $DB->delete_records_select('local_ofppt_tickets', "userid $insql", $inparams);
        $DB->delete_records_select('local_ofppt_enote_grades', "userid $insql", $inparams);
    }
}
