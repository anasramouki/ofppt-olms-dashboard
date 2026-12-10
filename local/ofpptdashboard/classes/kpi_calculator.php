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
 * KPI Calculator for local_ofpptdashboard.
 *
 * Computes all strictly-scoped indicators, chart series, and paginated tables
 * for the 5 OFPPT profiles using parameterized Moodle $DB queries.
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_ofpptdashboard;

defined('MOODLE_INTERNAL') || die();

/**
 * Class kpi_calculator
 */
class kpi_calculator {

    /** Pass threshold on a 0-20 or 0-100 scale (50% of grademax). */
    public const PASS_PERCENTAGE = 50.0;

    /** Performance classification thresholds. */
    public const PERF_HIGH_THRESHOLD = 75.0;
    public const PERF_LOW_THRESHOLD  = 50.0;

    /**
     * Main dispatcher returning KPI cards, charts, and paginated table for a scoped profile.
     *
     * @param array $scope Enforced scope array from hierarchy_manager::enforce_scope().
     * @param bool $paginate Whether to slice rows for pagination (false for exports).
     * @return array{kpis: array, charts: array, table: array}
     */
    public static function get_dashboard_payload(array $scope, bool $paginate = true): array {
        $profile = $scope['profile'];

        switch ($profile) {
            case hierarchy_manager::PROFILE_STAGIAIRE:
                return self::compute_stagiaire($scope, $paginate);

            case hierarchy_manager::PROFILE_FORMATEUR:
                return self::compute_formateur($scope, $paginate);

            case hierarchy_manager::PROFILE_MGMT1:
                return self::compute_mgmt1($scope, $paginate);

            case hierarchy_manager::PROFILE_MGMT2:
                return self::compute_mgmt2($scope, $paginate);

            case hierarchy_manager::PROFILE_MGMT3:
            default:
                return self::compute_mgmt3($scope, $paginate);
        }
    }

    /**
     * PROFIL 1: STAGIAIRE.
     *
     * Indicators:
     * - Modules assignes, Modules termines, Taux d'avancement par module
     * - Notes quiz/examens (moyenne, min, max), Note moyenne par module, Note moyenne par groupe
     * - Temps passe (total & moyen par session)
     * - Taux de consultation des supports (videos, PDF, exercices, quiz)
     * - Taux/statut des reclamations
     *
     * @param array $scope
     * @param bool $paginate
     * @return array
     */
    private static function compute_stagiaire(array $scope, bool $paginate): array {
        global $DB;

        $f = $scope['filters'];
        $userid = (int)$f['studentid'];
        $courseids = $scope['allowed_courseids'];

        if (empty($courseids)) {
            return self::empty_payload();
        }

        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'scid');

        // 1. Modules assigned, completed, and per-module progress.
        $courses = $DB->get_records_select('course', "id $csql", $cparams, 'fullname ASC', 'id, fullname, shortname');
        $progressbycourse = self::get_user_progress_by_course($userid, $courseids);
        $gradesbycourse   = self::get_user_grades_by_course($userid, $courseids);
        $groupgrades      = self::get_group_average_grades_by_course($userid, $courseids);
        $timebycourse     = self::get_user_sessions_by_course($userid, $courseids, $f['datefrom'], $f['dateto']);

        $assignedcount  = count($courses);
        $completedcount = 0;
        $progresssum    = 0.0;
        $allgrades      = [];
        $allgroupgrades = [];
        $totalseconds   = 0;
        $totalsessions  = 0;

        $rows = [];
        $chartlabels = [];
        $chartusergrades = [];
        $chartgroupgrades = [];
        $chartprogress = [];

        foreach ($courses as $c) {
            $cid = (int)$c->id;
            $prog = $progressbycourse[$cid] ?? 0.0;
            $ugrade = $gradesbycourse[$cid] ?? null;
            $ggrade = $groupgrades[$cid] ?? null;
            $sess = $timebycourse[$cid] ?? ['duration' => 0, 'sessions' => 0];

            $status = self::classify_progress_status($prog, $ugrade);
            if ($prog >= 100.0) {
                $completedcount++;
            }
            $progresssum += $prog;
            if ($ugrade !== null) {
                $allgrades[] = $ugrade;
            }
            if ($ggrade !== null) {
                $allgroupgrades[] = $ggrade;
            }
            $totalseconds  += $sess['duration'];
            $totalsessions += $sess['sessions'];

            $row = [
                'entity'       => format_string($c->fullname),
                'code'         => s($c->shortname),
                'progress'     => round($prog, 1),
                'grade'        => $ugrade !== null ? round($ugrade, 2) : null,
                'group_grade'  => $ggrade !== null ? round($ggrade, 2) : null,
                'time_spent'   => self::format_duration($sess['duration']),
                'time_seconds' => $sess['duration'],
                'status'       => $status,
                'status_label' => get_string('status_' . $status, 'local_ofpptdashboard'),
                'badge_class'  => self::status_badge_class($status),
            ];
            $rows[] = $row;

            $chartlabels[]      = format_string($c->shortname ?: $c->fullname);
            $chartusergrades[]  = $ugrade !== null ? round($ugrade, 1) : 0;
            $chartgroupgrades[] = $ggrade !== null ? round($ggrade, 1) : 0;
            $chartprogress[]    = round($prog, 1);
        }

        // Quiz/Exam min, max, avg.
        $quizstats = self::get_user_quiz_stats($userid, $courseids, $f['datefrom'], $f['dateto']);
        $avggrade  = !empty($allgrades) ? round(array_sum($allgrades) / count($allgrades), 2) : $quizstats['avg'];
        $groupavg  = !empty($allgroupgrades) ? round(array_sum($allgroupgrades) / count($allgroupgrades), 2) : 0.0;
        $avgprog   = $assignedcount > 0 ? round($progresssum / $assignedcount, 1) : 0.0;
        $avgsess   = $totalsessions > 0 ? (int)round($totalseconds / $totalsessions) : 0;

        // Resource consultation rate (videos, PDF, exercises, quiz).
        $consultation = self::get_resource_consultation_rate($userid, $courseids, $f['datefrom'], $f['dateto']);

        // Student's own tickets, earned badges & eNote academic record.
        $tickets = self::get_ticket_stats($courseids, [], $f['datefrom'], $f['dateto'], $userid, 'stagiaire');
        $badges  = self::get_student_badges($userid, $courseids);
        $record  = self::get_student_academic_record($userid, $courseids);

        $kpis = [
            [
                'key'    => 'modules_assigned',
                'label'  => get_string('kpi_modules_assigned', 'local_ofpptdashboard'),
                'value'  => (string)$assignedcount,
                'sub'    => get_string('kpi_modules_completed', 'local_ofpptdashboard') . ': ' . $completedcount,
                'accent' => 'primary',
            ],
            [
                'key'    => 'avg_progress',
                'label'  => get_string('kpi_avg_progress', 'local_ofpptdashboard'),
                'value'  => $avgprog . '%',
                'sub'    => $completedcount . ' / ' . $assignedcount . ' ' . get_string('status_acheve', 'local_ofpptdashboard'),
                'accent' => $avgprog >= 75 ? 'success' : ($avgprog >= 50 ? 'warning' : 'danger'),
            ],
            [
                'key'    => 'grade_avg',
                'label'  => get_string('kpi_grade_avg', 'local_ofpptdashboard'),
                'value'  => $avggrade . ' / 20',
                'sub'    => 'Min: ' . $quizstats['min'] . ' | Max: ' . $quizstats['max'],
                'accent' => $avggrade >= 10 ? 'success' : 'danger',
            ],
            [
                'key'    => 'group_grade_avg',
                'label'  => get_string('kpi_group_grade_avg', 'local_ofpptdashboard'),
                'value'  => $groupavg . ' / 20',
                'sub'    => ($avggrade >= $groupavg ? '+' : '') . round($avggrade - $groupavg, 2) . ' pts vs groupe',
                'accent' => 'info',
            ],
            [
                'key'    => 'time_spent',
                'label'  => get_string('kpi_time_spent', 'local_ofpptdashboard'),
                'value'  => self::format_duration($totalseconds),
                'sub'    => get_string('kpi_avg_session', 'local_ofpptdashboard') . ': ' . self::format_duration($avgsess),
                'accent' => 'primary',
            ],
            [
                'key'    => 'resource_consultation',
                'label'  => get_string('kpi_resource_consultation', 'local_ofpptdashboard'),
                'value'  => $consultation['overall'] . '%',
                'sub'    => 'Vidéos ' . $consultation['video'] . '% | PDF ' . $consultation['pdf'] . '% | Exo ' . $consultation['exercise'] . '% | Quiz ' . $consultation['quiz'] . '%',
                'accent' => 'info',
            ],
            [
                'key'    => 'my_tickets',
                'label'  => get_string('kpi_my_tickets', 'local_ofpptdashboard'),
                'value'  => $tickets['total'] . ' (' . $tickets['resolved_rate'] . '% résolus)',
                'sub'    => 'Ouverts: ' . $tickets['open'] . ' | En cours: ' . $tickets['in_progress'],
                'accent' => $tickets['open'] > 0 ? 'warning' : 'success',
            ],
        ];

        $columns = [
            ['key' => 'entity', 'label' => 'Module', 'sortable' => true],
            ['key' => 'progress', 'label' => 'Avancement (%)', 'sortable' => true],
            ['key' => 'grade', 'label' => 'Ma Note (/20)', 'sortable' => true],
            ['key' => 'group_grade', 'label' => 'Moy. Groupe (/20)', 'sortable' => true],
            ['key' => 'time_spent', 'label' => 'Temps passé', 'sortable' => true],
            ['key' => 'status_label', 'label' => 'Statut', 'sortable' => true],
        ];

        $conntrend = self::get_connection_trend($courseids, [$userid], $f['datefrom'], $f['dateto']);

        return [
            'kpis'            => $kpis,
            'badges'          => $badges,
            'academic_record' => $record,
            'charts'          => [
                'comparison' => [
                    'title'    => 'Mes notes vs Moyenne du groupe (par module)',
                    'labels'   => array_slice($chartlabels, 0, 12),
                    'datasets' => [
                        ['label' => 'Ma note (/20)', 'data' => array_slice($chartusergrades, 0, 12), 'backgroundColor' => '#003366'],
                        ['label' => 'Moyenne groupe (/20)', 'data' => array_slice($chartgroupgrades, 0, 12), 'backgroundColor' => '#007a3d'],
                    ],
                ],
                'connections' => [
                    'title'    => get_string('chart_connections_title', 'local_ofpptdashboard'),
                    'labels'   => $conntrend['labels'],
                    'datasets' => [
                        ['label' => 'Sessions', 'data' => $conntrend['values'], 'borderColor' => '#003366', 'backgroundColor' => 'rgba(0,51,102,0.12)'],
                    ],
                ],
                'completion' => [
                    'title'  => get_string('chart_completion_title', 'local_ofpptdashboard'),
                    'labels' => ['Achevés', 'En cours', 'Non commencés'],
                    'data'   => self::count_status_distribution($rows),
                ],
            ],
            'table'  => self::finalize_table($columns, $rows, $f, $paginate),
        ];
    }

    /**
     * PROFIL 2: FORMATEUR.
     *
     * Indicators:
     * - Vue detaillee par groupe et par stagiaire
     * - Taux d'avancement du groupe par module
     * - Nombre de stagiaires actifs / inscrits
     * - Taux de presence/assiduite des stagiaires sur la plateforme
     * - Taux de reussite moyen des groupes
     * - Taux de reclamations formateurs
     *
     * @param array $scope
     * @param bool $paginate
     * @return array
     */
    private static function compute_formateur(array $scope, bool $paginate): array {
        global $DB;

        $f = $scope['filters'];
        $trainerid = (int)$f['trainerid'];
        $courseids = $scope['allowed_courseids'];
        if (empty($courseids)) {
            return self::empty_payload();
        }

        $enrolledstudents = self::get_enrolled_student_ids($courseids, $f['groupid'], $f['studentid']);
        $enrolledcount    = count($enrolledstudents);
        $activestudents   = self::get_active_user_ids($courseids, $enrolledstudents, $f['datefrom'], $f['dateto']);
        $activecount      = count($activestudents);

        $progressdata = self::get_cohort_progress_and_grades($courseids, $enrolledstudents);
        $attendancerate = self::get_attendance_rate($courseids, $enrolledstudents, $f['datefrom'], $f['dateto']);
        $assignments = self::get_assignment_submission_stats($courseids, $enrolledstudents);
        $tickets = self::get_ticket_stats($courseids, $scope['allowed_efpids'], $f['datefrom'], $f['dateto'], $trainerid, 'formateur');

        // Detailed rows per student & group + At-risk students to follow up.
        $rows = self::build_student_group_rows($courseids, $enrolledstudents, $f['groupid'], $f['datefrom'], $f['dateto']);
        $atrisk = self::extract_at_risk_students($rows);

        // Group progress comparison for bar chart.
        $groupchart = self::get_group_progress_chart($courseids, $f['groupid']);
        $conntrend  = self::get_connection_trend($courseids, $enrolledstudents, $f['datefrom'], $f['dateto']);

        $connrate = $enrolledcount > 0 ? round(($activecount / $enrolledcount) * 100, 1) : 0.0;
        $trainerticketrate = $enrolledcount > 0 ? round(($tickets['total'] / max(1, count($courseids))) * 10, 1) : 0.0;

        $kpis = [
            [
                'key'    => 'active_vs_enrolled',
                'label'  => get_string('kpi_active_vs_enrolled', 'local_ofpptdashboard'),
                'value'  => $activecount . ' / ' . $enrolledcount,
                'sub'    => 'Taux d\'activité: ' . $connrate . '%',
                'accent' => $connrate >= 70 ? 'success' : 'warning',
            ],
            [
                'key'    => 'group_progress',
                'label'  => get_string('kpi_group_progress', 'local_ofpptdashboard'),
                'value'  => $progressdata['avg_progress'] . '%',
                'sub'    => 'Achèvement complet: ' . $progressdata['completion_rate'] . '%',
                'accent' => $progressdata['avg_progress'] >= 70 ? 'success' : 'warning',
            ],
            [
                'key'    => 'attendance_rate',
                'label'  => get_string('kpi_attendance_rate', 'local_ofpptdashboard'),
                'value'  => $attendancerate . '%',
                'sub'    => 'Présence active sur la période',
                'accent' => $attendancerate >= 75 ? 'success' : ($attendancerate >= 50 ? 'warning' : 'danger'),
            ],
            [
                'key'    => 'success_rate',
                'label'  => get_string('kpi_success_rate', 'local_ofpptdashboard'),
                'value'  => $progressdata['success_rate'] . '%',
                'sub'    => 'Note moyenne: ' . $progressdata['avg_grade'] . ' / 20',
                'accent' => $progressdata['success_rate'] >= 70 ? 'success' : 'danger',
            ],
            [
                'key'    => 'assignments_pending',
                'label'  => 'Devoirs soumis / à corriger',
                'value'  => $assignments['submitted'] . ' / ' . $assignments['pending'],
                'sub'    => 'Corrigés: ' . $assignments['graded'] . ' | Carnet de notes LMS',
                'accent' => $assignments['pending'] > 0 ? 'warning' : 'success',
            ],
            [
                'key'    => 'trainer_tickets',
                'label'  => get_string('kpi_trainer_tickets', 'local_ofpptdashboard'),
                'value'  => $tickets['total'] . ' (' . $tickets['open'] . ' ouverts)',
                'sub'    => 'Résolus: ' . $tickets['resolved_rate'] . '% | Indice: ' . min(100, $trainerticketrate) . '%',
                'accent' => $tickets['open'] > 0 ? 'warning' : 'info',
            ],
        ];

        $columns = [
            ['key' => 'entity', 'label' => 'Stagiaire', 'sortable' => true],
            ['key' => 'groupe', 'label' => 'Groupe', 'sortable' => true],
            ['key' => 'module', 'label' => 'Module', 'sortable' => true],
            ['key' => 'progress', 'label' => 'Avancement (%)', 'sortable' => true],
            ['key' => 'note_cc', 'label' => 'CC (/20)', 'sortable' => true],
            ['key' => 'note_efm', 'label' => 'EFM (/20)', 'sortable' => true],
            ['key' => 'grade', 'label' => 'Finale eNote', 'sortable' => true],
            ['key' => 'time_spent', 'label' => 'Temps plateforme', 'sortable' => true],
            ['key' => 'status_label', 'label' => 'Statut', 'sortable' => true],
        ];

        return [
            'kpis'             => $kpis,
            'at_risk_students' => $atrisk,
            'charts'           => [
                'comparison' => [
                    'title'    => 'Avancement et Réussite par groupe (%)',
                    'labels'   => $groupchart['labels'],
                    'datasets' => [
                        ['label' => 'Avancement (%)', 'data' => $groupchart['progress'], 'backgroundColor' => '#003366'],
                        ['label' => 'Réussite (%)', 'data' => $groupchart['success'], 'backgroundColor' => '#007a3d'],
                    ],
                ],
                'connections' => [
                    'title'    => get_string('chart_connections_title', 'local_ofpptdashboard'),
                    'labels'   => $conntrend['labels'],
                    'datasets' => [
                        ['label' => 'Connexions stagiaires', 'data' => $conntrend['values'], 'borderColor' => '#007a3d', 'backgroundColor' => 'rgba(0,122,61,0.12)'],
                    ],
                ],
                'completion' => [
                    'title'  => get_string('chart_completion_title', 'local_ofpptdashboard'),
                    'labels' => ['Achevés', 'En cours', 'Non commencés'],
                    'data'   => self::count_status_distribution($rows),
                ],
            ],
            'table'  => self::finalize_table($columns, $rows, $f, $paginate),
        ];
    }

    /**
     * PROFIL 3: MANAGEMENT NIVEAU 1 (Directeur de Complexe / EFP).
     *
     * Includes composite EFP performance index:
     *   0.25 * connexion + 0.25 * progression + 0.30 * reussite + 0.20 * assiduite
     *
     * @param array $scope
     * @param bool $paginate
     * @return array
     */
    private static function compute_mgmt1(array $scope, bool $paginate): array {
        $f = $scope['filters'];
        $courseids = $scope['allowed_courseids'];
        if (empty($courseids)) {
            return self::empty_payload();
        }

        $students = self::get_enrolled_student_ids($courseids, $f['groupid'], $f['studentid']);
        $trainers = self::get_role_user_ids($courseids, ['editingteacher', 'teacher'], $f['trainerid']);

        $activestudents = self::get_active_user_ids($courseids, $students, $f['datefrom'], $f['dateto']);
        $activetrainers = self::get_active_user_ids($courseids, $trainers, $f['datefrom'], $f['dateto']);

        $studentconnrate = count($students) > 0 ? round((count($activestudents) / count($students)) * 100, 1) : 0.0;
        $trainerconnrate = count($trainers) > 0 ? round((count($activetrainers) / count($trainers)) * 100, 1) : 0.0;

        $cohort     = self::get_cohort_progress_and_grades($courseids, $students);
        $attendance = self::get_attendance_rate($courseids, $students, $f['datefrom'], $f['dateto']);
        $resources  = self::count_pedagogical_resources($f['secteurid'], $f['filiereid']);
        $tickets    = self::get_ticket_stats($courseids, $scope['allowed_efpids'], $f['datefrom'], $f['dateto']);

        // Composite EFP performance index: 25% connexion + 25% progression + 30% reussite + 20% assiduite.
        $perfindex = self::calculate_performance_index(
            $studentconnrate,
            $cohort['avg_progress'],
            $cohort['success_rate'],
            $attendance
        );

        $incidentrate = count($students) > 0 ? round(($tickets['total'] / count($students)) * 100, 2) : 0.0;

        // Breakdown rows by Filiere & Formateur.
        $rows = self::build_filiere_breakdown_rows($courseids, $f['datefrom'], $f['dateto']);
        $trainerchart = self::get_trainer_progression_chart($courseids, $f['trainerid']);
        $conntrend    = self::get_connection_trend($courseids, array_merge($students, $trainers), $f['datefrom'], $f['dateto']);

        $kpis = [
            [
                'key'    => 'perf_index',
                'label'  => get_string('kpi_perf_index', 'local_ofpptdashboard'),
                'value'  => $perfindex . ' / 100',
                'sub'    => get_string('kpi_perf_index_formula', 'local_ofpptdashboard'),
                'accent' => $perfindex >= self::PERF_HIGH_THRESHOLD ? 'success' : ($perfindex >= self::PERF_LOW_THRESHOLD ? 'warning' : 'danger'),
            ],
            [
                'key'    => 'active_vs_enrolled',
                'label'  => get_string('kpi_active_vs_enrolled', 'local_ofpptdashboard'),
                'value'  => count($activestudents) . ' / ' . count($students),
                'sub'    => get_string('kpi_trainee_conn_rate', 'local_ofpptdashboard') . ': ' . $studentconnrate . '%',
                'accent' => 'primary',
            ],
            [
                'key'    => 'trainer_conn_rate',
                'label'  => get_string('kpi_trainer_conn_rate', 'local_ofpptdashboard'),
                'value'  => $trainerconnrate . '%',
                'sub'    => count($activetrainers) . ' / ' . count($trainers) . ' formateurs actifs',
                'accent' => $trainerconnrate >= 75 ? 'success' : 'warning',
            ],
            [
                'key'    => 'avg_progress',
                'label'  => get_string('kpi_avg_progress', 'local_ofpptdashboard'),
                'value'  => $cohort['avg_progress'] . '%',
                'sub'    => get_string('kpi_completion_rate', 'local_ofpptdashboard') . ': ' . $cohort['completion_rate'] . '%',
                'accent' => 'info',
            ],
            [
                'key'    => 'success_rate',
                'label'  => get_string('kpi_success_rate', 'local_ofpptdashboard'),
                'value'  => $cohort['success_rate'] . '%',
                'sub'    => 'Note moy.: ' . $cohort['avg_grade'] . '/20 | Assiduité: ' . $attendance . '%',
                'accent' => $cohort['success_rate'] >= 70 ? 'success' : 'danger',
            ],
            [
                'key'    => 'pedagogical_resources',
                'label'  => get_string('kpi_pedagogical_resources', 'local_ofpptdashboard'),
                'value'  => (string)$resources['total'],
                'sub'    => 'Programmes: ' . $resources['programmes'] . ' | Guides: ' . $resources['guides'],
                'accent' => 'info',
            ],
            [
                'key'    => 'incidents_rate',
                'label'  => get_string('kpi_incidents_rate', 'local_ofpptdashboard'),
                'value'  => $incidentrate . '% (' . $tickets['total'] . ')',
                'sub'    => 'Tech: ' . $tickets['technique'] . ' | Péda: ' . $tickets['pedagogique'],
                'accent' => $tickets['critical'] > 0 ? 'danger' : 'warning',
            ],
        ];

        $columns = [
            ['key' => 'entity', 'label' => 'Filière / Module', 'sortable' => true],
            ['key' => 'enrolled', 'label' => 'Inscrits', 'sortable' => true],
            ['key' => 'active', 'label' => 'Actifs', 'sortable' => true],
            ['key' => 'progress', 'label' => 'Avancement (%)', 'sortable' => true],
            ['key' => 'completion', 'label' => 'Achèvement (%)', 'sortable' => true],
            ['key' => 'success', 'label' => 'Réussite (%)', 'sortable' => true],
            ['key' => 'status_label', 'label' => 'Performance', 'sortable' => true],
        ];

        return [
            'kpis'            => $kpis,
            'popular_courses' => self::get_popular_courses($courseids, $f['datefrom'], $f['dateto'], 6),
            'charts'          => [
                'comparison' => [
                    'title'    => 'Progression des groupes par formateur (%)',
                    'labels'   => $trainerchart['labels'],
                    'datasets' => [
                        ['label' => 'Progression (%)', 'data' => $trainerchart['progress'], 'backgroundColor' => '#003366'],
                        ['label' => 'Réussite (%)', 'data' => $trainerchart['success'], 'backgroundColor' => '#007a3d'],
                    ],
                ],
                'connections' => [
                    'title'    => get_string('chart_connections_title', 'local_ofpptdashboard'),
                    'labels'   => $conntrend['labels'],
                    'datasets' => [
                        ['label' => 'Connexions EFP', 'data' => $conntrend['values'], 'borderColor' => '#003366', 'backgroundColor' => 'rgba(0,51,102,0.12)'],
                    ],
                ],
                'completion' => [
                    'title'  => 'Indice de performance globale EFP',
                    'labels' => ['Performance atteinte', 'Marge restante'],
                    'data'   => [round($perfindex, 1), round(max(0, 100 - $perfindex), 1)],
                ],
            ],
            'table'  => self::finalize_table($columns, $rows, $f, $paginate),
        ];
    }

    /**
     * PROFIL 4: MANAGEMENT NIVEAU 2 (Direction Regionale / Chef SCQ / Auditeurs Regionaux).
     *
     * @param array $scope
     * @param bool $paginate
     * @return array
     */
    private static function compute_mgmt2(array $scope, bool $paginate): array {
        $f = $scope['filters'];
        $courseids = $scope['allowed_courseids'];
        if (empty($courseids)) {
            return self::empty_payload();
        }

        $students = self::get_enrolled_student_ids($courseids, $f['groupid'], $f['studentid']);
        $trainers = self::get_role_user_ids($courseids, ['editingteacher', 'teacher'], $f['trainerid']);
        $activestudents = self::get_active_user_ids($courseids, $students, $f['datefrom'], $f['dateto']);
        $activetrainers = self::get_active_user_ids($courseids, $trainers, $f['datefrom'], $f['dateto']);

        $cohort   = self::get_cohort_progress_and_grades($courseids, $students);
        $meta     = self::get_course_completeness_stats($courseids, $f['datefrom'], $f['dateto']);
        $tickets  = self::get_ticket_stats($courseids, $scope['allowed_efpids'], $f['datefrom'], $f['dateto']);

        // EFP comparison rows (highlighting performing vs at-risk establishments).
        $efprows = self::build_category_level_rows($scope['allowed_efpids'], $f['datefrom'], $f['dateto']);
        $performantcount = 0;
        $difficultecount = 0;
        $chartlabels = [];
        $chartprog = [];
        $chartsucc = [];

        foreach ($efprows as $r) {
            if ($r['perf_index'] >= self::PERF_HIGH_THRESHOLD) {
                $performantcount++;
            } else if ($r['perf_index'] < self::PERF_LOW_THRESHOLD) {
                $difficultecount++;
            }
            $chartlabels[] = $r['entity'];
            $chartprog[]   = $r['progress'];
            $chartsucc[]   = $r['success'];
        }

        $conntrend = self::get_connection_trend($courseids, array_merge($students, $trainers), $f['datefrom'], $f['dateto']);

        $kpis = [
            [
                'key'    => 'active_users',
                'label'  => get_string('kpi_active_users', 'local_ofpptdashboard'),
                'value'  => count($activestudents) . ' / ' . count($activetrainers),
                'sub'    => 'Stagiaires actifs / Formateurs actifs',
                'accent' => 'primary',
            ],
            [
                'key'    => 'avg_progress',
                'label'  => get_string('kpi_avg_progress', 'local_ofpptdashboard'),
                'value'  => $cohort['avg_progress'] . '%',
                'sub'    => get_string('kpi_completion_rate', 'local_ofpptdashboard') . ': ' . $cohort['completion_rate'] . '%',
                'accent' => 'info',
            ],
            [
                'key'    => 'success_rate',
                'label'  => get_string('kpi_success_rate', 'local_ofpptdashboard'),
                'value'  => $cohort['success_rate'] . '%',
                'sub'    => 'Consolidé DR (Note moy. ' . $cohort['avg_grade'] . '/20)',
                'accent' => $cohort['success_rate'] >= 70 ? 'success' : 'warning',
            ],
            [
                'key'    => 'incomplete_modules',
                'label'  => get_string('kpi_incomplete_modules', 'local_ofpptdashboard'),
                'value'  => $meta['incomplete'] . ' / ' . $meta['total'],
                'sub'    => 'Modules sans contenus complets',
                'accent' => $meta['incomplete'] > 0 ? 'danger' : 'success',
            ],
            [
                'key'    => 'anomalies_count',
                'label'  => get_string('kpi_anomalies_count', 'local_ofpptdashboard'),
                'value'  => (string)$tickets['total'],
                'sub'    => 'Techniques: ' . $tickets['technique'] . ' | Pédagogiques: ' . $tickets['pedagogique'],
                'accent' => $tickets['total'] > 0 ? 'warning' : 'success',
            ],
            [
                'key'    => 'content_renewal',
                'label'  => get_string('kpi_content_renewal', 'local_ofpptdashboard'),
                'value'  => $meta['renewal_rate'] . '%',
                'sub'    => $meta['renewed'] . ' modules actualisés sur la période',
                'accent' => 'info',
            ],
            [
                'key'    => 'efp_status',
                'label'  => get_string('kpi_efp_status', 'local_ofpptdashboard'),
                'value'  => $performantcount . ' vs ' . $difficultecount,
                'sub'    => 'EFP Performants (>=75%) vs En difficulté (<50%)',
                'accent' => $difficultecount > 0 ? 'danger' : 'success',
            ],
        ];

        $columns = [
            ['key' => 'entity', 'label' => 'Complexe / CMC / EFP', 'sortable' => true],
            ['key' => 'enrolled', 'label' => 'Inscrits', 'sortable' => true],
            ['key' => 'active', 'label' => 'Actifs', 'sortable' => true],
            ['key' => 'progress', 'label' => 'Progression (%)', 'sortable' => true],
            ['key' => 'completion', 'label' => 'Achèvement (%)', 'sortable' => true],
            ['key' => 'success', 'label' => 'Réussite (%)', 'sortable' => true],
            ['key' => 'incomplete_modules', 'label' => 'Modules incomplets', 'sortable' => true],
            ['key' => 'perf_index', 'label' => 'Indice Perf.', 'sortable' => true],
            ['key' => 'status_label', 'label' => 'Diagnostic', 'sortable' => true],
        ];

        return [
            'kpis'            => $kpis,
            'popular_courses' => self::get_popular_courses($courseids, $f['datefrom'], $f['dateto'], 6),
            'charts'          => [
                'comparison' => [
                    'title'    => 'Comparaison des Établissements (EFP) — Progression & Réussite (%)',
                    'labels'   => array_slice($chartlabels, 0, 12),
                    'datasets' => [
                        ['label' => 'Progression (%)', 'data' => array_slice($chartprog, 0, 12), 'backgroundColor' => '#003366'],
                        ['label' => 'Réussite (%)', 'data' => array_slice($chartsucc, 0, 12), 'backgroundColor' => '#007a3d'],
                    ],
                ],
                'connections' => [
                    'title'    => get_string('chart_connections_title', 'local_ofpptdashboard'),
                    'labels'   => $conntrend['labels'],
                    'datasets' => [
                        ['label' => 'Connexions DR', 'data' => $conntrend['values'], 'borderColor' => '#003366', 'backgroundColor' => 'rgba(0,51,102,0.12)'],
                    ],
                ],
                'completion' => [
                    'title'  => 'Répartition des EFP par niveau de performance',
                    'labels' => ['Performants', 'À surveiller', 'En difficulté'],
                    'data'   => [
                        $performantcount,
                        max(0, count($efprows) - $performantcount - $difficultecount),
                        $difficultecount,
                    ],
                ],
            ],
            'table'  => self::finalize_table($columns, $efprows, $f, $paginate),
        ];
    }

    /**
     * PROFIL 5: MANAGEMENT NIVEAU 3 (Administration Centrale — Vue Nationale).
     *
     * @param array $scope
     * @param bool $paginate
     * @return array
     */
    private static function compute_mgmt3(array $scope, bool $paginate): array {
        $f = $scope['filters'];
        $courseids = $scope['allowed_courseids'];
        if (empty($courseids)) {
            return self::empty_payload();
        }

        $students = self::get_enrolled_student_ids($courseids, $f['groupid'], $f['studentid']);
        $trainers = self::get_role_user_ids($courseids, ['editingteacher', 'teacher'], $f['trainerid']);

        $cohort   = self::get_cohort_progress_and_grades($courseids, $students);
        $meta     = self::get_course_completeness_stats($courseids, $f['datefrom'], $f['dateto']);
        $tickets  = self::get_ticket_stats($courseids, [], $f['datefrom'], $f['dateto']);

        $avgstudenttime = self::get_average_connection_time($courseids, $students, $f['datefrom'], $f['dateto']);
        $avgtrainertime = self::get_average_connection_time($courseids, $trainers, $f['datefrom'], $f['dateto']);
        $filierecomp    = self::get_filieres_completeness_counts($courseids);
        $refspublished  = self::count_referentiels_in_period($f['datefrom'], $f['dateto'], $f['secteurid'], $f['filiereid']);

        $criticalrate = $tickets['total'] > 0 ? round(($tickets['critical'] / $tickets['total']) * 100, 1) : 0.0;

        // Inter-regional, inter-secteur, or inter-filiere comparison rows.
        $compareby = $f['compareby'] ?? '';
        if ($compareby === 'secteur') {
            $rows = self::build_canonical_comparison_rows($courseids, hierarchy_manager::DEPTH_SECTEUR, $f['datefrom'], $f['dateto']);
            $entityheader = 'Secteur';
        } else if ($compareby === 'filiere') {
            $rows = self::build_canonical_comparison_rows($courseids, hierarchy_manager::DEPTH_FILIERE, $f['datefrom'], $f['dateto']);
            $entityheader = 'Filière';
        } else {
            $comparecatids = $f['drid'] > 0 ? $scope['allowed_efpids'] : $scope['allowed_drids'];
            $rows = self::build_category_level_rows($comparecatids, $f['datefrom'], $f['dateto']);
            $entityheader = $f['drid'] > 0 ? 'Complexe / CMC / EFP' : 'Direction Régionale (DR)';
        }
        $popularcourses = self::get_popular_courses($courseids, $f['datefrom'], $f['dateto'], 6);

        $chartlabels = [];
        $chartprog   = [];
        $chartsucc   = [];
        $chartuse    = [];
        foreach ($rows as $r) {
            $chartlabels[] = $r['entity'];
            $chartprog[]   = $r['progress'];
            $chartsucc[]   = $r['success'];
            $chartuse[]    = $r['conn_rate'];
        }

        $conntrend = self::get_connection_trend($courseids, array_merge($students, $trainers), $f['datefrom'], $f['dateto']);

        $kpis = [
            [
                'key'    => 'national_conn_time',
                'label'  => get_string('kpi_national_conn_time', 'local_ofpptdashboard'),
                'value'  => self::format_duration($avgstudenttime) . ' / ' . self::format_duration($avgtrainertime),
                'sub'    => 'Temps moyen Stagiaire / Formateur',
                'accent' => 'primary',
            ],
            [
                'key'    => 'avg_progress',
                'label'  => get_string('kpi_avg_progress', 'local_ofpptdashboard'),
                'value'  => $cohort['avg_progress'] . '%',
                'sub'    => 'Réussite nationale: ' . $cohort['success_rate'] . '%',
                'accent' => 'success',
            ],
            [
                'key'    => 'critical_incidents',
                'label'  => get_string('kpi_critical_incidents', 'local_ofpptdashboard'),
                'value'  => $criticalrate . '% (' . $tickets['critical'] . ')',
                'sub'    => 'Total anomalies: ' . $tickets['total'],
                'accent' => $tickets['critical'] > 0 ? 'danger' : 'success',
            ],
            [
                'key'    => 'total_modules',
                'label'  => get_string('kpi_total_modules', 'local_ofpptdashboard'),
                'value'  => (string)count($courseids),
                'sub'    => 'Complets: ' . $meta['complete'] . ' | Incomplets: ' . $meta['incomplete'],
                'accent' => 'info',
            ],
            [
                'key'    => 'filieres_completeness',
                'label'  => get_string('kpi_filieres_completeness', 'local_ofpptdashboard'),
                'value'  => $filierecomp['complete'] . ' vs ' . $filierecomp['incomplete'],
                'sub'    => 'Filières complètes vs incomplètes',
                'accent' => $filierecomp['incomplete'] > 0 ? 'warning' : 'success',
            ],
            [
                'key'    => 'content_renewal',
                'label'  => get_string('kpi_content_renewal', 'local_ofpptdashboard'),
                'value'  => $meta['renewal_rate'] . '%',
                'sub'    => $meta['renewed'] . ' modules actualisés',
                'accent' => 'info',
            ],
            [
                'key'    => 'referentiels_published',
                'label'  => get_string('kpi_referentiels_published', 'local_ofpptdashboard'),
                'value'  => (string)$refspublished,
                'sub'    => 'Guides & référentiels publiés sur la période',
                'accent' => 'primary',
            ],
        ];

        $columns = [
            ['key' => 'entity', 'label' => $entityheader, 'sortable' => true],
            ['key' => 'enrolled', 'label' => 'Stagiaires', 'sortable' => true],
            ['key' => 'conn_rate', 'label' => 'Utilisation (%)', 'sortable' => true],
            ['key' => 'progress', 'label' => 'Progression (%)', 'sortable' => true],
            ['key' => 'completion', 'label' => 'Achèvement (%)', 'sortable' => true],
            ['key' => 'success', 'label' => 'Réussite (%)', 'sortable' => true],
            ['key' => 'incomplete_modules', 'label' => 'Modules incomplets', 'sortable' => true],
            ['key' => 'perf_index', 'label' => 'Indice Perf.', 'sortable' => true],
            ['key' => 'status_label', 'label' => 'Statut', 'sortable' => true],
        ];

        return [
            'kpis'            => $kpis,
            'popular_courses' => $popularcourses,
            'charts'          => [
                'comparison' => [
                    'title'    => 'Comparaison inter-régions — Progression, Réussite & Utilisation (%)',
                    'labels'   => array_slice($chartlabels, 0, 12),
                    'datasets' => [
                        ['label' => 'Progression (%)', 'data' => array_slice($chartprog, 0, 12), 'backgroundColor' => '#003366'],
                        ['label' => 'Réussite (%)', 'data' => array_slice($chartsucc, 0, 12), 'backgroundColor' => '#007a3d'],
                        ['label' => 'Utilisation (%)', 'data' => array_slice($chartuse, 0, 12), 'backgroundColor' => '#c89d28'],
                    ],
                ],
                'connections' => [
                    'title'    => 'Évolution nationale des connexions',
                    'labels'   => $conntrend['labels'],
                    'datasets' => [
                        ['label' => 'Sessions nationales', 'data' => $conntrend['values'], 'borderColor' => '#003366', 'backgroundColor' => 'rgba(0,51,102,0.12)'],
                    ],
                ],
                'completion' => [
                    'title'  => 'Filières complètes vs incomplètes',
                    'labels' => ['Filières complètes', 'Filières incomplètes'],
                    'data'   => [$filierecomp['complete'], $filierecomp['incomplete']],
                ],
            ],
            'table'  => self::finalize_table($columns, $rows, $f, $paginate),
        ];
    }

    /**
     * Composite EFP Performance Index formula:
     * 25% connexion + 25% progression + 30% reussite + 20% assiduite.
     *
     * @param float $connexion
     * @param float $progression
     * @param float $reussite
     * @param float $assiduite
     * @return float
     */
    public static function calculate_performance_index(
        float $connexion,
        float $progression,
        float $reussite,
        float $assiduite
    ): float {
        $score = (0.25 * $connexion) + (0.25 * $progression) + (0.30 * $reussite) + (0.20 * $assiduite);
        return round(min(100.0, max(0.0, $score)), 1);
    }

    // -------------------------------------------------------------------------
    // Parameterized SQL helper methods
    // -------------------------------------------------------------------------

    /**
     * Computes a student's completion percentage per course.
     *
     * @param int $userid
     * @param int[] $courseids
     * @return array<int, float>
     */
    private static function get_user_progress_by_course(int $userid, array $courseids): array {
        global $DB;
        if (empty($courseids)) {
            return [];
        }
        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'pcid');
        $params = array_merge($cparams, ['userid' => $userid]);

        $sql = "SELECT cm.course,
                       COUNT(cm.id) AS totalmods,
                       SUM(CASE WHEN cmc.completionstate IN (1, 2) THEN 1 ELSE 0 END) AS completedmods
                  FROM {course_modules} cm
             LEFT JOIN {course_modules_completion} cmc
                    ON cmc.coursemoduleid = cm.id AND cmc.userid = :userid
                 WHERE cm.course $csql
                   AND cm.completion > 0
                   AND cm.deletioninprogress = 0
              GROUP BY cm.course";
        $records = $DB->get_records_sql($sql, $params);

        $out = [];
        foreach ($records as $r) {
            $out[(int)$r->course] = $r->totalmods > 0 ? ((float)$r->completedmods / (float)$r->totalmods) * 100.0 : 0.0;
        }
        return $out;
    }

    /**
     * Computes a student's official course grade (/20) primarily from eNote (local_ofppt_enote_grades),
     * falling back to Moodle gradebook when not yet synced.
     *
     * @param int $userid
     * @param int[] $courseids
     * @return array<int, float>
     */
    private static function get_user_grades_by_course(int $userid, array $courseids): array {
        global $DB;
        if (empty($courseids)) {
            return [];
        }
        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'egcid');
        $params = array_merge($cparams, ['userid' => $userid]);

        // 1. Official eNote grades first.
        $enoterecs = $DB->get_records_select(
            'local_ofppt_enote_grades',
            "courseid $csql AND userid = :userid",
            $params,
            '',
            'courseid, note_finale'
        );
        $out = [];
        foreach ($enoterecs as $r) {
            $out[(int)$r->courseid] = (float)$r->note_finale;
        }

        // 2. Fallback to Moodle gradebook for any unsynced courses.
        $missing = array_values(array_diff($courseids, array_keys($out)));
        if (!empty($missing)) {
            list($msql, $mparams) = $DB->get_in_or_equal($missing, SQL_PARAMS_NAMED, 'gcid');
            $mparams['userid'] = $userid;
            $sql = "SELECT gi.courseid,
                           AVG(CASE WHEN gi.grademax > 0 THEN (gg.finalgrade / gi.grademax) * 20.0 ELSE NULL END) AS avg20
                      FROM {grade_items} gi
                      JOIN {grade_grades} gg ON gg.itemid = gi.id
                     WHERE gi.courseid $msql
                       AND gi.itemtype = 'course'
                       AND gg.userid = :userid
                       AND gg.finalgrade IS NOT NULL
                  GROUP BY gi.courseid";
            foreach ($DB->get_records_sql($sql, $mparams) as $r) {
                if ($r->avg20 !== null) {
                    $out[(int)$r->courseid] = (float)$r->avg20;
                }
            }
        }
        return $out;
    }

    /**
     * Computes group average grade (/20) per course from eNote (with Moodle fallback).
     *
     * @param int $userid
     * @param int[] $courseids
     * @return array<int, float>
     */
    private static function get_group_average_grades_by_course(int $userid, array $courseids): array {
        global $DB;
        if (empty($courseids)) {
            return [];
        }
        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'ggcid');
        $params = array_merge($cparams, ['userid' => $userid]);

        $sql = "SELECT g.courseid, AVG(eg.note_finale) AS grpavg20
                  FROM {groups_members} mygm
                  JOIN {groups} g ON g.id = mygm.groupid AND g.courseid $csql
                  JOIN {groups_members} peergm ON peergm.groupid = g.id
                  JOIN {local_ofppt_enote_grades} eg ON eg.courseid = g.courseid AND eg.userid = peergm.userid
                 WHERE mygm.userid = :userid
              GROUP BY g.courseid";
        $records = $DB->get_records_sql($sql, $params);

        $out = [];
        foreach ($records as $r) {
            if ($r->grpavg20 !== null) {
                $out[(int)$r->courseid] = (float)$r->grpavg20;
            }
        }
        return $out;
    }

    /**
     * Computes min, max, and avg quiz/exam grades (/20) for a student.
     *
     * @param int $userid
     * @param int[] $courseids
     * @param int $datefrom
     * @param int $dateto
     * @return array{avg: float, min: float, max: float}
     */
    private static function get_user_quiz_stats(int $userid, array $courseids, int $datefrom, int $dateto): array {
        global $DB;
        if (empty($courseids)) {
            return ['avg' => 0.0, 'min' => 0.0, 'max' => 0.0];
        }
        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'qcid');
        $params = array_merge($cparams, [
            'userid'   => $userid,
            'datefrom' => $datefrom,
            'dateto'   => $dateto,
        ]);

        $sql = "SELECT AVG((gg.finalgrade / gi.grademax) * 20.0) AS avggrade,
                       MIN((gg.finalgrade / gi.grademax) * 20.0) AS mingrade,
                       MAX((gg.finalgrade / gi.grademax) * 20.0) AS maxgrade
                  FROM {grade_items} gi
                  JOIN {grade_grades} gg ON gg.itemid = gi.id
                 WHERE gi.courseid $csql
                   AND gi.itemtype = 'mod'
                   AND gi.itemmodule IN ('quiz', 'assign')
                   AND gi.grademax > 0
                   AND gg.userid = :userid
                   AND gg.finalgrade IS NOT NULL
                   AND (gg.timemodified = 0 OR (gg.timemodified >= :datefrom AND gg.timemodified <= :dateto))";
        $rec = $DB->get_record_sql($sql, $params);

        return [
            'avg' => $rec && $rec->avggrade !== null ? round((float)$rec->avggrade, 2) : 0.0,
            'min' => $rec && $rec->mingrade !== null ? round((float)$rec->mingrade, 2) : 0.0,
            'max' => $rec && $rec->maxgrade !== null ? round((float)$rec->maxgrade, 2) : 0.0,
        ];
    }

    /**
     * Fetches aggregated session durations per course from local_ofppt_sessions.
     *
     * @param int $userid
     * @param int[] $courseids
     * @param int $datefrom
     * @param int $dateto
     * @return array<int, array{duration: int, sessions: int}>
     */
    private static function get_user_sessions_by_course(int $userid, array $courseids, int $datefrom, int $dateto): array {
        global $DB;
        if (empty($courseids)) {
            return [];
        }
        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'tcid');
        $params = array_merge($cparams, [
            'userid'   => $userid,
            'datefrom' => $datefrom,
            'dateto'   => $dateto,
        ]);

        $sql = "SELECT courseid, SUM(duration_seconds) AS duration, COUNT(id) AS sessions
                  FROM {local_ofppt_sessions}
                 WHERE userid = :userid
                   AND courseid $csql
                   AND session_start >= :datefrom
                   AND session_start <= :dateto
              GROUP BY courseid";
        $records = $DB->get_records_sql($sql, $params);

        $out = [];
        foreach ($records as $r) {
            $out[(int)$r->courseid] = [
                'duration' => (int)$r->duration,
                'sessions' => (int)$r->sessions,
            ];
        }
        return $out;
    }

    /**
     * Computes resource consultation rates (video, PDF, exercise, quiz) for a student.
     *
     * @param int $userid
     * @param int[] $courseids
     * @param int $datefrom
     * @param int $dateto
     * @return array{overall: float, video: float, pdf: float, exercise: float, quiz: float}
     */
    private static function get_resource_consultation_rate(int $userid, array $courseids, int $datefrom, int $dateto): array {
        global $DB;
        $empty = ['overall' => 0.0, 'video' => 0.0, 'pdf' => 0.0, 'exercise' => 0.0, 'quiz' => 0.0];
        if (empty($courseids)) {
            return $empty;
        }

        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'rcid');
        $sql = "SELECT m.name AS modname, COUNT(DISTINCT cm.id) AS totalcount
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module
                 WHERE cm.course $csql
                   AND cm.visible = 1
                   AND cm.deletioninprogress = 0
                   AND m.name IN ('url', 'page', 'h5pactivity', 'resource', 'assign', 'quiz')
              GROUP BY m.name";
        $totals = $DB->get_records_sql($sql, $cparams);

        $params = array_merge($cparams, [
            'userid'   => $userid,
            'datefrom' => $datefrom,
            'dateto'   => $dateto,
            'ctxlevel' => CONTEXT_MODULE,
        ]);
        $sqlviewed = "SELECT m.name AS modname, COUNT(DISTINCT cm.id) AS viewedcount
                        FROM {logstore_standard_log} l
                        JOIN {course_modules} cm ON cm.id = l.contextinstanceid
                        JOIN {modules} m ON m.id = cm.module
                       WHERE l.userid = :userid
                         AND l.courseid $csql
                         AND l.contextlevel = :ctxlevel
                         AND l.timecreated >= :datefrom
                         AND l.timecreated <= :dateto
                         AND m.name IN ('url', 'page', 'h5pactivity', 'resource', 'assign', 'quiz')
                    GROUP BY m.name";
        $viewed = $DB->get_records_sql($sqlviewed, $params);

        $buckets = [
            'video'    => ['url', 'page', 'h5pactivity'],
            'pdf'      => ['resource'],
            'exercise' => ['assign'],
            'quiz'     => ['quiz'],
        ];

        $grandtotal = 0;
        $grandviewed = 0;
        $out = $empty;

        foreach ($buckets as $key => $mods) {
            $t = 0;
            $v = 0;
            foreach ($mods as $mname) {
                $t += isset($totals[$mname]) ? (int)$totals[$mname]->totalcount : 0;
                $v += isset($viewed[$mname]) ? (int)$viewed[$mname]->viewedcount : 0;
            }
            $out[$key] = $t > 0 ? round(min(100.0, ($v / $t) * 100.0), 1) : 0.0;
            $grandtotal  += $t;
            $grandviewed += min($t, $v);
        }

        $out['overall'] = $grandtotal > 0 ? round(($grandviewed / $grandtotal) * 100.0, 1) : 0.0;
        return $out;
    }

    /**
     * Returns ticket/anomaly statistics from local_ofppt_tickets.
     *
     * @param int[] $courseids
     * @param int[] $efpids
     * @param int $datefrom
     * @param int $dateto
     * @param int $userid
     * @param string $roletype
     * @return array
     */
    private static function get_ticket_stats(
        array $courseids,
        array $efpids,
        int $datefrom,
        int $dateto,
        int $userid = 0,
        string $roletype = ''
    ): array {
        global $DB;

        $where = ['timecreated >= :datefrom', 'timecreated <= :dateto'];
        $params = ['datefrom' => $datefrom, 'dateto' => $dateto];

        if ($userid > 0) {
            $where[] = 'userid = :userid';
            $params['userid'] = $userid;
        }
        if ($roletype !== '') {
            $where[] = 'role_type = :roletype';
            $params['roletype'] = $roletype;
        }
        if (!empty($courseids) && !empty($efpids)) {
            list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'tkc');
            list($esql, $eparams) = $DB->get_in_or_equal($efpids, SQL_PARAMS_NAMED, 'tke');
            $where[] = "(courseid $csql OR efp_id $esql)";
            $params = array_merge($params, $cparams, $eparams);
        } else if (!empty($courseids)) {
            list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'tkc');
            $where[] = "courseid $csql";
            $params = array_merge($params, $cparams);
        } else if (!empty($efpids)) {
            list($esql, $eparams) = $DB->get_in_or_equal($efpids, SQL_PARAMS_NAMED, 'tke');
            $where[] = "efp_id $esql";
            $params = array_merge($params, $eparams);
        }

        $sql = "SELECT COUNT(id) AS total,
                       SUM(CASE WHEN status = 'ouvert' THEN 1 ELSE 0 END) AS open_cnt,
                       SUM(CASE WHEN status = 'en_cours' THEN 1 ELSE 0 END) AS inprog_cnt,
                       SUM(CASE WHEN status = 'resolu' THEN 1 ELSE 0 END) AS resolved_cnt,
                       SUM(CASE WHEN category = 'technique' THEN 1 ELSE 0 END) AS tech_cnt,
                       SUM(CASE WHEN category = 'pedagogique' THEN 1 ELSE 0 END) AS peda_cnt,
                       SUM(CASE WHEN severity = 'critique' THEN 1 ELSE 0 END) AS crit_cnt
                  FROM {local_ofppt_tickets}
                 WHERE " . implode(' AND ', $where);
        $rec = $DB->get_record_sql($sql, $params);

        $total = $rec ? (int)$rec->total : 0;
        $resolved = $rec ? (int)$rec->resolved_cnt : 0;

        return [
            'total'         => $total,
            'open'          => $rec ? (int)$rec->open_cnt : 0,
            'in_progress'   => $rec ? (int)$rec->inprog_cnt : 0,
            'resolved'      => $resolved,
            'resolved_rate' => $total > 0 ? round(($resolved / $total) * 100, 1) : 100.0,
            'technique'     => $rec ? (int)$rec->tech_cnt : 0,
            'pedagogique'   => $rec ? (int)$rec->peda_cnt : 0,
            'critical'      => $rec ? (int)$rec->crit_cnt : 0,
        ];
    }

    /**
     * Returns enrolled student IDs in given courses (filtered optionally by group or specific student).
     *
     * @param int[] $courseids
     * @param int $groupid
     * @param int $studentid
     * @return int[]
     */
    private static function get_enrolled_student_ids(array $courseids, int $groupid = 0, int $studentid = 0): array {
        if ($studentid > 0) {
            return [$studentid];
        }
        return self::get_role_user_ids($courseids, ['student'], 0, $groupid);
    }

    /**
     * Returns user IDs holding specified roles in a list of courses.
     *
     * @param int[] $courseids
     * @param string[] $roleshortnames
     * @param int $specificuserid
     * @param int $groupid
     * @return int[]
     */
    private static function get_role_user_ids(
        array $courseids,
        array $roleshortnames,
        int $specificuserid = 0,
        int $groupid = 0
    ): array {
        global $DB;

        if ($specificuserid > 0) {
            return [$specificuserid];
        }
        if (empty($courseids)) {
            return [];
        }

        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'ucid');
        list($rsql, $rparams) = $DB->get_in_or_equal($roleshortnames, SQL_PARAMS_NAMED, 'ur');

        $params = array_merge($cparams, $rparams, ['ctxlevel' => CONTEXT_COURSE]);
        $groupjoin = '';
        if ($groupid > 0) {
            $groupjoin = "JOIN {groups_members} gm ON gm.userid = u.id AND gm.groupid = :groupid";
            $params['groupid'] = $groupid;
        }

        $sql = "SELECT DISTINCT u.id
                  FROM {user} u
                  JOIN {role_assignments} ra ON ra.userid = u.id
                  JOIN {role} r ON r.id = ra.roleid AND r.shortname $rsql
                  JOIN {context} ctx ON ctx.id = ra.contextid AND ctx.contextlevel = :ctxlevel
                  $groupjoin
                 WHERE ctx.instanceid $csql
                   AND u.deleted = 0
                   AND u.suspended = 0";
        return array_map('intval', array_keys($DB->get_records_sql($sql, $params)));
    }

    /**
     * Returns subset of users who had at least one session in the period.
     *
     * @param int[] $courseids
     * @param int[] $userids
     * @param int $datefrom
     * @param int $dateto
     * @return int[]
     */
    private static function get_active_user_ids(array $courseids, array $userids, int $datefrom, int $dateto): array {
        global $DB;
        if (empty($courseids) || empty($userids)) {
            return [];
        }
        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'ac');
        list($usql, $uparms)  = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'au');
        $params = array_merge($cparams, $uparms, ['datefrom' => $datefrom, 'dateto' => $dateto]);

        $sql = "SELECT DISTINCT userid
                  FROM {local_ofppt_sessions}
                 WHERE courseid $csql
                   AND userid $usql
                   AND session_start >= :datefrom
                   AND session_start <= :dateto";
        return array_map('intval', array_keys($DB->get_records_sql($sql, $params)));
    }

    /**
     * Computes cohort average progress, completion rate, average grade (/20), and success rate (%).
     *
     * @param int[] $courseids
     * @param int[] $userids
     * @return array{avg_progress: float, completion_rate: float, avg_grade: float, success_rate: float}
     */
    private static function get_cohort_progress_and_grades(array $courseids, array $userids): array {
        global $DB;
        $empty = ['avg_progress' => 0.0, 'completion_rate' => 0.0, 'avg_grade' => 0.0, 'success_rate' => 0.0];
        if (empty($courseids) || empty($userids)) {
            return $empty;
        }

        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'cpc');
        list($usql, $uparms)  = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'cpu');
        $params = array_merge($cparams, $uparms);

        // Progress per (course, user).
        $sqlprog = "SELECT cm.course,
                           cmc.userid,
                           COUNT(cm.id) AS totalmods,
                           SUM(CASE WHEN cmc.completionstate IN (1, 2) THEN 1 ELSE 0 END) AS done
                      FROM {course_modules} cm
                      JOIN {course_modules_completion} cmc ON cmc.coursemoduleid = cm.id
                     WHERE cm.course $csql
                       AND cmc.userid $usql
                       AND cm.completion > 0
                       AND cm.deletioninprogress = 0
                  GROUP BY cm.course, cmc.userid";
        $progrecs = $DB->get_recordset_sql($sqlprog, $params);
        $progsum = 0.0;
        $progcnt = 0;
        $completedpairs = 0;
        foreach ($progrecs as $r) {
            if ($r->totalmods > 0) {
                $pct = ((float)$r->done / (float)$r->totalmods) * 100.0;
                $progsum += $pct;
                $progcnt++;
                if ($pct >= 100.0) {
                    $completedpairs++;
                }
            }
        }
        $progrecs->close();

        // Official grades & pass rate from eNote (local_ofppt_enote_grades).
        list($csql2, $cparams2) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'cgc');
        list($usql2, $uparms2)  = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'cgu');
        $params2 = array_merge($cparams2, $uparms2, ['passgrade' => (self::PASS_PERCENTAGE / 100.0) * 20.0]);

        $sqlgrade = "SELECT COUNT(eg.id) AS totalgrades,
                            AVG(eg.note_finale) AS avg20,
                            SUM(CASE WHEN eg.note_finale >= :passgrade THEN 1 ELSE 0 END) AS passed
                       FROM {local_ofppt_enote_grades} eg
                      WHERE eg.courseid $csql2
                        AND eg.userid $usql2";
        $grec = $DB->get_record_sql($sqlgrade, $params2);

        $totalgrades = $grec ? (int)$grec->totalgrades : 0;
        return [
            'avg_progress'    => $progcnt > 0 ? round($progsum / $progcnt, 1) : 0.0,
            'completion_rate' => $progcnt > 0 ? round(($completedpairs / $progcnt) * 100.0, 1) : 0.0,
            'avg_grade'       => ($grec && $grec->avg20 !== null) ? round((float)$grec->avg20, 2) : 0.0,
            'success_rate'    => $totalgrades > 0 ? round(((int)$grec->passed / $totalgrades) * 100.0, 1) : 0.0,
        ];
    }

    /**
     * Computes platform attendance rate (% of expected active weeks where users connected).
     *
     * @param int[] $courseids
     * @param int[] $userids
     * @param int $datefrom
     * @param int $dateto
     * @return float
     */
    private static function get_attendance_rate(array $courseids, array $userids, int $datefrom, int $dateto): float {
        global $DB;
        if (empty($courseids) || empty($userids)) {
            return 0.0;
        }
        $weeks = max(1, (int)ceil(($dateto - $datefrom) / WEEKSECS));

        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'atc');
        list($usql, $uparms)  = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'atu');
        $params = array_merge($cparams, $uparms, ['datefrom' => $datefrom, 'dateto' => $dateto]);

        $sql = "SELECT userid, COUNT(id) AS sesscount
                  FROM {local_ofppt_sessions}
                 WHERE courseid $csql
                   AND userid $usql
                   AND session_start >= :datefrom
                   AND session_start <= :dateto
              GROUP BY userid";
        $recs = $DB->get_records_sql($sql, $params);

        $sum = 0.0;
        foreach ($userids as $uid) {
            $cnt = isset($recs[$uid]) ? (int)$recs[$uid]->sesscount : 0;
            $sum += min(100.0, ($cnt / $weeks) * 100.0);
        }
        return round($sum / count($userids), 1);
    }

    /**
     * Computes average total connection time (seconds) per user in the period.
     *
     * @param int[] $courseids
     * @param int[] $userids
     * @param int $datefrom
     * @param int $dateto
     * @return int
     */
    private static function get_average_connection_time(array $courseids, array $userids, int $datefrom, int $dateto): int {
        global $DB;
        if (empty($courseids) || empty($userids)) {
            return 0;
        }
        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'avc');
        list($usql, $uparms)  = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'avu');
        $params = array_merge($cparams, $uparms, ['datefrom' => $datefrom, 'dateto' => $dateto]);

        $sql = "SELECT SUM(duration_seconds) AS totaldur
                  FROM {local_ofppt_sessions}
                 WHERE courseid $csql
                   AND userid $usql
                   AND session_start >= :datefrom
                   AND session_start <= :dateto";
        $totaldur = (int)$DB->get_field_sql($sql, $params);
        return (int)round($totaldur / count($userids));
    }

    /**
     * Counts pedagogical resources in local_ofppt_referentiels.
     *
     * @param int $secteurid
     * @param int $filiereid
     * @return array{total: int, programmes: int, guides: int}
     */
    private static function count_pedagogical_resources(int $secteurid, int $filiereid): array {
        global $DB;
        $where = ['1 = 1'];
        $params = [];
        if ($secteurid > 0) {
            $where[] = 'secteur_id = :secteurid';
            $params['secteurid'] = $secteurid;
        }
        if ($filiereid > 0) {
            $where[] = 'filiere_id = :filiereid';
            $params['filiereid'] = $filiereid;
        }

        $sql = "SELECT COUNT(id) AS total,
                       SUM(CASE WHEN doc_type = 'programme_formation' THEN 1 ELSE 0 END) AS programmes,
                       SUM(CASE WHEN doc_type = 'guide_structurant' THEN 1 ELSE 0 END) AS guides
                  FROM {local_ofppt_referentiels}
                 WHERE " . implode(' AND ', $where);
        $rec = $DB->get_record_sql($sql, $params);
        return [
            'total'      => $rec ? (int)$rec->total : 0,
            'programmes' => $rec ? (int)$rec->programmes : 0,
            'guides'     => $rec ? (int)$rec->guides : 0,
        ];
    }

    /**
     * Counts guides and referentials published within the active period.
     *
     * @param int $datefrom
     * @param int $dateto
     * @param int $secteurid
     * @param int $filiereid
     * @return int
     */
    private static function count_referentiels_in_period(int $datefrom, int $dateto, int $secteurid, int $filiereid): int {
        global $DB;
        $where = ['timepublished >= :datefrom', 'timepublished <= :dateto'];
        $params = ['datefrom' => $datefrom, 'dateto' => $dateto];
        if ($secteurid > 0) {
            $where[] = 'secteur_id = :secteurid';
            $params['secteurid'] = $secteurid;
        }
        if ($filiereid > 0) {
            $where[] = 'filiere_id = :filiereid';
            $params['filiereid'] = $filiereid;
        }
        return (int)$DB->count_records_select('local_ofppt_referentiels', implode(' AND ', $where), $params);
    }

    /**
     * Computes course completeness and content renewal stats from local_ofppt_course_meta.
     *
     * @param int[] $courseids
     * @param int $datefrom
     * @param int $dateto
     * @return array{total: int, complete: int, incomplete: int, renewed: int, renewal_rate: float}
     */
    private static function get_course_completeness_stats(array $courseids, int $datefrom, int $dateto): array {
        global $DB;
        $total = count($courseids);
        if ($total === 0) {
            return ['total' => 0, 'complete' => 0, 'incomplete' => 0, 'renewed' => 0, 'renewal_rate' => 0.0];
        }

        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'mc');
        $params = array_merge($cparams, ['datefrom' => $datefrom, 'dateto' => $dateto]);

        $sql = "SELECT SUM(CASE WHEN is_complete = 1 THEN 1 ELSE 0 END) AS complete_cnt,
                       SUM(CASE WHEN last_content_update >= :datefrom AND last_content_update <= :dateto THEN 1 ELSE 0 END) AS renewed_cnt
                  FROM {local_ofppt_course_meta}
                 WHERE courseid $csql";
        $rec = $DB->get_record_sql($sql, $params);

        $complete = $rec ? (int)$rec->complete_cnt : 0;
        $renewed  = $rec ? (int)$rec->renewed_cnt : 0;

        return [
            'total'        => $total,
            'complete'     => $complete,
            'incomplete'   => max(0, $total - $complete),
            'renewed'      => $renewed,
            'renewal_rate' => round(($renewed / $total) * 100.0, 1),
        ];
    }

    /**
     * Counts complete vs incomplete filieres (a filiere is complete if all its modules are complete).
     *
     * @param int[] $courseids
     * @return array{complete: int, incomplete: int}
     */
    private static function get_filieres_completeness_counts(array $courseids): array {
        global $DB;
        if (empty($courseids)) {
            return ['complete' => 0, 'incomplete' => 0];
        }
        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'fcc');
        $sql = "SELECT c.category AS filiereid,
                       COUNT(c.id) AS totalmods,
                       SUM(CASE WHEN m.is_complete = 1 THEN 1 ELSE 0 END) AS compmods
                  FROM {course} c
             LEFT JOIN {local_ofppt_course_meta} m ON m.courseid = c.id
                 WHERE c.id $csql
              GROUP BY c.category";
        $recs = $DB->get_records_sql($sql, $cparams);

        $comp = 0;
        $incomp = 0;
        foreach ($recs as $r) {
            if ((int)$r->totalmods > 0 && (int)$r->totalmods === (int)$r->compmods) {
                $comp++;
            } else {
                $incomp++;
            }
        }
        return ['complete' => $comp, 'incomplete' => $incomp];
    }

    /**
     * Builds detailed rows per student/group/module for Profile 2 (Formateur).
     *
     * @param int[] $courseids
     * @param int[] $studentids
     * @param int $groupid
     * @param int $datefrom
     * @param int $dateto
     * @return array
     */
    private static function build_student_group_rows(
        array $courseids,
        array $studentids,
        int $groupid,
        int $datefrom,
        int $dateto
    ): array {
        global $DB;
        if (empty($courseids) || empty($studentids)) {
            return [];
        }

        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'sgc');
        list($usql, $uparms)  = $DB->get_in_or_equal($studentids, SQL_PARAMS_NAMED, 'sgu');
        $params = array_merge($cparams, $uparms, [
            'datefrom' => $datefrom,
            'dateto'   => $dateto,
        ]);

        $groupwhere = '';
        if ($groupid > 0) {
            $groupwhere = ' AND g.id = :groupid';
            $params['groupid'] = $groupid;
        }

        $rowkeysql = $DB->sql_concat('u.id', "'-'", 'c.id');
        $sql = "SELECT {$rowkeysql} AS rowkey,
                       u.id AS userid, u.firstname, u.lastname,
                       c.id AS courseid, c.fullname AS coursename,
                       MAX(g.name) AS groupname,
                       COALESCE((
                           SELECT SUM(s.duration_seconds)
                             FROM {local_ofppt_sessions} s
                            WHERE s.userid = u.id AND s.courseid = c.id
                              AND s.session_start >= :datefrom AND s.session_start <= :dateto
                       ), 0) AS duration
                  FROM {user} u
                  JOIN {user_enrolments} ue ON ue.userid = u.id AND ue.status = 0
                  JOIN {enrol} e ON e.id = ue.enrolid AND e.courseid $csql
                  JOIN {course} c ON c.id = e.courseid
             LEFT JOIN {groups_members} gm ON gm.userid = u.id
             LEFT JOIN {groups} g ON g.id = gm.groupid AND g.courseid = c.id
                 WHERE u.id $usql $groupwhere
              GROUP BY u.id, u.firstname, u.lastname, c.id, c.fullname
              ORDER BY u.lastname ASC, c.fullname ASC";
        $records = $DB->get_records_sql($sql, $params, 0, 500);

        $rows = [];
        foreach ($records as $r) {
            $progmap = self::get_user_progress_by_course((int)$r->userid, [(int)$r->courseid]);
            $enote   = $DB->get_record('local_ofppt_enote_grades', ['userid' => (int)$r->userid, 'courseid' => (int)$r->courseid], 'note_cc, note_efm, note_finale');
            $prog    = round($progmap[(int)$r->courseid] ?? 0.0, 1);
            $notecc  = ($enote && $enote->note_cc !== null) ? round((float)$enote->note_cc, 2) : null;
            $noteefm = ($enote && $enote->note_efm !== null) ? round((float)$enote->note_efm, 2) : null;
            $grade   = $enote ? round((float)$enote->note_finale, 2) : null;
            $status  = self::classify_progress_status($prog, $grade);

            $rows[] = [
                'entity'       => fullname($r),
                'groupe'       => $r->groupname ? format_string($r->groupname) : '-',
                'module'       => format_string($r->coursename),
                'progress'     => $prog,
                'note_cc'      => $notecc,
                'note_efm'     => $noteefm,
                'grade'        => $grade,
                'time_spent'   => self::format_duration((int)$r->duration),
                'time_seconds' => (int)$r->duration,
                'status'       => $status,
                'status_label' => get_string('status_' . $status, 'local_ofpptdashboard'),
                'badge_class'  => self::status_badge_class($status),
            ];
        }
        return $rows;
    }

    /**
     * Builds rows per Filiere/Module for Profile 3 (Management Niveau 1).
     *
     * @param int[] $courseids
     * @param int $datefrom
     * @param int $dateto
     * @return array
     */
    private static function build_filiere_breakdown_rows(array $courseids, int $datefrom, int $dateto): array {
        global $DB;
        if (empty($courseids)) {
            return [];
        }
        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'fbc');
        $courses = $DB->get_records_select('course', "id $csql", $cparams, 'fullname ASC', 'id, fullname, category');

        $rows = [];
        foreach ($courses as $c) {
            $cid = (int)$c->id;
            $students = self::get_enrolled_student_ids([$cid]);
            $active   = self::get_active_user_ids([$cid], $students, $datefrom, $dateto);
            $cohort   = self::get_cohort_progress_and_grades([$cid], $students);
            $connrate = count($students) > 0 ? round((count($active) / count($students)) * 100, 1) : 0.0;
            $perf     = self::calculate_performance_index($connrate, $cohort['avg_progress'], $cohort['success_rate'], $connrate);
            $diag     = self::classify_performance($perf);

            $rows[] = [
                'entity'       => format_string($c->fullname),
                'enrolled'     => count($students),
                'active'       => count($active),
                'progress'     => $cohort['avg_progress'],
                'completion'   => $cohort['completion_rate'],
                'success'      => $cohort['success_rate'],
                'status'       => $diag['status'],
                'status_label' => $diag['label'],
                'badge_class'  => $diag['badge'],
            ];
        }
        return $rows;
    }

    /**
     * Builds consolidated rows per DR or EFP category for Mgmt 2 & Mgmt 3.
     *
     * @param int[] $categoryids
     * @param int $datefrom
     * @param int $dateto
     * @return array
     */
    private static function build_category_level_rows(array $categoryids, int $datefrom, int $dateto): array {
        global $DB;
        if (empty($categoryids)) {
            return [];
        }
        list($insql, $inparams) = $DB->get_in_or_equal($categoryids, SQL_PARAMS_NAMED, 'cl');
        $cats = $DB->get_records_select('course_categories', "id $insql", $inparams, 'name ASC', 'id, name');

        // Fast-path: use pre-calculated nightly snapshots from local_ofppt_kpi_snapshots when fresh (< 24h).
        $freshsince = time() - DAYSECS;
        $snapparams = array_merge($inparams, ['freshsince' => $freshsince]);
        $snapshots = $DB->get_records_select(
            'local_ofppt_kpi_snapshots',
            "entity_id $insql AND timecalculated >= :freshsince",
            $snapparams,
            '',
            'entity_id, enrolled, active, conn_rate, avg_progress, completion_rate, success_rate, incomplete_modules, perf_index'
        );

        $rows = [];
        foreach ($cats as $cat) {
            if (isset($snapshots[$cat->id])) {
                $s = $snapshots[$cat->id];
                $perf = round((float)$s->perf_index, 1);
                $diag = self::classify_performance($perf);
                $rows[] = [
                    'entity'             => format_string($cat->name),
                    'enrolled'           => (int)$s->enrolled,
                    'active'             => (int)$s->active,
                    'conn_rate'          => round((float)$s->conn_rate, 1),
                    'progress'           => round((float)$s->avg_progress, 1),
                    'completion'         => round((float)$s->completion_rate, 1),
                    'success'            => round((float)$s->success_rate, 1),
                    'incomplete_modules' => (int)$s->incomplete_modules,
                    'perf_index'         => $perf,
                    'status'             => $diag['status'],
                    'status_label'       => $diag['label'],
                    'badge_class'        => $diag['badge'],
                ];
                continue;
            }
            $cids     = hierarchy_manager::get_courseids_under_categories([(int)$cat->id]);
            $students = self::get_enrolled_student_ids($cids);
            $active   = self::get_active_user_ids($cids, $students, $datefrom, $dateto);
            $cohort   = self::get_cohort_progress_and_grades($cids, $students);
            $att      = self::get_attendance_rate($cids, $students, $datefrom, $dateto);
            $meta     = self::get_course_completeness_stats($cids, $datefrom, $dateto);

            $connrate = count($students) > 0 ? round((count($active) / count($students)) * 100, 1) : 0.0;
            $perf     = self::calculate_performance_index($connrate, $cohort['avg_progress'], $cohort['success_rate'], $att);
            $diag     = self::classify_performance($perf);

            $rows[] = [
                'entity'             => format_string($cat->name),
                'enrolled'           => count($students),
                'active'             => count($active),
                'conn_rate'          => $connrate,
                'progress'           => $cohort['avg_progress'],
                'completion'         => $cohort['completion_rate'],
                'success'            => $cohort['success_rate'],
                'incomplete_modules' => $meta['incomplete'],
                'perf_index'         => $perf,
                'status'             => $diag['status'],
                'status_label'       => $diag['label'],
                'badge_class'        => $diag['badge'],
            ];
        }
        return $rows;
    }

    /**
     * Builds chart data for group progression & success (Formateur).
     *
     * @param int[] $courseids
     * @param int $groupid
     * @return array{labels: string[], progress: float[], success: float[]}
     */
    private static function get_group_progress_chart(array $courseids, int $groupid = 0): array {
        global $DB;
        if (empty($courseids)) {
            return ['labels' => [], 'progress' => [], 'success' => []];
        }
        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'gpc');
        $where = "courseid $csql";
        if ($groupid > 0) {
            $where .= ' AND id = :gid';
            $cparams['gid'] = $groupid;
        }
        $groups = $DB->get_records_select('groups', $where, $cparams, 'name ASC', 'id, name, courseid', 0, 12);

        $labels = [];
        $progress = [];
        $success = [];
        foreach ($groups as $g) {
            $members = self::get_enrolled_student_ids([(int)$g->courseid], (int)$g->id);
            $cohort  = self::get_cohort_progress_and_grades([(int)$g->courseid], $members);
            $labels[]   = format_string($g->name);
            $progress[] = $cohort['avg_progress'];
            $success[]  = $cohort['success_rate'];
        }
        return ['labels' => $labels, 'progress' => $progress, 'success' => $success];
    }

    /**
     * Builds chart data for group progression per trainer (Management Niveau 1).
     *
     * @param int[] $courseids
     * @param int $trainerid
     * @return array{labels: string[], progress: float[], success: float[]}
     */
    private static function get_trainer_progression_chart(array $courseids, int $trainerid = 0): array {
        global $DB;
        $trainerids = self::get_role_user_ids($courseids, ['editingteacher', 'teacher'], $trainerid);
        if (empty($trainerids)) {
            return ['labels' => [], 'progress' => [], 'success' => []];
        }
        $trainerids = array_slice($trainerids, 0, 12);

        $labels = [];
        $progress = [];
        $success = [];
        foreach ($trainerids as $tid) {
            $u = $DB->get_record('user', ['id' => $tid], 'id, firstname, lastname');
            if (!$u) {
                continue;
            }
            $tcourses = array_values(array_intersect($courseids, hierarchy_manager::get_trainer_courseids($tid)));
            $students = self::get_enrolled_student_ids($tcourses);
            $cohort   = self::get_cohort_progress_and_grades($tcourses, $students);
            $labels[]   = fullname($u);
            $progress[] = $cohort['avg_progress'];
            $success[]  = $cohort['success_rate'];
        }
        return ['labels' => $labels, 'progress' => $progress, 'success' => $success];
    }

    /**
     * Builds daily/weekly connection trend line chart data from local_ofppt_sessions.
     *
     * @param int[] $courseids
     * @param int[] $userids
     * @param int $datefrom
     * @param int $dateto
     * @return array{labels: string[], values: int[]}
     */
    private static function get_connection_trend(array $courseids, array $userids, int $datefrom, int $dateto): array {
        global $DB;
        if (empty($courseids) || empty($userids)) {
            return ['labels' => [], 'values' => []];
        }

        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'trc');
        list($usql, $uparms)  = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'tru');
        $params = array_merge($cparams, $uparms, ['datefrom' => $datefrom, 'dateto' => $dateto]);

        $records = $DB->get_records_select(
            'local_ofppt_sessions',
            "courseid $csql AND userid $usql AND session_start >= :datefrom AND session_start <= :dateto",
            $params,
            'session_start ASC',
            'id, session_start'
        );

        $buckets = [];
        foreach ($records as $r) {
            $day = userdate((int)$r->session_start, '%Y-%m-%d');
            if (!isset($buckets[$day])) {
                $buckets[$day] = 0;
            }
            $buckets[$day]++;
        }

        ksort($buckets);
        return [
            'labels' => array_keys($buckets),
            'values' => array_values($buckets),
        ];
    }

    /**
     * Applies status filter, search, sorting, and pagination to table rows.
     *
     * @param array $columns
     * @param array $rows
     * @param array $filters
     * @param bool $paginate
     * @return array
     */
    private static function finalize_table(array $columns, array $rows, array $filters, bool $paginate): array {
        // 1. Status filter.
        if (!empty($filters['status'])) {
            $target = $filters['status'];
            $rows = array_values(array_filter($rows, static function(array $r) use ($target): bool {
                return ($r['status'] ?? '') === $target;
            }));
        }

        // 2. Search filter.
        if (!empty($filters['search'])) {
            $needle = \core_text::strtolower($filters['search']);
            $rows = array_values(array_filter($rows, static function(array $r) use ($needle): bool {
                foreach ($r as $val) {
                    if (is_scalar($val) && str_contains(\core_text::strtolower((string)$val), $needle)) {
                        return true;
                    }
                }
                return false;
            }));
        }

        // 3. Sorting.
        $sortby = $filters['sortby'] ?? '';
        $sortdir = $filters['sortdir'] ?? 'DESC';
        if ($sortby !== '') {
            usort($rows, static function(array $a, array $b) use ($sortby, $sortdir): int {
                $va = $a[$sortby] ?? '';
                $vb = $b[$sortby] ?? '';
                if (is_numeric($va) && is_numeric($vb)) {
                    $cmp = ((float)$va <=> (float)$vb);
                } else {
                    $cmp = strcasecmp((string)$va, (string)$vb);
                }
                return $sortdir === 'ASC' ? $cmp : -$cmp;
            });
        }

        $total = count($rows);
        $page = $filters['page'] ?? 0;
        $perpage = $filters['perpage'] ?? 20;

        if ($paginate) {
            $pagedrows = array_slice($rows, $page * $perpage, $perpage);
        } else {
            $pagedrows = $rows;
        }

        return [
            'columns'    => $columns,
            'rows'       => $pagedrows,
            'total'      => $total,
            'page'       => $page,
            'perpage'    => $perpage,
            'totalpages' => max(1, (int)ceil($total / $perpage)),
        ];
    }

    /**
     * Classifies progress & grade into a standard status key.
     *
     * @param float $progress
     * @param float|null $grade
     * @return string
     */
    private static function classify_progress_status(float $progress, ?float $grade): string {
        if ($grade !== null && $grade < 10.0) {
            return 'en_difficulte';
        }
        if ($progress >= 100.0) {
            return 'acheve';
        }
        if ($progress <= 0.0) {
            return 'non_commence';
        }
        if ($progress < 30.0) {
            return 'en_difficulte';
        }
        return 'en_cours';
    }

    /**
     * Classifies an establishment/entity performance score into Performant / A surveiller / En difficulte.
     *
     * @param float $score
     * @return array{status: string, label: string, badge: string}
     */
    private static function classify_performance(float $score): array {
        if ($score >= self::PERF_HIGH_THRESHOLD) {
            return [
                'status' => 'acheve',
                'label'  => get_string('perf_performant', 'local_ofpptdashboard'),
                'badge'  => 'ofppt-badge-performant',
            ];
        }
        if ($score >= self::PERF_LOW_THRESHOLD) {
            return [
                'status' => 'en_cours',
                'label'  => get_string('perf_surveiller', 'local_ofpptdashboard'),
                'badge'  => 'ofppt-badge-surveiller',
            ];
        }
        return [
            'status' => 'en_difficulte',
            'label'  => get_string('perf_difficulte', 'local_ofpptdashboard'),
            'badge'  => 'ofppt-badge-difficulte',
        ];
    }

    /**
     * Maps status key to CSS badge class.
     *
     * @param string $status
     * @return string
     */
    private static function status_badge_class(string $status): string {
        return match ($status) {
            'acheve'        => 'ofppt-badge-performant',
            'en_difficulte' => 'ofppt-badge-difficulte',
            default         => 'ofppt-badge-surveiller',
        };
    }

    /**
     * Counts distribution [acheve, en_cours+en_difficulte, non_commence] for doughnut chart.
     *
     * @param array $rows
     * @return int[]
     */
    private static function count_status_distribution(array $rows): array {
        $done = 0;
        $inprog = 0;
        $notstarted = 0;
        foreach ($rows as $r) {
            if (($r['status'] ?? '') === 'acheve') {
                $done++;
            } else if (($r['status'] ?? '') === 'non_commence') {
                $notstarted++;
            } else {
                $inprog++;
            }
        }
        return [$done, $inprog, $notstarted];
    }

    /**
     * Formats seconds into a human-readable French duration string (e.g. "12h 35m").
     *
     * @param int $seconds
     * @return string
     */
    public static function format_duration(int $seconds): string {
        if ($seconds <= 0) {
            return '0m';
        }
        $hours = intdiv($seconds, 3600);
        $mins  = intdiv($seconds % 3600, 60);
        if ($hours > 0) {
            return $hours . 'h ' . str_pad((string)$mins, 2, '0', STR_PAD_LEFT) . 'm';
        }
        return max(1, $mins) . 'm';
    }

    /**
     * Fetches badges and certificates earned by a trainee.
     *
     * @param int $userid
     * @param int[] $courseids
     * @return array
     */
    private static function get_student_badges(int $userid, array $courseids): array {
        global $DB;
        $sql = "SELECT bi.id, b.name, b.description, bi.dateissued
                  FROM {badge_issued} bi
                  JOIN {badge} b ON b.id = bi.badgeid
                 WHERE bi.userid = :userid
              ORDER BY bi.dateissued DESC";
        $recs = $DB->get_records_sql($sql, ['userid' => $userid], 0, 20);
        $out = [];
        foreach ($recs as $r) {
            $out[] = [
                'name'   => format_string($r->name),
                'desc'   => s($r->description ?? ''),
                'issued' => userdate((int)$r->dateissued, '%d/%m/%Y'),
            ];
        }
        return $out;
    }

    /**
     * Fetches the trainee's academic transcript from eNote (local_ofppt_enote_grades).
     *
     * @param int $userid
     * @param int[] $courseids
     * @return array
     */
    private static function get_student_academic_record(int $userid, array $courseids): array {
        global $DB;
        if (empty($courseids)) {
            return [];
        }
        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'arc');
        $params = array_merge($cparams, ['userid' => $userid]);
        $sql = "SELECT eg.id, eg.enote_matricule, eg.module_code, eg.note_cc, eg.note_efm,
                       eg.note_finale, eg.session_exam, eg.timesynced, c.fullname
                  FROM {local_ofppt_enote_grades} eg
                  JOIN {course} c ON c.id = eg.courseid
                 WHERE eg.userid = :userid AND eg.courseid $csql
              ORDER BY eg.timesynced DESC";
        $recs = $DB->get_records_sql($sql, $params);
        $out = [];
        foreach ($recs as $r) {
            $nf = (float)$r->note_finale;
            $mention = $nf >= 16 ? 'Très Bien' : ($nf >= 14 ? 'Bien' : ($nf >= 12 ? 'Assez Bien' : ($nf >= 10 ? 'Passable' : 'Ajourné')));
            $out[] = [
                'matricule' => s($r->enote_matricule ?? '-'),
                'module'    => format_string($r->fullname),
                'note_cc'   => $r->note_cc !== null ? round((float)$r->note_cc, 2) : null,
                'note_efm'  => $r->note_efm !== null ? round((float)$r->note_efm, 2) : null,
                'finale'    => round($nf, 2),
                'session'   => s($r->session_exam ?? 'normale'),
                'mention'   => $mention,
            ];
        }
        return $out;
    }

    /**
     * Computes submitted, graded, and pending-grading assignment counts for a trainer.
     *
     * @param int[] $courseids
     * @param int[] $studentids
     * @return array{submitted: int, graded: int, pending: int}
     */
    private static function get_assignment_submission_stats(array $courseids, array $studentids): array {
        global $DB;
        if (empty($courseids) || empty($studentids)) {
            return ['submitted' => 0, 'graded' => 0, 'pending' => 0];
        }
        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'asc');
        list($usql, $uparms)  = $DB->get_in_or_equal($studentids, SQL_PARAMS_NAMED, 'asu');
        $params = array_merge($cparams, $uparms);
        $sql = "SELECT COUNT(s.id) AS submitted,
                       SUM(CASE WHEN ag.grade IS NOT NULL AND ag.grade >= 0 THEN 1 ELSE 0 END) AS graded
                  FROM {assign_submission} s
                  JOIN {assign} a ON a.id = s.assignment
             LEFT JOIN {assign_grades} ag ON ag.assignment = s.assignment AND ag.userid = s.userid
                 WHERE a.course $csql
                   AND s.userid $usql
                   AND s.status = 'submitted'";
        $rec = $DB->get_record_sql($sql, $params);
        $sub = $rec ? (int)$rec->submitted : 0;
        $grd = $rec ? (int)$rec->graded : 0;
        return ['submitted' => $sub, 'graded' => $grd, 'pending' => max(0, $sub - $grd)];
    }

    /**
     * Computes snapshot metrics for a set of categories (used by nightly aggregate_kpis_task).
     *
     * @param int[] $categoryids
     * @param int $datefrom
     * @param int $dateto
     * @return array<int, array>
     */
    public static function compute_category_snapshots(array $categoryids, int $datefrom, int $dateto): array {
        $out = [];
        foreach ($categoryids as $catid) {
            $cids     = hierarchy_manager::get_courseids_under_categories([(int)$catid]);
            $students = self::get_enrolled_student_ids($cids);
            $active   = self::get_active_user_ids($cids, $students, $datefrom, $dateto);
            $cohort   = self::get_cohort_progress_and_grades($cids, $students);
            $att      = self::get_attendance_rate($cids, $students, $datefrom, $dateto);
            $meta     = self::get_course_completeness_stats($cids, $datefrom, $dateto);
            $connrate = count($students) > 0 ? round((count($active) / count($students)) * 100.0, 1) : 0.0;
            $perf     = self::calculate_performance_index($connrate, $cohort['avg_progress'], $cohort['success_rate'], $att);
            $out[(int)$catid] = [
                'enrolled'           => count($students),
                'active'             => count($active),
                'conn_rate'          => $connrate,
                'progress'           => $cohort['avg_progress'],
                'completion'         => $cohort['completion_rate'],
                'success'            => $cohort['success_rate'],
                'attendance'         => $att,
                'incomplete_modules' => $meta['incomplete'],
                'perf_index'         => $perf,
            ];
        }
        return $out;
    }

    /**
     * Builds deduplicated canonical comparison rows by Secteur or Filiere.
     *
     * @param int[] $courseids
     * @param int $depth
     * @param int $datefrom
     * @param int $dateto
     * @return array
     */
    private static function build_canonical_comparison_rows(array $courseids, int $depth, int $datefrom, int $dateto): array {
        global $DB;
        if (empty($courseids)) {
            return [];
        }
        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'ccr');
        $sql = "SELECT c.id AS courseid, cc.path
                  FROM {course} c
                  JOIN {course_categories} cc ON cc.id = c.category
                 WHERE c.id $csql";
        $bycat = [];
        foreach ($DB->get_records_sql($sql, $cparams) as $r) {
            $parts = array_values(array_filter(explode('/', $r->path)));
            if (isset($parts[$depth - 1])) {
                $catid = (int)$parts[$depth - 1];
                $bycat[$catid][] = (int)$r->courseid;
            }
        }
        if (empty($bycat)) {
            return [];
        }
        list($ksql, $kparams) = $DB->get_in_or_equal(array_keys($bycat), SQL_PARAMS_NAMED, 'ccn');
        $cats = $DB->get_records_select('course_categories', "id $ksql", $kparams, 'name ASC', 'id, name');
        $grouped = [];
        foreach ($cats as $cat) {
            $label = format_string($cat->name);
            $grouped[$label] = array_merge($grouped[$label] ?? [], $bycat[(int)$cat->id] ?? []);
        }
        ksort($grouped);
        $rows = [];
        foreach ($grouped as $label => $cids) {
            $cids     = array_values(array_unique($cids));
            $students = self::get_enrolled_student_ids($cids);
            $active   = self::get_active_user_ids($cids, $students, $datefrom, $dateto);
            $cohort   = self::get_cohort_progress_and_grades($cids, $students);
            $att      = self::get_attendance_rate($cids, $students, $datefrom, $dateto);
            $meta     = self::get_course_completeness_stats($cids, $datefrom, $dateto);
            $connrate = count($students) > 0 ? round((count($active) / count($students)) * 100.0, 1) : 0.0;
            $perf     = self::calculate_performance_index($connrate, $cohort['avg_progress'], $cohort['success_rate'], $att);
            $diag     = self::classify_performance($perf);
            $rows[] = [
                'entity'             => $label,
                'enrolled'           => count($students),
                'active'             => count($active),
                'conn_rate'          => $connrate,
                'progress'           => $cohort['avg_progress'],
                'completion'         => $cohort['completion_rate'],
                'success'            => $cohort['success_rate'],
                'incomplete_modules' => $meta['incomplete'],
                'perf_index'         => $perf,
                'status'             => $diag['status'],
                'status_label'       => $diag['label'],
                'badge_class'        => $diag['badge'],
            ];
        }
        return $rows;
    }

    /**
     * Returns Top N most popular/active courses based on sessions and unique learners.
     *
     * @param int[] $courseids
     * @param int $datefrom
     * @param int $dateto
     * @param int $limit
     * @return array
     */
    private static function get_popular_courses(array $courseids, int $datefrom, int $dateto, int $limit = 6): array {
        global $DB;
        if (empty($courseids)) {
            return [];
        }
        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'popc');
        $params = array_merge($cparams, ['datefrom' => $datefrom, 'dateto' => $dateto]);
        $sql = "SELECT c.id, c.fullname, COUNT(s.id) AS sessions, COUNT(DISTINCT s.userid) AS learners,
                       COALESCE(SUM(s.duration_seconds), 0) AS totaldur
                  FROM {course} c
             LEFT JOIN {local_ofppt_sessions} s
                    ON s.courseid = c.id AND s.session_start >= :datefrom AND s.session_start <= :dateto
                 WHERE c.id $csql
              GROUP BY c.id, c.fullname
              ORDER BY sessions DESC, learners DESC";
        $recs = $DB->get_records_sql($sql, $params, 0, $limit);
        $out = [];
        foreach ($recs as $r) {
            $out[] = [
                'course'   => format_string($r->fullname),
                'sessions' => (int)$r->sessions,
                'learners' => (int)$r->learners,
                'duration' => self::format_duration((int)$r->totaldur),
            ];
        }
        return $out;
    }

    /**
     * Extracts at-risk trainees (progress < 30%, eNote CC < 10/20, or zero activity) for Formateur follow-up.
     *
     * @param array $rows
     * @return array
     */
    private static function extract_at_risk_students(array $rows): array {
        $alerts = [];
        foreach ($rows as $r) {
            $reasons = [];
            if (($r['progress'] ?? 0) < 30.0) {
                $reasons[] = 'Progression < 30%';
            }
            if (($r['note_cc'] ?? null) !== null && (float)$r['note_cc'] < 10.0) {
                $reasons[] = 'CC eNote < 10/20 (' . $r['note_cc'] . ')';
            }
            if (($r['time_seconds'] ?? 0) === 0) {
                $reasons[] = 'Aucune connexion récente';
            }
            if (!empty($reasons)) {
                $alerts[] = [
                    'student' => $r['entity'],
                    'groupe'  => $r['groupe'],
                    'module'  => $r['module'],
                    'reasons' => implode(' · ', $reasons),
                ];
            }
        }
        return array_slice($alerts, 0, 15);
    }

    /**
     * Returns an empty dashboard payload.
     *
     * @return array
     */
    private static function empty_payload(): array {
        return [
            'kpis'   => [],
            'charts' => [
                'comparison'  => ['title' => get_string('chart_comparison_title', 'local_ofpptdashboard'), 'labels' => [], 'datasets' => []],
                'connections' => ['title' => get_string('chart_connections_title', 'local_ofpptdashboard'), 'labels' => [], 'datasets' => []],
                'completion'  => ['title' => get_string('chart_completion_title', 'local_ofpptdashboard'), 'labels' => [], 'data' => []],
            ],
            'table'  => ['columns' => [], 'rows' => [], 'total' => 0, 'page' => 0, 'perpage' => 20, 'totalpages' => 1],
        ];
    }
}
