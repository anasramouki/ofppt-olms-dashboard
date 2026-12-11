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
 * External Web Service for dynamic AJAX filtering and dashboard data loading.
 *
 * Compatible with Moodle 4.1.22 (PHP 8.1) using externallib.php.
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_ofpptdashboard\external;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/externallib.php');

use external_api;
use external_function_parameters;
use external_single_structure;
use external_value;
use local_ofpptdashboard\hierarchy_manager;
use local_ofpptdashboard\kpi_calculator;

/**
 * Class get_dashboard_data
 */
class get_dashboard_data extends external_api {

    /**
     * Defines input parameters for the web service.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'profile'   => new external_value(PARAM_ALPHANUMEXT, 'Requested profile', VALUE_DEFAULT, ''),
            'drid'      => new external_value(PARAM_INT, 'Direction Regionale category ID', VALUE_DEFAULT, 0),
            'efpid'     => new external_value(PARAM_INT, 'Complexe / CMC / EFP category ID', VALUE_DEFAULT, 0),
            'secteurid' => new external_value(PARAM_INT, 'Secteur category ID', VALUE_DEFAULT, 0),
            'filiereid' => new external_value(PARAM_INT, 'Filiere category ID', VALUE_DEFAULT, 0),
            'courseid'  => new external_value(PARAM_INT, 'Module (course) ID', VALUE_DEFAULT, 0),
            'groupid'   => new external_value(PARAM_INT, 'Groupe ID', VALUE_DEFAULT, 0),
            'trainerid' => new external_value(PARAM_INT, 'Formateur user ID', VALUE_DEFAULT, 0),
            'studentid' => new external_value(PARAM_INT, 'Stagiaire user ID', VALUE_DEFAULT, 0),
            'datefrom'  => new external_value(PARAM_INT, 'Period start timestamp', VALUE_DEFAULT, 0),
            'dateto'    => new external_value(PARAM_INT, 'Period end timestamp', VALUE_DEFAULT, 0),
            'status'    => new external_value(PARAM_ALPHANUMEXT, 'Status filter', VALUE_DEFAULT, ''),
            'compareby' => new external_value(PARAM_ALPHA, 'Comparison axis (dr, efp, secteur, filiere)', VALUE_DEFAULT, ''),
            'search'    => new external_value(PARAM_TEXT, 'Table search term', VALUE_DEFAULT, ''),
            'sortby'    => new external_value(PARAM_ALPHANUMEXT, 'Column key to sort by', VALUE_DEFAULT, ''),
            'sortdir'   => new external_value(PARAM_ALPHA, 'ASC or DESC', VALUE_DEFAULT, 'DESC'),
            'page'      => new external_value(PARAM_INT, 'Zero-based page index', VALUE_DEFAULT, 0),
            'perpage'   => new external_value(PARAM_INT, 'Rows per page', VALUE_DEFAULT, 20),
        ]);
    }

    /**
     * Executes the dashboard data retrieval with strict server-side capability and scope enforcement.
     *
     * @param string $profile
     * @param int $drid
     * @param int $efpid
     * @param int $secteurid
     * @param int $filiereid
     * @param int $courseid
     * @param int $groupid
     * @param int $trainerid
     * @param int $studentid
     * @param int $datefrom
     * @param int $dateto
     * @param string $status
     * @param string $search
     * @param string $sortby
     * @param string $sortdir
     * @param int $page
     * @param int $perpage
     * @return array
     */
    public static function execute(
        string $profile = '',
        int $drid = 0,
        int $efpid = 0,
        int $secteurid = 0,
        int $filiereid = 0,
        int $courseid = 0,
        int $groupid = 0,
        int $trainerid = 0,
        int $studentid = 0,
        int $datefrom = 0,
        int $dateto = 0,
        string $status = '',
        string $compareby = '',
        string $search = '',
        string $sortby = '',
        string $sortdir = 'DESC',
        int $page = 0,
        int $perpage = 20
    ): array {
        global $USER;

        $params = self::validate_parameters(self::execute_parameters(), [
            'profile'   => $profile,
            'drid'      => $drid,
            'efpid'     => $efpid,
            'secteurid' => $secteurid,
            'filiereid' => $filiereid,
            'courseid'  => $courseid,
            'groupid'   => $groupid,
            'trainerid' => $trainerid,
            'studentid' => $studentid,
            'datefrom'  => $datefrom,
            'dateto'    => $dateto,
            'status'    => $status,
            'compareby' => $compareby,
            'search'    => $search,
            'sortby'    => $sortby,
            'sortdir'   => $sortdir,
            'page'      => $page,
            'perpage'   => $perpage,
        ]);

        $sysctx = \context_system::instance();
        self::validate_context($sysctx);
        if (isguestuser()) {
            throw new \require_login_exception('Guest access is not allowed.');
        }

        // Strict server-side profile validation & scope enforcement.
        $effectiveprofile = hierarchy_manager::require_valid_profile((int)$USER->id, $params['profile']);
        $scope = hierarchy_manager::enforce_scope((int)$USER->id, $effectiveprofile, $params);

        $payload = kpi_calculator::get_dashboard_payload($scope, true);
        $cascade = hierarchy_manager::get_cascade_options($scope);

        return [
            'profile'      => $effectiveprofile,
            'profilelabel' => get_string('profile_' . $effectiveprofile, 'local_ofpptdashboard'),
            'payloadjson'  => json_encode([
                'kpis'             => $payload['kpis'],
                'badges'           => $payload['badges'] ?? [],
                'academic_record'  => $payload['academic_record'] ?? [],
                'at_risk_students' => $payload['at_risk_students'] ?? [],
                'popular_courses'  => $payload['popular_courses'] ?? [],
                'charts'           => $payload['charts'],
                'table'            => $payload['table'],
                'cascade'          => $cascade,
                'filters'          => $scope['filters'],
            ], JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * Defines return structure for the web service.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'profile'      => new external_value(PARAM_ALPHANUMEXT, 'Active enforced profile'),
            'profilelabel' => new external_value(PARAM_TEXT, 'Human-readable profile title'),
            'payloadjson'  => new external_value(PARAM_RAW, 'JSON-encoded KPIs, charts, table, and cascade options'),
        ]);
    }
}
