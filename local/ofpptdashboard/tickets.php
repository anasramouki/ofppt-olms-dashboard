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
 * Ticket & Claims management page for local_ofpptdashboard.
 *
 * - Stagiaires & Formateurs can submit new claims/anomalies and track their own tickets.
 * - Management (Mgmt 1 EFP, Mgmt 2 DR, Mgmt 3 Central) can view scoped tickets and update status
 *   (ouvert -> en_cours -> resolu).
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_ofpptdashboard\hierarchy_manager;

require_login();
if (isguestuser()) {
    throw new require_login_exception('Guest access is not allowed.');
}

$sysctx  = context_system::instance();
$profile = hierarchy_manager::require_valid_profile((int)$USER->id, optional_param('profile', '', PARAM_ALPHANUMEXT));
$scope   = hierarchy_manager::enforce_scope((int)$USER->id, $profile, []);
$ismanager = in_array($profile, [hierarchy_manager::PROFILE_MGMT1, hierarchy_manager::PROFILE_MGMT2, hierarchy_manager::PROFILE_MGMT3], true);

$PAGE->set_context($sysctx);
$PAGE->set_url(new moodle_url('/local/ofpptdashboard/tickets.php', ['profile' => $profile]));
$PAGE->set_pagelayout('standard');
$PAGE->set_title('Réclamations & Anomalies — OFPPT');
$PAGE->set_heading('Gestion des Réclamations & Anomalies OFPPT');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $action = required_param('action', PARAM_ALPHA);

    if ($action === 'create') {
        $courseid = optional_param('courseid', 0, PARAM_INT);
        $category = required_param('category', PARAM_ALPHA);
        $severity = required_param('severity', PARAM_ALPHA);
        $desc     = trim(required_param('description', PARAM_TEXT));

        if (!in_array($category, ['technique', 'pedagogique', 'autre'], true)) {
            $category = 'autre';
        }
        if (!in_array($severity, ['mineure', 'majeure', 'critique'], true)) {
            $severity = 'mineure';
        }
        if ($courseid > 0 && !in_array($courseid, $scope['allowed_courseids'], true)) {
            $courseid = 0;
        }
        $efpid = $scope['allowed_efpids'][0] ?? 0;
        $roletype = ($profile === hierarchy_manager::PROFILE_FORMATEUR) ? 'formateur' : 'stagiaire';

        $DB->insert_record('local_ofppt_tickets', (object)[
            'userid'       => (int)$USER->id,
            'role_type'    => $roletype,
            'efp_id'       => (int)$efpid,
            'courseid'     => (int)$courseid,
            'category'     => $category,
            'severity'     => $severity,
            'status'       => 'ouvert',
            'description'  => $desc,
            'timecreated'  => time(),
            'timeresolved' => 0,
        ]);
        redirect($PAGE->url, 'Réclamation enregistrée avec succès.', null, \core\output\notification::NOTIFY_SUCCESS);
    }

    if ($action === 'updatestatus' && $ismanager) {
        $ticketid  = required_param('ticketid', PARAM_INT);
        $newstatus = required_param('status', PARAM_ALPHANUMEXT);
        if (in_array($newstatus, ['ouvert', 'en_cours', 'resolu'], true)) {
            $ticket = $DB->get_record('local_ofppt_tickets', ['id' => $ticketid], '*', MUST_EXIST);
            // Enforce scope for Mgmt 1 & Mgmt 2.
            if ($profile !== hierarchy_manager::PROFILE_MGMT3 && !empty($scope['allowed_efpids'])
                && !in_array((int)$ticket->efp_id, $scope['allowed_efpids'], true)) {
                throw new required_capability_exception($sysctx, 'local/ofpptdashboard:view' . $profile, 'noaccess', 'local_ofpptdashboard');
            }
            $ticket->status = $newstatus;
            $ticket->timeresolved = ($newstatus === 'resolu') ? time() : 0;
            $DB->update_record('local_ofppt_tickets', $ticket);
            redirect($PAGE->url, 'Statut du ticket mis à jour.', null, \core\output\notification::NOTIFY_SUCCESS);
        }
    }
}

echo $OUTPUT->header();
echo html_writer::link(
    new moodle_url('/local/ofpptdashboard/index.php', ['profile' => $profile]),
    '&larr; Retour au tableau de bord',
    ['class' => 'btn btn-outline-primary btn-sm mb-3']
);

// Submission form for Stagiaire / Formateur.
if (!$ismanager) {
    $courses = [];
    if (!empty($scope['allowed_courseids'])) {
        list($csql, $cparams) = $DB->get_in_or_equal($scope['allowed_courseids'], SQL_PARAMS_NAMED, 'tc');
        $courses = $DB->get_records_select('course', "id $csql", $cparams, 'fullname ASC', 'id, fullname');
    }
    echo '<div class="card p-4 mb-4"><h5>Signaler une réclamation ou anomalie</h5>';
    echo '<form method="post" action="' . s($PAGE->url->out(false)) . '">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="create">';
    echo '<div class="row">';
    echo '<div class="col-md-4 mb-2"><label>Module concerné</label><select name="courseid" class="form-control custom-select"><option value="0">Général / Plateforme</option>';
    foreach ($courses as $c) {
        echo '<option value="' . (int)$c->id . '">' . s(format_string($c->fullname)) . '</option>';
    }
    echo '</select></div>';
    echo '<div class="col-md-4 mb-2"><label>Catégorie</label><select name="category" class="form-control custom-select"><option value="technique">Technique</option><option value="pedagogique">Pédagogique</option><option value="autre">Autre</option></select></div>';
    echo '<div class="col-md-4 mb-2"><label>Gravité</label><select name="severity" class="form-control custom-select"><option value="mineure">Mineure</option><option value="majeure">Majeure</option><option value="critique">Critique</option></select></div>';
    echo '<div class="col-12 mb-3"><label>Description</label><textarea name="description" class="form-control" rows="2" required></textarea></div>';
    echo '</div><button type="submit" class="btn btn-primary btn-sm">Soumettre la réclamation</button></form></div>';
}

// List scoped tickets.
$where = ['1 = 1'];
$params = [];
if (!$ismanager) {
    $where[] = 't.userid = :uid';
    $params['uid'] = (int)$USER->id;
} else if ($profile !== hierarchy_manager::PROFILE_MGMT3 && !empty($scope['allowed_efpids'])) {
    list($esql, $eparams) = $DB->get_in_or_equal($scope['allowed_efpids'], SQL_PARAMS_NAMED, 'te');
    $where[] = "t.efp_id $esql";
    $params = array_merge($params, $eparams);
}

$sql = "SELECT t.*, u.firstname, u.lastname, c.fullname AS coursename
          FROM {local_ofppt_tickets} t
     LEFT JOIN {user} u ON u.id = t.userid
     LEFT JOIN {course} c ON c.id = t.courseid
         WHERE " . implode(' AND ', $where) . "
      ORDER BY t.timecreated DESC";
$tickets = $DB->get_records_sql($sql, $params, 0, 100);

echo '<div class="card p-3"><h5>Liste des tickets (' . count($tickets) . ')</h5><div class="table-responsive">';
echo '<table class="table table-sm table-striped"><thead><tr><th>Date</th><th>Auteur</th><th>Rôle</th><th>Module</th><th>Catégorie</th><th>Gravité</th><th>Description</th><th>Statut</th>';
if ($ismanager) {
    echo '<th>Traitement</th>';
}
echo '</tr></thead><tbody>';
foreach ($tickets as $t) {
    echo '<tr>';
    echo '<td>' . userdate((int)$t->timecreated, '%d/%m/%Y') . '</td>';
    echo '<td>' . s(fullname($t)) . '</td>';
    echo '<td>' . s($t->role_type) . '</td>';
    echo '<td>' . s($t->coursename ? format_string($t->coursename) : 'Plateforme') . '</td>';
    echo '<td>' . s($t->category) . '</td>';
    echo '<td>' . s($t->severity) . '</td>';
    echo '<td>' . s($t->description) . '</td>';
    echo '<td><span class="badge badge-secondary">' . s($t->status) . '</span></td>';
    if ($ismanager) {
        echo '<td><form method="post" class="form-inline" action="' . s($PAGE->url->out(false)) . '">';
        echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
        echo '<input type="hidden" name="action" value="updatestatus">';
        echo '<input type="hidden" name="ticketid" value="' . (int)$t->id . '">';
        echo '<select name="status" class="form-control form-control-sm mr-1">';
        foreach (['ouvert', 'en_cours', 'resolu'] as $st) {
            echo '<option value="' . $st . '"' . ($t->status === $st ? ' selected' : '') . '>' . $st . '</option>';
        }
        echo '</select><button type="submit" class="btn btn-sm btn-success">OK</button></form></td>';
    }
    echo '</tr>';
}
echo '</tbody></table></div></div>';
echo $OUTPUT->footer();
