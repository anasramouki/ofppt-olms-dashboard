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
 * English fallback language strings for local_ofpptdashboard.
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'OFPPT Dashboard';
$string['dashboardtitle'] = 'OFPPT Multi-Level Monitoring Dashboard';
$string['dashboardsubtitle'] = 'Office de la Formation Professionnelle et de la Promotion du Travail';
$string['cachedef_kpicache'] = 'Pre-calculated OFPPT KPI cache';
$string['ofpptdashboard:viewstagiaire'] = 'View Trainee dashboard';
$string['ofpptdashboard:viewformateur'] = 'View Trainer dashboard';
$string['ofpptdashboard:viewmgmt1'] = 'View Management Level 1 (EFP / Complex) dashboard';
$string['ofpptdashboard:viewmgmt2'] = 'View Management Level 2 (Regional Directorate) dashboard';
$string['ofpptdashboard:viewmgmt3'] = 'View Management Level 3 (Central Administration) dashboard';
$string['ofpptdashboard:export'] = 'Export OFPPT dashboard data (Excel / PDF)';
$string['ofpptdashboard:manageadmin'] = 'Manage OFPPT roles, course completeness, and referentials';
$string['task_aggregate_kpis'] = 'Nightly OFPPT session aggregation and KPI pre-calculation';
$string['profile_stagiaire'] = 'Trainee';
$string['profile_formateur'] = 'Trainer';
$string['profile_mgmt1'] = 'Management L1 — Complex / EFP Director';
$string['profile_mgmt2'] = 'Management L2 — Regional Directorate';
$string['profile_mgmt3'] = 'Management L3 — Central Administration';
$string['selectprofile'] = 'Active profile';
$string['noaccess'] = 'You do not have permission to access the OFPPT dashboard.';
$string['invalidprofile'] = 'Requested profile is not authorized.';
$string['filters_title'] = 'Monitoring Filters';
$string['filter_dr'] = 'Regional Directorate (DR)';
$string['filter_efp'] = 'Complex / CMC / EFP';
$string['filter_secteur'] = 'Sector';
$string['filter_filiere'] = 'Track (Filière)';
$string['filter_module'] = 'Module';
$string['filter_groupe'] = 'Group';
$string['filter_formateur'] = 'Trainer';
$string['filter_stagiaire'] = 'Trainee';
$string['filter_datefrom'] = 'Start date';
$string['filter_dateto'] = 'End date';
$string['filter_status'] = 'Status';
$string['filter_all'] = 'All';
$string['filter_locked'] = 'Locked by your access scope';
$string['filter_apply'] = 'Apply';
$string['filter_reset'] = 'Reset';
$string['status_all'] = 'All statuses';
$string['status_acheve'] = 'Completed';
$string['status_en_cours'] = 'In progress';
$string['status_non_commence'] = 'Not started';
$string['status_en_difficulte'] = 'At risk';
$string['perf_performant'] = 'High performing';
$string['perf_surveiller'] = 'Watchlist';
$string['perf_difficulte'] = 'At risk';
$string['kpi_modules_assigned'] = 'Assigned modules';
$string['kpi_modules_completed'] = 'Completed modules';
$string['kpi_avg_progress'] = 'Average progress';
$string['kpi_grade_avg'] = 'Average grade (Min / Max)';
$string['kpi_group_grade_avg'] = 'Group average grade';
$string['kpi_time_spent'] = 'Time on platform';
$string['kpi_avg_session'] = 'Average session duration';
$string['kpi_resource_consultation'] = 'Resource consultation';
$string['kpi_my_tickets'] = 'My claims';
$string['kpi_active_vs_enrolled'] = 'Active / enrolled trainees';
$string['kpi_group_progress'] = 'Average group progress';
$string['kpi_attendance_rate'] = 'Platform attendance rate';
$string['kpi_success_rate'] = 'Average pass rate';
$string['kpi_trainer_tickets'] = 'Trainer claim rate';
$string['kpi_completion_rate'] = 'Module completion rate';
$string['kpi_trainee_conn_rate'] = 'Trainee connection rate';
$string['kpi_trainer_conn_rate'] = 'Trainer connection rate';
$string['kpi_pedagogical_resources'] = 'Pedagogical resources';
$string['kpi_incidents_rate'] = 'Incidents / anomalies rate';
$string['kpi_perf_index'] = 'EFP Performance Index';
$string['kpi_perf_index_formula'] = '25% Connection + 25% Progress + 30% Success + 20% Attendance';
$string['kpi_active_users'] = 'Active trainees & trainers';
$string['kpi_incomplete_modules'] = 'Incomplete modules / tracks';
$string['kpi_anomalies_count'] = 'Anomalies (Tech / Peda)';
$string['kpi_content_renewal'] = 'Content renewal rate';
$string['kpi_efp_status'] = 'Performing vs At-risk EFPs';
$string['kpi_national_conn_time'] = 'Avg connection time (Trainee / Trainer)';
$string['kpi_critical_incidents'] = 'Critical incidents rate';
$string['kpi_total_modules'] = 'Available modules';
$string['kpi_filieres_completeness'] = 'Complete vs incomplete tracks';
$string['kpi_referentiels_published'] = 'Published guides & referentials';
$string['chart_comparison_title'] = 'Indicator comparison';
$string['chart_connections_title'] = 'Connection trend';
$string['chart_completion_title'] = 'Completion breakdown';
$string['chart_no_data'] = 'No data available for the selected filters.';
$string['table_title'] = 'Detailed breakdown';
$string['table_search'] = 'Search...';
$string['table_no_records'] = 'No records found.';
$string['table_showing'] = 'Showing {$a->start} to {$a->end} of {$a->total} entries';
$string['table_prev'] = 'Previous';
$string['table_next'] = 'Next';
$string['export_excel'] = 'Export Excel';
$string['export_pdf'] = 'Export PDF';
$string['export_sheet_summary'] = 'KPI Summary';
$string['export_sheet_details'] = 'Detailed Data';
$string['export_generated_on'] = 'Generated on';
$string['export_applied_filters'] = 'Applied filters';
$string['export_institution'] = 'OFPPT — Office de la Formation Professionnelle et de la Promotion du Travail';
$string['export_report_title'] = 'Monitoring Report — {$a}';
$string['export_kpi_col'] = 'Indicator';
$string['export_val_col'] = 'Value';
$string['export_detail_col'] = 'Detail / Scope';
$string['export_page'] = 'Page {$a->page} / {$a->total}';
$string['admin_link'] = 'OFPPT Administration';
$string['admin_title'] = 'OFPPT Dashboard Administration';
$string['admin_back'] = 'Back to dashboard';
$string['admin_tab_roles'] = 'Management Role Assignments';
$string['admin_tab_coursemeta'] = 'Module Completeness';
$string['admin_tab_referentiels'] = 'Guides & Referentials';
$string['admin_assign_role'] = 'Assign role';
$string['admin_user'] = 'User';
$string['admin_role'] = 'Role';
$string['admin_context_category'] = 'Target category (DR / EFP / Sector)';
$string['admin_role_assigned'] = 'Role assigned successfully.';
$string['admin_meta_saved'] = 'Course metadata saved.';
$string['admin_ref_saved'] = 'Referential saved successfully.';
$string['admin_ref_deleted'] = 'Referential deleted.';
$string['admin_has_programme'] = 'Programme';
$string['admin_has_guide'] = 'Guide';
$string['admin_has_evaluations'] = 'Evaluations';
$string['admin_is_complete'] = 'Complete';
$string['admin_save'] = 'Save';
$string['admin_add_ref'] = 'Add referential';
$string['admin_doc_type'] = 'Document type';
$string['admin_doc_title'] = 'Title';
$string['admin_doc_version'] = 'Version';
$string['doctype_programme_formation'] = 'Training programme';
$string['doctype_guide_structurant'] = 'Structuring guide';
$string['doctype_referentiel'] = 'Referential';
$string['loading'] = 'Loading data...';
$string['privacy:metadata:sessions'] = 'Aggregated platform activity sessions.';
$string['privacy:metadata:sessions:userid'] = 'Moodle user ID.';
$string['privacy:metadata:sessions:courseid'] = 'Course module ID.';
$string['privacy:metadata:sessions:session_start'] = 'Session start timestamp.';
$string['privacy:metadata:sessions:session_end'] = 'Session end timestamp.';
$string['privacy:metadata:sessions:duration_seconds'] = 'Session duration in seconds.';
$string['privacy:metadata:tickets'] = 'Support claims and anomalies submitted by users.';
$string['privacy:metadata:tickets:userid'] = 'Ticket author user ID.';
$string['privacy:metadata:tickets:role_type'] = 'Author role type.';
$string['privacy:metadata:tickets:category'] = 'Ticket category.';
$string['privacy:metadata:tickets:description'] = 'Ticket description.';
$string['privacy:metadata:tickets:status'] = 'Ticket status.';
$string['privacy:metadata:enote'] = 'Official student grades synced from eNote.';
$string['privacy:metadata:enote:userid'] = 'Trainee user ID.';
$string['privacy:metadata:enote:matricule'] = 'eNote student matricule.';
$string['privacy:metadata:enote:note_cc'] = 'Continuous assessment grade.';
$string['privacy:metadata:enote:note_efm'] = 'End-of-module exam grade.';
$string['privacy:metadata:enote:note_finale'] = 'Final official grade.';
