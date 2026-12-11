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
 * Integrated Management Niveau 3 Administration Interface.
 *
 * Allows central administrators (DF, DRIF, DOSI, SCQ Central) to:
 * 1. Assign management roles (DR, EFP, Formateur) in category contexts.
 * 2. Manage module completeness metadata (local_ofppt_course_meta).
 * 3. Manage training programmes, structuring guides & referentials (local_ofppt_referentiels).
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/user/lib.php');

use local_ofpptdashboard\system_monitor;

require_login();
if (isguestuser()) {
    throw new require_login_exception('Guest access is not allowed.');
}
$sysctx = context_system::instance();
require_capability('local/ofpptdashboard:manageadmin', $sysctx);

$tab    = optional_param('tab', 'roles', PARAM_ALPHA);
$action = optional_param('action', '', PARAM_ALPHA);

$PAGE->set_context($sysctx);
$PAGE->set_url(new moodle_url('/local/ofpptdashboard/admin.php', ['tab' => $tab]));
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('admin_title', 'local_ofpptdashboard'));
$PAGE->set_heading(get_string('admin_title', 'local_ofpptdashboard'));

// Handle POST actions securely with strict sesskey validation.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    if ($action === 'createuser') {
        $username  = core_text::strtolower(trim(required_param('username', PARAM_USERNAME)));
        $firstname = trim(required_param('firstname', PARAM_TEXT));
        $lastname  = trim(required_param('lastname', PARAM_TEXT));
        $email     = trim(required_param('email', PARAM_EMAIL));
        $password  = required_param('password', PARAM_RAW);
        $roleid    = optional_param('roleid', 0, PARAM_INT);
        $catid     = optional_param('categoryid', 0, PARAM_INT);

        $newuser = (object)[
            'auth'        => 'manual',
            'confirmed'   => 1,
            'mnethostid'  => $CFG->mnet_localhost_id,
            'username'    => $username,
            'password'    => $password,
            'firstname'   => $firstname,
            'lastname'    => $lastname,
            'email'       => $email,
        ];
        $newuid = user_create_user($newuser, true, false);
        if ($roleid > 0) {
            $targetctx = ($catid > 0) ? context_coursecat::instance($catid) : $sysctx;
            $assignable = get_assignable_roles($targetctx);
            if (is_siteadmin() || array_key_exists($roleid, $assignable)) {
                role_assign($roleid, $newuid, $targetctx->id);
            }
        }
        redirect(new moodle_url('/local/ofpptdashboard/admin.php', ['tab' => 'roles']),
            'Utilisateur créé et rôle affecté avec succès.', null, \core\output\notification::NOTIFY_SUCCESS);
    }

    if ($action === 'assignrole') {
        $userid = required_param('userid', PARAM_INT);
        $roleid = required_param('roleid', PARAM_INT);
        $catid  = required_param('categoryid', PARAM_INT);
        $targetctx = ($catid > 0) ? context_coursecat::instance($catid) : $sysctx;
        $assignable = get_assignable_roles($targetctx);
        if (!is_siteadmin() && !array_key_exists($roleid, $assignable)) {
            throw new required_capability_exception($targetctx, 'moodle/role:assign', 'nopermissions', '');
        }
        role_assign($roleid, $userid, $targetctx->id);
        redirect($PAGE->url, get_string('admin_role_assigned', 'local_ofpptdashboard'), null, \core\output\notification::NOTIFY_SUCCESS);
    }

    if ($action === 'savemeta') {
        $courseid   = required_param('courseid', PARAM_INT);
        $hasprog    = optional_param('has_programme', 0, PARAM_INT) ? 1 : 0;
        $hasguide   = optional_param('has_guide', 0, PARAM_INT) ? 1 : 0;
        $hasevals   = optional_param('has_evaluations', 0, PARAM_INT) ? 1 : 0;
        $iscomplete = ($hasprog && $hasguide && $hasevals) ? 1 : (optional_param('is_complete', 0, PARAM_INT) ? 1 : 0);

        $existing = $DB->get_record('local_ofppt_course_meta', ['courseid' => $courseid]);
        $record = (object)[
            'courseid'            => $courseid,
            'has_programme'       => $hasprog,
            'has_guide'           => $hasguide,
            'has_evaluations'     => $hasevals,
            'is_complete'         => $iscomplete,
            'last_content_update' => time(),
        ];
        if ($existing) {
            $record->id = $existing->id;
            $DB->update_record('local_ofppt_course_meta', $record);
        } else {
            $DB->insert_record('local_ofppt_course_meta', $record);
        }
        redirect(new moodle_url('/local/ofpptdashboard/admin.php', ['tab' => 'meta']),
            get_string('admin_meta_saved', 'local_ofpptdashboard'), null, \core\output\notification::NOTIFY_SUCCESS);
    }

    if ($action === 'addref') {
        $DB->insert_record('local_ofppt_referentiels', (object)[
            'secteur_id'    => required_param('secteur_id', PARAM_INT),
            'filiere_id'    => optional_param('filiere_id', 0, PARAM_INT),
            'doc_type'      => required_param('doc_type', PARAM_ALPHANUMEXT),
            'title'         => required_param('title', PARAM_TEXT),
            'version'       => optional_param('version', '1.0', PARAM_TEXT),
            'timepublished' => time(),
        ]);
        redirect(new moodle_url('/local/ofpptdashboard/admin.php', ['tab' => 'referentiels']),
            get_string('admin_ref_saved', 'local_ofpptdashboard'), null, \core\output\notification::NOTIFY_SUCCESS);
    }

    if ($action === 'delref') {
        $refid = required_param('refid', PARAM_INT);
        $DB->delete_records('local_ofppt_referentiels', ['id' => $refid]);
        redirect(new moodle_url('/local/ofpptdashboard/admin.php', ['tab' => 'referentiels']),
            get_string('admin_ref_deleted', 'local_ofpptdashboard'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
}

echo $OUTPUT->header();

$backurl = new moodle_url('/local/ofpptdashboard/index.php');
echo html_writer::div(
    html_writer::link($backurl, '&larr; ' . get_string('admin_back', 'local_ofpptdashboard'), ['class' => 'btn btn-outline-primary mb-3']),
    'd-flex justify-content-between align-items-center'
);

// Navigation tabs.
$tabs = [
    new tabobject('roles', new moodle_url('/local/ofpptdashboard/admin.php', ['tab' => 'roles']),
        get_string('admin_tab_roles', 'local_ofpptdashboard')),
    new tabobject('meta', new moodle_url('/local/ofpptdashboard/admin.php', ['tab' => 'meta']),
        get_string('admin_tab_coursemeta', 'local_ofpptdashboard')),
    new tabobject('referentiels', new moodle_url('/local/ofpptdashboard/admin.php', ['tab' => 'referentiels']),
        get_string('admin_tab_referentiels', 'local_ofpptdashboard')),
    new tabobject('system', new moodle_url('/local/ofpptdashboard/admin.php', ['tab' => 'system']),
        'Surveillance Système & Journaux'),
];
echo $OUTPUT->tabtree($tabs, $tab);

if ($tab === 'system') {
    $health = system_monitor::get_health_snapshot();
    $logs   = system_monitor::get_recent_activity_logs(25);
    echo '<div class="row mt-3">';
    $cards = [
        ['Charge CPU (1m)', $health['load_1m'], 'Serveur Ubuntu / PHP ' . $health['php_version']],
        ['Mémoire PHP', $health['memory_mb'] . ' MB', 'Limite: ' . $health['memory_limit']],
        ['Latence Base DB', $health['db_latency_ms'] . ' ms', 'Temps de réponse SQL'],
        ['Utilisateurs en ligne', $health['online_users'], 'Actifs (15 dernières min)'],
        ['Échecs connexion (24h)', $health['failed_logins24'], 'Statut sécurité: ' . strtoupper($health['security_status'])],
        ['Dernière synchro eNote', $health['last_enote_sync'], 'Cron sessions: ' . $health['last_cron_sync']],
    ];
    foreach ($cards as $c) {
        echo '<div class="col-md-4 mb-3"><div class="card p-3 border-left-primary"><div class="small text-muted text-uppercase font-weight-bold">'
            . s($c[0]) . '</div><div class="h4 font-weight-bold text-primary mb-1">' . s((string)$c[1])
            . '</div><div class="small text-muted">' . s($c[2]) . '</div></div></div>';
    }
    echo '</div>';
    echo '<div class="card p-3 mt-2"><h5>Journaux d\'activité & sécurité récents</h5><div class="table-responsive"><table class="table table-sm table-striped">';
    echo '<thead><tr><th>Date/Heure</th><th>Utilisateur</th><th>Événement</th><th>Action</th><th>IP</th></tr></thead><tbody>';
    foreach ($logs as $lg) {
        $cls = $lg['is_alert'] ? ' class="table-danger"' : '';
        echo '<tr' . $cls . '><td>' . $lg['time'] . '</td><td>' . $lg['user'] . '</td><td><code>' . $lg['event']
            . '</code></td><td>' . $lg['action'] . '</td><td>' . $lg['ip'] . '</td></tr>';
    }
    echo '</tbody></table></div></div>';

} else if ($tab === 'roles') {
    $users = $DB->get_records_select('user', 'deleted = 0 AND suspended = 0 AND id > 1', null, 'lastname ASC', 'id, firstname, lastname, email', 0, 300);
    $roles = $DB->get_records('role', null, 'sortorder ASC', 'id, name, shortname');
    $cats  = $DB->get_records('course_categories', null, 'depth ASC, name ASC', 'id, name, depth');

    echo '<div class="card p-4 mt-3">';
    echo '<h4>' . s(get_string('admin_tab_roles', 'local_ofpptdashboard')) . '</h4>';
    echo '<form method="post" action="' . s($PAGE->url->out(false)) . '">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="assignrole">';

    echo '<div class="form-row row">';
    echo '<div class="col-md-4 mb-3"><label>' . s(get_string('admin_user', 'local_ofpptdashboard')) . '</label><select name="userid" class="form-control custom-select" required>';
    foreach ($users as $u) {
        echo '<option value="' . (int)$u->id . '">' . s(fullname($u) . ' (' . $u->email . ')') . '</option>';
    }
    echo '</select></div>';

    echo '<div class="col-md-4 mb-3"><label>' . s(get_string('admin_role', 'local_ofpptdashboard')) . '</label><select name="roleid" class="form-control custom-select" required>';
    foreach ($roles as $r) {
        $rname = $r->name !== '' ? format_string($r->name) : $r->shortname;
        echo '<option value="' . (int)$r->id . '">' . s($rname . ' [' . $r->shortname . ']') . '</option>';
    }
    echo '</select></div>';

    echo '<div class="col-md-4 mb-3"><label>' . s(get_string('admin_context_category', 'local_ofpptdashboard')) . '</label><select name="categoryid" class="form-control custom-select">';
    echo '<option value="0">Niveau Système (National)</option>';
    foreach ($cats as $c) {
        echo '<option value="' . (int)$c->id . '">' . str_repeat('— ', max(0, (int)$c->depth - 1)) . s(format_string($c->name)) . '</option>';
    }
    echo '</select></div>';
    echo '</div>';

    echo '<button type="submit" class="btn btn-primary">' . s(get_string('admin_assign_role', 'local_ofpptdashboard')) . '</button>';
    echo '</form></div>';

    // User creation form (Cahier des Charges: gestion des utilisateurs).
    echo '<div class="card p-4 mt-4">';
    echo '<h4>Créer un compte utilisateur OLMS</h4>';
    echo '<form method="post" action="' . s($PAGE->url->out(false)) . '">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="createuser">';
    echo '<div class="form-row row">';
    echo '<div class="col-md-4 mb-2"><label>Identifiant</label><input type="text" name="username" class="form-control" required></div>';
    echo '<div class="col-md-4 mb-2"><label>Prénom</label><input type="text" name="firstname" class="form-control" required></div>';
    echo '<div class="col-md-4 mb-2"><label>Nom</label><input type="text" name="lastname" class="form-control" required></div>';
    echo '<div class="col-md-4 mb-2"><label>Email</label><input type="email" name="email" class="form-control" required></div>';
    echo '<div class="col-md-4 mb-2"><label>Mot de passe initial</label><input type="password" name="password" class="form-control" required></div>';
    echo '<div class="col-md-4 mb-2"><label>Rôle initial</label><select name="roleid" class="form-control custom-select"><option value="0">--</option>';
    foreach ($roles as $r) {
        $rname = $r->name !== '' ? format_string($r->name) : $r->shortname;
        echo '<option value="' . (int)$r->id . '">' . s($rname) . '</option>';
    }
    echo '</select></div></div>';
    echo '<button type="submit" class="btn btn-success mt-2">Créer le compte</button>';
    echo '</form></div>';

} else if ($tab === 'meta') {
    $sql = "SELECT c.id, c.fullname, c.shortname,
                   COALESCE(m.has_programme, 0) AS has_programme,
                   COALESCE(m.has_guide, 0) AS has_guide,
                   COALESCE(m.has_evaluations, 0) AS has_evaluations,
                   COALESCE(m.is_complete, 0) AS is_complete,
                   COALESCE(m.last_content_update, 0) AS last_content_update
              FROM {course} c
         LEFT JOIN {local_ofppt_course_meta} m ON m.courseid = c.id
             WHERE c.id <> :siteid
          ORDER BY c.fullname ASC";
    $courses = $DB->get_records_sql($sql, ['siteid' => SITEID], 0, 200);

    echo '<div class="card p-3 mt-3"><div class="table-responsive">';
    echo '<table class="table table-striped table-sm">';
    echo '<thead><tr><th>Module</th><th>' . s(get_string('admin_has_programme', 'local_ofpptdashboard')) . '</th><th>'
        . s(get_string('admin_has_guide', 'local_ofpptdashboard')) . '</th><th>'
        . s(get_string('admin_has_evaluations', 'local_ofpptdashboard')) . '</th><th>'
        . s(get_string('admin_is_complete', 'local_ofpptdashboard')) . '</th><th>Action</th></tr></thead><tbody>';

    foreach ($courses as $c) {
        echo '<tr><form method="post" action="' . s((new moodle_url('/local/ofpptdashboard/admin.php', ['tab' => 'meta']))->out(false)) . '">';
        echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
        echo '<input type="hidden" name="action" value="savemeta">';
        echo '<input type="hidden" name="courseid" value="' . (int)$c->id . '">';
        echo '<td>' . s(format_string($c->fullname)) . '</td>';
        echo '<td><input type="checkbox" name="has_programme" value="1"' . ($c->has_programme ? ' checked' : '') . '></td>';
        echo '<td><input type="checkbox" name="has_guide" value="1"' . ($c->has_guide ? ' checked' : '') . '></td>';
        echo '<td><input type="checkbox" name="has_evaluations" value="1"' . ($c->has_evaluations ? ' checked' : '') . '></td>';
        echo '<td><input type="checkbox" name="is_complete" value="1"' . ($c->is_complete ? ' checked' : '') . '></td>';
        echo '<td><button type="submit" class="btn btn-sm btn-primary">' . s(get_string('admin_save', 'local_ofpptdashboard')) . '</button></td>';
        echo '</form></tr>';
    }
    echo '</tbody></table></div></div>';

} else {
    // Tab: Referentiels.
    $secteurs = $DB->get_records('course_categories', ['depth' => 3], 'name ASC', 'id, name');
    $filieres = $DB->get_records('course_categories', ['depth' => 4], 'name ASC', 'id, name');
    $refs     = $DB->get_records('local_ofppt_referentiels', null, 'timepublished DESC', '*', 0, 200);

    echo '<div class="card p-4 mt-3 mb-4">';
    echo '<h4>' . s(get_string('admin_add_ref', 'local_ofpptdashboard')) . '</h4>';
    echo '<form method="post" action="' . s((new moodle_url('/local/ofpptdashboard/admin.php', ['tab' => 'referentiels']))->out(false)) . '">';
    echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
    echo '<input type="hidden" name="action" value="addref">';
    echo '<div class="form-row row">';
    echo '<div class="col-md-3 mb-2"><label>' . s(get_string('filter_secteur', 'local_ofpptdashboard')) . '</label><select name="secteur_id" class="form-control custom-select">';
    echo '<option value="0">--</option>';
    foreach ($secteurs as $s) {
        echo '<option value="' . (int)$s->id . '">' . s(format_string($s->name)) . '</option>';
    }
    echo '</select></div>';
    echo '<div class="col-md-3 mb-2"><label>' . s(get_string('filter_filiere', 'local_ofpptdashboard')) . '</label><select name="filiere_id" class="form-control custom-select">';
    echo '<option value="0">--</option>';
    foreach ($filieres as $fl) {
        echo '<option value="' . (int)$fl->id . '">' . s(format_string($fl->name)) . '</option>';
    }
    echo '</select></div>';
    echo '<div class="col-md-2 mb-2"><label>' . s(get_string('admin_doc_type', 'local_ofpptdashboard')) . '</label><select name="doc_type" class="form-control custom-select">';
    echo '<option value="programme_formation">' . s(get_string('doctype_programme_formation', 'local_ofpptdashboard')) . '</option>';
    echo '<option value="guide_structurant">' . s(get_string('doctype_guide_structurant', 'local_ofpptdashboard')) . '</option>';
    echo '<option value="referentiel">' . s(get_string('doctype_referentiel', 'local_ofpptdashboard')) . '</option>';
    echo '</select></div>';
    echo '<div class="col-md-3 mb-2"><label>' . s(get_string('admin_doc_title', 'local_ofpptdashboard')) . '</label><input type="text" name="title" class="form-control" required></div>';
    echo '<div class="col-md-1 mb-2"><label>' . s(get_string('admin_doc_version', 'local_ofpptdashboard')) . '</label><input type="text" name="version" class="form-control" value="1.0"></div>';
    echo '</div>';
    echo '<button type="submit" class="btn btn-success mt-2">' . s(get_string('admin_add_ref', 'local_ofpptdashboard')) . '</button>';
    echo '</form></div>';

    echo '<div class="card p-3"><div class="table-responsive"><table class="table table-striped table-sm">';
    echo '<thead><tr><th>Type</th><th>Titre</th><th>Version</th><th>Publié le</th><th></th></tr></thead><tbody>';
    foreach ($refs as $r) {
        echo '<tr>';
        echo '<td>' . s($r->doc_type) . '</td>';
        echo '<td>' . s($r->title) . '</td>';
        echo '<td>' . s($r->version) . '</td>';
        echo '<td>' . userdate((int)$r->timepublished, '%d/%m/%Y') . '</td>';
        echo '<td><form method="post" action="' . s((new moodle_url('/local/ofpptdashboard/admin.php', ['tab' => 'referentiels']))->out(false)) . '">';
        echo '<input type="hidden" name="sesskey" value="' . sesskey() . '">';
        echo '<input type="hidden" name="action" value="delref">';
        echo '<input type="hidden" name="refid" value="' . (int)$r->id . '">';
        echo '<button type="submit" class="btn btn-sm btn-outline-danger">&times;</button></form></td>';
        echo '</tr>';
    }
    echo '</tbody></table></div></div>';
}

echo $OUTPUT->footer();
