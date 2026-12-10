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
 * Scheduled task: nightly aggregation of user sessions (30-min inactivity timeout)
 * from logstore_standard_log and pre-calculation of KPI caches & course metadata.
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_ofpptdashboard\task;

defined('MOODLE_INTERNAL') || die();

use local_ofpptdashboard\enote_client;
use local_ofpptdashboard\hierarchy_manager;
use local_ofpptdashboard\kpi_calculator;

/**
 * Class aggregate_kpis_task
 */
class aggregate_kpis_task extends \core\task\scheduled_task {

    /** Inactivity timeout threshold in seconds (30 minutes). */
    public const INACTIVITY_TIMEOUT = 1800;

    /** Minimum credit for a single-event session in seconds. */
    public const SINGLE_EVENT_DURATION = 60;

    /**
     * Returns the task name shown in Moodle scheduled tasks UI.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_aggregate_kpis', 'local_ofpptdashboard');
    }

    /**
     * Executes the nightly aggregation pipeline.
     *
     * @return void
     */
    public function execute(): void {
        mtrace('local_ofpptdashboard: Starting nightly session & KPI aggregation...');

        $sessionscount = $this->aggregate_sessions();
        mtrace("local_ofpptdashboard: Aggregated {$sessionscount} learning sessions.");

        $enotecount = enote_client::sync_grades((int)get_config('local_ofpptdashboard', 'enote_last_sync'));
        mtrace("local_ofpptdashboard: Synchronized {$enotecount} official grades from eNote.");

        $metacount = $this->sync_course_metadata();
        mtrace("local_ofpptdashboard: Synchronized metadata for {$metacount} courses.");

        $cachedcount = $this->warm_kpi_cache();
        mtrace("local_ofpptdashboard: Pre-calculated KPI cache for {$cachedcount} EFP entities.");

        $snapcount = $this->build_kpi_snapshots();
        mtrace("local_ofpptdashboard: Persisted {$snapcount} national KPI snapshots in local_ofppt_kpi_snapshots.");

        mtrace('local_ofpptdashboard: Nightly aggregation complete.');
    }

    /**
     * Computes user sessions per (userid, courseid) from logstore_standard_log
     * using a 30-minute (1800s) inactivity timeout and stores them in local_ofppt_sessions.
     *
     * @return int Number of sessions inserted.
     */
    private function aggregate_sessions(): int {
        global $DB;

        $lastprocessed = (int)get_config('local_ofpptdashboard', 'last_log_processed_time');
        if ($lastprocessed <= 0) {
            // Initial bootstrap: process the last 90 days.
            $lastprocessed = time() - (90 * DAYSECS);
        }
        $now = time();

        $sql = "SELECT id, userid, courseid, timecreated
                  FROM {logstore_standard_log}
                 WHERE timecreated > :since
                   AND timecreated <= :until
                   AND userid > 0
                   AND anonymous = 0
              ORDER BY userid ASC, courseid ASC, timecreated ASC";
        $params = [
            'since' => $lastprocessed,
            'until' => $now,
        ];

        $rs = $DB->get_recordset_sql($sql, $params);

        $batch = [];
        $inserted = 0;

        $curuser   = null;
        $curcourse = null;
        $sessstart = 0;
        $sessend   = 0;

        $flushsession = function() use (&$batch, &$inserted, &$curuser, &$curcourse, &$sessstart, &$sessend, $DB): void {
            if ($curuser === null || $sessstart <= 0) {
                return;
            }
            $duration = max(self::SINGLE_EVENT_DURATION, $sessend - $sessstart);
            $batch[] = (object)[
                'userid'           => $curuser,
                'courseid'         => $curcourse,
                'session_start'    => $sessstart,
                'session_end'      => $sessend,
                'duration_seconds' => $duration,
            ];
            if (count($batch) >= 500) {
                $DB->insert_records('local_ofppt_sessions', $batch);
                $inserted += count($batch);
                $batch = [];
            }
        };

        foreach ($rs as $log) {
            $uid = (int)$log->userid;
            $cid = (int)$log->courseid;
            $ts  = (int)$log->timecreated;

            if ($curuser === $uid && $curcourse === $cid && ($ts - $sessend) <= self::INACTIVITY_TIMEOUT) {
                $sessend = $ts;
            } else {
                $flushsession();
                $curuser   = $uid;
                $curcourse = $cid;
                $sessstart = $ts;
                $sessend   = $ts;
            }
        }
        $rs->close();

        $flushsession();
        if (!empty($batch)) {
            $DB->insert_records('local_ofppt_sessions', $batch);
            $inserted += count($batch);
        }

        set_config('last_log_processed_time', $now, 'local_ofpptdashboard');
        return $inserted;
    }

    /**
     * Ensures every non-site course has a local_ofppt_course_meta record
     * and updates automatic evaluation presence & last_content_update timestamps.
     *
     * @return int Number of synchronized courses.
     */
    private function sync_course_metadata(): int {
        global $DB;

        $sql = "SELECT c.id, c.timemodified,
                       (SELECT COUNT(cm.id)
                          FROM {course_modules} cm
                          JOIN {modules} m ON m.id = cm.module
                         WHERE cm.course = c.id
                           AND cm.deletioninprogress = 0
                           AND m.name IN ('quiz', 'assign')) AS evalcount
                  FROM {course} c
                 WHERE c.id <> :siteid";
        $courses = $DB->get_records_sql($sql, ['siteid' => SITEID]);
        $existing = $DB->get_records('local_ofppt_course_meta', null, '', 'courseid, id, has_programme, has_guide, has_evaluations, is_complete, last_content_update');

        $count = 0;
        foreach ($courses as $c) {
            $cid = (int)$c->id;
            $hasevals = ((int)$c->evalcount > 0) ? 1 : 0;

            if (isset($existing[$cid])) {
                $rec = $existing[$cid];
                $changed = false;
                if ((int)$rec->has_evaluations !== $hasevals) {
                    $rec->has_evaluations = $hasevals;
                    $changed = true;
                }
                if ((int)$c->timemodified > (int)$rec->last_content_update) {
                    $rec->last_content_update = (int)$c->timemodified;
                    $changed = true;
                }
                $newcomplete = ((int)$rec->has_programme === 1 && (int)$rec->has_guide === 1 && (int)$rec->has_evaluations === 1) ? 1 : 0;
                if ((int)$rec->is_complete !== $newcomplete) {
                    $rec->is_complete = $newcomplete;
                    $changed = true;
                }
                if ($changed) {
                    $DB->update_record('local_ofppt_course_meta', $rec);
                    $count++;
                }
            } else {
                $DB->insert_record('local_ofppt_course_meta', (object)[
                    'courseid'            => $cid,
                    'has_programme'       => 0,
                    'has_guide'           => 0,
                    'has_evaluations'     => $hasevals,
                    'is_complete'         => 0,
                    'last_content_update' => (int)$c->timemodified,
                ]);
                $count++;
            }
        }
        return $count;
    }

    /**
     * Pre-calculates and stores nightly KPI payloads per EFP in MUC kpicache.
     *
     * @return int Number of cached EFP summaries.
     */
    private function warm_kpi_cache(): int {
        $cache = \cache::make('local_ofpptdashboard', 'kpicache');
        $efpids = hierarchy_manager::get_all_categoryids_by_depth(hierarchy_manager::DEPTH_EFP);

        $count = 0;
        $datefrom = time() - (90 * DAYSECS);
        $dateto   = time();

        foreach ($efpids as $efpid) {
            $courseids = hierarchy_manager::get_courseids_under_categories([$efpid]);
            if (empty($courseids)) {
                continue;
            }
            $scope = [
                'profile'           => hierarchy_manager::PROFILE_MGMT1,
                'filters'           => [
                    'drid'      => hierarchy_manager::get_parent_categoryid($efpid),
                    'efpid'     => $efpid,
                    'secteurid' => 0,
                    'filiereid' => 0,
                    'courseid'  => 0,
                    'groupid'   => 0,
                    'trainerid' => 0,
                    'studentid' => 0,
                    'datefrom'  => $datefrom,
                    'dateto'    => $dateto,
                    'status'    => '',
                    'search'    => '',
                    'sortby'    => '',
                    'sortdir'   => 'DESC',
                    'page'      => 0,
                    'perpage'   => 20,
                ],
                'locked'            => [],
                'allowed_drids'     => [hierarchy_manager::get_parent_categoryid($efpid)],
                'allowed_efpids'    => [$efpid],
                'allowed_courseids' => $courseids,
                'allowed_userids'   => [],
            ];
            $payload = kpi_calculator::get_dashboard_payload($scope, true);
            $cache->set('efp_summary_' . $efpid, [
                'timestamp' => time(),
                'kpis'      => $payload['kpis'],
            ]);
            $count++;
        }

        return $count;
    }

    /**
     * Populates local_ofppt_kpi_snapshots for all DR, EFP, Secteur, and Filiere categories
     * to guarantee < 300ms response times on national datasets (300k+ trainees).
     *
     * @return int Number of upserted snapshot rows.
     */
    private function build_kpi_snapshots(): int {
        global $DB;

        $depthmap = [
            'dr'      => hierarchy_manager::DEPTH_DR,
            'efp'     => hierarchy_manager::DEPTH_EFP,
            'secteur' => hierarchy_manager::DEPTH_SECTEUR,
            'filiere' => hierarchy_manager::DEPTH_FILIERE,
        ];

        $now = time();
        $datefrom = $now - (90 * DAYSECS);
        $count = 0;

        foreach ($depthmap as $etype => $depth) {
            $cats = $DB->get_records('course_categories', ['depth' => $depth], 'id ASC', 'id, name, parent');
            if (empty($cats)) {
                continue;
            }
            $rows = kpi_calculator::compute_category_snapshots(array_keys($cats), $datefrom, $now);
            foreach ($rows as $catid => $metrics) {
                $cat = $cats[$catid];
                $record = (object)[
                    'entity_type'        => $etype,
                    'entity_id'          => (int)$catid,
                    'parent_id'          => (int)$cat->parent,
                    'entity_name'        => $cat->name,
                    'enrolled'           => (int)$metrics['enrolled'],
                    'active'             => (int)$metrics['active'],
                    'conn_rate'          => (float)$metrics['conn_rate'],
                    'avg_progress'       => (float)$metrics['progress'],
                    'completion_rate'    => (float)$metrics['completion'],
                    'success_rate'       => (float)$metrics['success'],
                    'attendance_rate'    => (float)$metrics['attendance'],
                    'incomplete_modules' => (int)$metrics['incomplete_modules'],
                    'perf_index'         => (float)$metrics['perf_index'],
                    'timecalculated'     => $now,
                ];
                $existing = $DB->get_record('local_ofppt_kpi_snapshots', ['entity_type' => $etype, 'entity_id' => $catid], 'id');
                if ($existing) {
                    $record->id = $existing->id;
                    $DB->update_record('local_ofppt_kpi_snapshots', $record);
                } else {
                    $DB->insert_record('local_ofppt_kpi_snapshots', $record);
                }
                $count++;
            }
        }

        return $count;
    }
}
