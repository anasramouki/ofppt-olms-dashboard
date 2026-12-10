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
 * Real-time System Health, Performance & Security Monitor for Admin Dashboard.
 *
 * Compatible with Ubuntu 22.04.5 LTS / PHP 8.1 / Moodle 4.1.22.
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_ofpptdashboard;

defined('MOODLE_INTERNAL') || die();

/**
 * Class system_monitor
 */
class system_monitor {

    /**
     * Returns real-time server health metrics, DB response time, and intrusion/security alerts.
     *
     * @return array
     */
    public static function get_health_snapshot(): array {
        global $DB;

        // 1. Database response latency (ms).
        $t0 = microtime(true);
        $DB->get_field_sql('SELECT 1');
        $dblatencyms = round((microtime(true) - $t0) * 1000, 2);

        // 2. Server load average (Linux / Ubuntu 22.04).
        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : [0.0, 0.0, 0.0];
        $load1m = round((float)($load[0] ?? 0.0), 2);

        // 3. PHP memory usage (MB).
        $memmb = round(memory_get_usage(true) / (1024 * 1024), 2);
        $memlimit = ini_get('memory_limit') ?: '256M';

        // 4. Online users in last 15 minutes.
        $since15m = time() - 900;
        $onlineusers = (int)$DB->count_records_select('user', 'lastaccess >= :since AND deleted = 0', ['since' => $since15m]);

        // 5. Security: failed login attempts in last 24h (intrusion detection indicator).
        $since24h = time() - DAYSECS;
        $failedlogins = (int)$DB->count_records_select(
            'logstore_standard_log',
            "eventname = :ev AND timecreated >= :since",
            ['ev' => '\core\event\user_login_failed', 'since' => $since24h]
        );

        // 6. Last eNote sync & cron run.
        $lastenotesync = (int)get_config('local_ofpptdashboard', 'enote_last_sync');
        $lastlogproc   = (int)get_config('local_ofpptdashboard', 'last_log_processed_time');

        return [
            'load_1m'         => $load1m,
            'memory_mb'       => $memmb,
            'memory_limit'    => $memlimit,
            'db_latency_ms'   => $dblatencyms,
            'online_users'    => $onlineusers,
            'failed_logins24' => $failedlogins,
            'security_status' => $failedlogins >= 25 ? 'alerte' : ($failedlogins >= 10 ? 'vigilance' : 'normal'),
            'last_enote_sync' => $lastenotesync > 0 ? userdate($lastenotesync, '%d/%m/%Y %H:%M') : '-',
            'last_cron_sync'  => $lastlogproc > 0 ? userdate($lastlogproc, '%d/%m/%Y %H:%M') : '-',
            'php_version'     => PHP_VERSION,
        ];
    }

    /**
     * Fetches the most recent system and user activity events from logstore_standard_log.
     *
     * @param int $limit
     * @return array
     */
    public static function get_recent_activity_logs(int $limit = 25): array {
        global $DB;

        $sql = "SELECT l.id, l.eventname, l.action, l.target, l.ip, l.timecreated,
                       u.username, u.firstname, u.lastname
                  FROM {logstore_standard_log} l
             LEFT JOIN {user} u ON u.id = l.userid
              ORDER BY l.timecreated DESC";
        $records = $DB->get_records_sql($sql, [], 0, $limit);

        $logs = [];
        foreach ($records as $r) {
            $isalert = ($r->eventname === '\core\event\user_login_failed');
            $logs[] = [
                'time'     => userdate((int)$r->timecreated, '%d/%m/%Y %H:%M:%S'),
                'user'     => $r->username ? fullname($r) . ' (' . s($r->username) . ')' : 'Système / Invité',
                'event'    => s($r->eventname),
                'action'   => s($r->action . ' / ' . $r->target),
                'ip'       => s($r->ip ?? '-'),
                'is_alert' => $isalert,
            ];
        }
        return $logs;
    }
}
