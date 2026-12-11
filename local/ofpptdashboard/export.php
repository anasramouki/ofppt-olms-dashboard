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
 * Export endpoint for local_ofpptdashboard (Excel .xlsx and PDF .pdf).
 *
 * Re-enforces server-side capabilities and user scope on every export request.
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

use local_ofpptdashboard\export_manager;
use local_ofpptdashboard\hierarchy_manager;

require_login();
if (isguestuser()) {
    throw new require_login_exception('Guest access is not allowed.');
}
require_sesskey();

$sysctx = context_system::instance();
require_capability('local/ofpptdashboard:export', $sysctx);

$format  = required_param('format', PARAM_ALPHA);
$profile = optional_param('profile', '', PARAM_ALPHANUMEXT);

$effectiveprofile = hierarchy_manager::require_valid_profile((int)$USER->id, $profile);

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
    'compareby' => optional_param('compareby', '', PARAM_ALPHA),
    'search'    => optional_param('search', '', PARAM_TEXT),
    'sortby'    => optional_param('sortby', '', PARAM_ALPHANUMEXT),
    'sortdir'   => optional_param('sortdir', 'DESC', PARAM_ALPHA),
];

$scope = hierarchy_manager::enforce_scope((int)$USER->id, $effectiveprofile, $rawfilters);

// Security hardening headers matching OLMS Nginx policy.
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, private');

if ($format === 'xlsx') {
    export_manager::export_excel($scope);
} else if ($format === 'pdf') {
    export_manager::export_pdf($scope);
} else {
    throw new moodle_exception('invalidparameter', 'error');
}
