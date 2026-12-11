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
 * eNote Connector Client for syncing official student grades from OFPPT eNote platform.
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_ofpptdashboard;

defined('MOODLE_INTERNAL') || die();

/**
 * Class enote_client
 */
class enote_client {

    /**
     * Synchronizes student grades from the configured eNote REST API into local_ofppt_enote_grades.
     *
     * Expects JSON array:
     * [{"username":"...", "matricule":"CEF...", "module_code":"M101", "note_cc":14.5, "note_efm":15.0, "note_finale":14.8, "session":"normale"}]
     *
     * @param int $since Optional Unix timestamp for incremental sync.
     * @return int Number of upserted grade records.
     */
    public static function sync_grades(int $since = 0): int {
        global $CFG, $DB;
        require_once($CFG->libdir . '/filelib.php');

        $endpoint = trim((string)get_config('local_ofpptdashboard', 'enote_api_url'));
        $token    = trim((string)get_config('local_ofpptdashboard', 'enote_api_token'));
        if ($endpoint === '' || !str_starts_with($endpoint, 'https://')) {
            return 0;
        }

        $curl = new \curl();
        $curl->setopt([
            'CURLOPT_CONNECTTIMEOUT' => 5,
            'CURLOPT_TIMEOUT'        => 15,
            'CURLOPT_SSL_VERIFYPEER' => true,
            'CURLOPT_SSL_VERIFYHOST' => 2,
        ]);
        $headers = ['Accept: application/json'];
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $curl->setHeader($headers);

        $url = $endpoint . ($since > 0 ? '?since=' . $since : '');
        $response = $curl->get($url);
        if ($curl->get_errno() !== 0 || empty($response)) {
            return 0;
        }

        $items = json_decode($response, true);
        if (!is_array($items)) {
            return 0;
        }

        $now = time();
        $synced = 0;

        foreach ($items as $item) {
            $username   = trim((string)($item['username'] ?? ''));
            $modulecode = trim((string)($item['module_code'] ?? ''));
            if ($username === '' || $modulecode === '') {
                continue;
            }

            $userid = (int)$DB->get_field('user', 'id', ['username' => $username, 'deleted' => 0]);
            $courseid = (int)$DB->get_field('course', 'id', ['shortname' => $modulecode]);
            if ($userid <= 0 || $courseid <= 0) {
                continue;
            }

            $record = (object)[
                'userid'          => $userid,
                'enote_matricule' => trim((string)($item['matricule'] ?? '')),
                'courseid'        => $courseid,
                'module_code'     => $modulecode,
                'note_cc'         => isset($item['note_cc']) ? (float)$item['note_cc'] : null,
                'note_efm'        => isset($item['note_efm']) ? (float)$item['note_efm'] : null,
                'note_finale'     => (float)($item['note_finale'] ?? 0.0),
                'session_exam'    => trim((string)($item['session'] ?? 'normale')),
                'timesynced'      => $now,
            ];

            $existing = $DB->get_record('local_ofppt_enote_grades', ['userid' => $userid, 'courseid' => $courseid], 'id');
            if ($existing) {
                $record->id = $existing->id;
                $DB->update_record('local_ofppt_enote_grades', $record);
            } else {
                $DB->insert_record('local_ofppt_enote_grades', $record);
            }
            $synced++;
        }

        set_config('enote_last_sync', $now, 'local_ofpptdashboard');
        return $synced;
    }
}
