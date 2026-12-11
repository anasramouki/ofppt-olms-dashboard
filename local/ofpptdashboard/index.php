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
 * Main entry point for local_ofpptdashboard.
 *
 * Automatically detects the user's highest authorized OFPPT profile
 * (or lets multi-role / central admins switch profiles securely).
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_ofpptdashboard\hierarchy_manager;
use local_ofpptdashboard\output\dashboard_page;

require_login();
if (isguestuser()) {
    throw new require_login_exception('Guest access is not allowed.');
}

$requestedprofile = optional_param('profile', '', PARAM_ALPHANUMEXT);
$sysctx = context_system::instance();

// Strict server-side capability and profile resolution.
$availableprofiles = hierarchy_manager::get_available_profiles((int)$USER->id);
$activeprofile     = hierarchy_manager::require_valid_profile((int)$USER->id, $requestedprofile);

$rawfilters = [
    'drid'      => optional_param('drid', 0, PARAM_INT),
    'efpid'     => optional_param('efpid', 0, PARAM_INT),
    'secteurid' => optional_param('secteurid', 0, PARAM_INT),
    'filiereid' => optional_param('filiereid', 0, PARAM_INT),
    'courseid'  => optional_param('courseid', 0, PARAM_INT),
    'groupid'   => optional_param('groupid', 0, PARAM_INT),
    'trainerid' => optional_param('trainerid', 0, PARAM_INT),
    'studentid' => optional_param('studentid', 0, PARAM_INT),
    'datefrom'  => optional_param('datefrom', 0, PARAM_INT),
    'dateto'    => optional_param('dateto', 0, PARAM_INT),
    'status'    => optional_param('status', '', PARAM_ALPHANUMEXT),
];

$scope = hierarchy_manager::enforce_scope((int)$USER->id, $activeprofile, $rawfilters);

$canexport = has_capability('local/ofpptdashboard:export', $sysctx);
$canadmin  = is_siteadmin() || has_capability('local/ofpptdashboard:manageadmin', $sysctx);

$PAGE->set_context($sysctx);
$PAGE->set_url(new moodle_url('/local/ofpptdashboard/index.php', ['profile' => $activeprofile]));
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('dashboardtitle', 'local_ofpptdashboard'));
$PAGE->set_heading(get_string('dashboardtitle', 'local_ofpptdashboard'));

$PAGE->requires->js_call_amd('local_ofpptdashboard/dashboard', 'init', [
    [
        'profile'        => $activeprofile,
        'exportBaseUrl'  => (new moodle_url('/local/ofpptdashboard/export.php'))->out(false),
        'sesskey'        => sesskey(),
    ],
]);

$page = new dashboard_page($scope, $availableprofiles, $canexport, $canadmin);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_ofpptdashboard/dashboard', $page->export_for_template($OUTPUT));
echo $OUTPUT->footer();
