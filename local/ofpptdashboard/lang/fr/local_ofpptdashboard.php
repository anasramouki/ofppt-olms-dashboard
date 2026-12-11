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
 * French language strings for local_ofpptdashboard.
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'Tableau de bord OFPPT';
$string['dashboardtitle'] = 'Tableau de bord de pilotage OFPPT';
$string['dashboardsubtitle'] = 'Office de la Formation Professionnelle et de la Promotion du Travail — Suivi multi-niveaux';
$string['cachedef_kpicache'] = 'Cache des indicateurs KPI pré-calculés OFPPT';

// Capabilities.
$string['ofpptdashboard:viewstagiaire'] = 'Consulter le tableau de bord Stagiaire';
$string['ofpptdashboard:viewformateur'] = 'Consulter le tableau de bord Formateur';
$string['ofpptdashboard:viewmgmt1'] = 'Consulter le tableau de bord Management Niveau 1 (Complexe / EFP)';
$string['ofpptdashboard:viewmgmt2'] = 'Consulter le tableau de bord Management Niveau 2 (Direction Régionale)';
$string['ofpptdashboard:viewmgmt3'] = 'Consulter le tableau de bord Management Niveau 3 (Administration Centrale)';
$string['ofpptdashboard:export'] = 'Exporter les données du tableau de bord (Excel / PDF)';
$string['ofpptdashboard:manageadmin'] = 'Administrer les rôles management, la complétude des modules et les référentiels';

// Scheduled task.
$string['task_aggregate_kpis'] = 'Agrégation nocturne des sessions et pré-calcul des KPIs OFPPT';

// Profiles.
$string['profile_stagiaire'] = 'Stagiaire';
$string['profile_formateur'] = 'Formateur';
$string['profile_mgmt1'] = 'Management Niv. 1 — Directeur Complexe / EFP';
$string['profile_mgmt2'] = 'Management Niv. 2 — Direction Régionale (DR / SCQ)';
$string['profile_mgmt3'] = 'Management Niv. 3 — Administration Centrale';
$string['selectprofile'] = 'Profil affiché';
$string['noaccess'] = 'Vous ne disposez pas des droits nécessaires pour accéder au tableau de bord OFPPT.';
$string['invalidprofile'] = 'Profil demandé non autorisé.';

// Cascading filters.
$string['filters_title'] = 'Filtres de pilotage';
$string['filter_dr'] = 'Direction Régionale (DR)';
$string['filter_efp'] = 'Complexe / CMC / EFP';
$string['filter_secteur'] = 'Secteur';
$string['filter_filiere'] = 'Filière';
$string['filter_module'] = 'Module';
$string['filter_groupe'] = 'Groupe';
$string['filter_formateur'] = 'Formateur';
$string['filter_stagiaire'] = 'Stagiaire';
$string['filter_datefrom'] = 'Date début';
$string['filter_dateto'] = 'Date fin';
$string['filter_status'] = 'Statut';
$string['filter_all'] = 'Tous';
$string['filter_locked'] = 'Verrouillé selon votre périmètre';
$string['filter_apply'] = 'Appliquer';
$string['filter_reset'] = 'Réinitialiser';

// Statuses.
$string['status_all'] = 'Tous les statuts';
$string['status_acheve'] = 'Achevé';
$string['status_en_cours'] = 'En cours';
$string['status_non_commence'] = 'Non commencé';
$string['status_en_difficulte'] = 'En difficulté';

// Performance badges.
$string['perf_performant'] = 'Performant';
$string['perf_surveiller'] = 'À surveiller';
$string['perf_difficulte'] = 'En difficulté';

// KPI labels - Profil 1 Stagiaire.
$string['kpi_modules_assigned'] = 'Modules assignés';
$string['kpi_modules_completed'] = 'Modules terminés';
$string['kpi_avg_progress'] = 'Avancement moyen';
$string['kpi_grade_avg'] = 'Note moyenne (Min / Max)';
$string['kpi_group_grade_avg'] = 'Moyenne du groupe';
$string['kpi_time_spent'] = 'Temps sur la plateforme';
$string['kpi_avg_session'] = 'Durée moyenne / session';
$string['kpi_resource_consultation'] = 'Consultation supports';
$string['kpi_my_tickets'] = 'Mes réclamations';

// KPI labels - Profil 2 Formateur.
$string['kpi_active_vs_enrolled'] = 'Stagiaires actifs / inscrits';
$string['kpi_group_progress'] = 'Avancement moyen des groupes';
$string['kpi_attendance_rate'] = 'Taux d\'assiduité plateforme';
$string['kpi_success_rate'] = 'Taux de réussite moyen';
$string['kpi_trainer_tickets'] = 'Taux réclamations formateurs';

// KPI labels - Profil 3 Mgmt 1.
$string['kpi_completion_rate'] = 'Taux d\'achèvement modules';
$string['kpi_trainee_conn_rate'] = 'Taux connexion stagiaires';
$string['kpi_trainer_conn_rate'] = 'Taux connexion formateurs';
$string['kpi_pedagogical_resources'] = 'Ressources pédagogiques';
$string['kpi_incidents_rate'] = 'Taux d\'incidents / anomalies';
$string['kpi_perf_index'] = 'Indice de performance EFP';
$string['kpi_perf_index_formula'] = '25% Connexion + 25% Progression + 30% Réussite + 20% Assiduité';

// KPI labels - Profil 4 Mgmt 2.
$string['kpi_active_users'] = 'Stagiaires & Formateurs actifs';
$string['kpi_incomplete_modules'] = 'Modules / Filières incomplets';
$string['kpi_anomalies_count'] = 'Anomalies (Tech / Péda)';
$string['kpi_content_renewal'] = 'Taux d\'actualisation contenus';
$string['kpi_efp_status'] = 'EFP Performants vs Difficulté';

// KPI labels - Profil 5 Mgmt 3.
$string['kpi_national_conn_time'] = 'Temps moy. connexion (Stag / Form)';
$string['kpi_critical_incidents'] = 'Taux incidents critiques';
$string['kpi_total_modules'] = 'Modules disponibles';
$string['kpi_filieres_completeness'] = 'Filières complètes vs incomplètes';
$string['kpi_referentiels_published'] = 'Guides & Référentiels publiés';

// Charts.
$string['chart_comparison_title'] = 'Comparaison des indicateurs';
$string['chart_connections_title'] = 'Évolution des connexions';
$string['chart_completion_title'] = 'Répartition de l\'achèvement';
$string['chart_no_data'] = 'Aucune donnée disponible pour les filtres sélectionnés.';

// Table.
$string['table_title'] = 'Vue détaillée';
$string['table_search'] = 'Rechercher...';
$string['table_no_records'] = 'Aucun enregistrement trouvé.';
$string['table_showing'] = 'Affichage de {$a->start} à {$a->end} sur {$a->total} entrées';
$string['table_prev'] = 'Précédent';
$string['table_next'] = 'Suivant';

// Exports.
$string['export_excel'] = 'Exporter Excel';
$string['export_pdf'] = 'Exporter PDF';
$string['export_sheet_summary'] = 'Synthèse KPI';
$string['export_sheet_details'] = 'Données Détaillées';
$string['export_generated_on'] = 'Date d\'édition';
$string['export_applied_filters'] = 'Filtres appliqués';
$string['export_institution'] = 'OFPPT — Office de la Formation Professionnelle et de la Promotion du Travail';
$string['export_report_title'] = 'Rapport de Pilotage — {$a}';
$string['export_kpi_col'] = 'Indicateur';
$string['export_val_col'] = 'Valeur';
$string['export_detail_col'] = 'Détail / Périmètre';
$string['export_page'] = 'Page {$a->page} / {$a->total}';

// Administration (Mgmt 3).
$string['admin_link'] = 'Administration OFPPT';
$string['admin_title'] = 'Administration du tableau de bord OFPPT';
$string['admin_back'] = 'Retour au tableau de bord';
$string['admin_tab_roles'] = 'Affectation des rôles Management';
$string['admin_tab_coursemeta'] = 'Complétude des modules';
$string['admin_tab_referentiels'] = 'Guides & Référentiels';
$string['admin_assign_role'] = 'Affecter le rôle';
$string['admin_user'] = 'Utilisateur';
$string['admin_role'] = 'Rôle';
$string['admin_context_category'] = 'Catégorie cible (DR / EFP / Secteur)';
$string['admin_role_assigned'] = 'Rôle affecté avec succès.';
$string['admin_meta_saved'] = 'Métadonnées du module enregistrées.';
$string['admin_ref_saved'] = 'Référentiel enregistré avec succès.';
$string['admin_ref_deleted'] = 'Référentiel supprimé.';
$string['admin_has_programme'] = 'Programme';
$string['admin_has_guide'] = 'Guide';
$string['admin_has_evaluations'] = 'Évaluations';
$string['admin_is_complete'] = 'Complet';
$string['admin_save'] = 'Enregistrer';
$string['admin_add_ref'] = 'Ajouter un référentiel';
$string['admin_doc_type'] = 'Type de document';
$string['admin_doc_title'] = 'Titre';
$string['admin_doc_version'] = 'Version';
$string['doctype_programme_formation'] = 'Programme de formation';
$string['doctype_guide_structurant'] = 'Guide structurant';
$string['doctype_referentiel'] = 'Référentiel';
$string['loading'] = 'Chargement des données...';

// Privacy API (Loi 09-08 CNDP).
$string['privacy:metadata:sessions'] = 'Sessions d\'activité calculées pour le suivi du temps passé sur la plateforme.';
$string['privacy:metadata:sessions:userid'] = 'Identifiant de l\'utilisateur Moodle.';
$string['privacy:metadata:sessions:courseid'] = 'Identifiant du module consulté.';
$string['privacy:metadata:sessions:session_start'] = 'Horodatage de début de session.';
$string['privacy:metadata:sessions:session_end'] = 'Horodatage de fin de session.';
$string['privacy:metadata:sessions:duration_seconds'] = 'Durée de la session en secondes.';
$string['privacy:metadata:tickets'] = 'Réclamations et anomalies signalées par les utilisateurs.';
$string['privacy:metadata:tickets:userid'] = 'Auteur de la réclamation.';
$string['privacy:metadata:tickets:role_type'] = 'Profil de l\'auteur (stagiaire ou formateur).';
$string['privacy:metadata:tickets:category'] = 'Catégorie de la réclamation.';
$string['privacy:metadata:tickets:description'] = 'Contenu descriptif de la réclamation.';
$string['privacy:metadata:tickets:status'] = 'Statut de traitement du ticket.';
$string['privacy:metadata:enote'] = 'Notes officielles synchronisées depuis la plateforme eNote OFPPT.';
$string['privacy:metadata:enote:userid'] = 'Identifiant du stagiaire.';
$string['privacy:metadata:enote:matricule'] = 'Matricule CEF eNote du stagiaire.';
$string['privacy:metadata:enote:note_cc'] = 'Note de contrôle continu.';
$string['privacy:metadata:enote:note_efm'] = 'Note d\'examen de fin de module.';
$string['privacy:metadata:enote:note_finale'] = 'Note finale officielle.';
