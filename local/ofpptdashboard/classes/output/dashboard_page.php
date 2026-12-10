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
 * Renderable & Templatable page class for local_ofpptdashboard.
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_ofpptdashboard\output;

defined('MOODLE_INTERNAL') || die();

use local_ofpptdashboard\hierarchy_manager;
use local_ofpptdashboard\kpi_calculator;
use renderable;
use renderer_base;
use templatable;

/**
 * Class dashboard_page
 */
class dashboard_page implements renderable, templatable {

    /** @var array Enforced scope */
    private array $scope;

    /** @var string[] Available profiles for current user */
    private array $availableprofiles;

    /** @var bool Whether user can export */
    private bool $canexport;

    /** @var bool Whether user can access Mgmt 3 admin panel */
    private bool $canadmin;

    /**
     * Constructor.
     *
     * @param array $scope
     * @param string[] $availableprofiles
     * @param bool $canexport
     * @param bool $canadmin
     */
    public function __construct(array $scope, array $availableprofiles, bool $canexport, bool $canadmin) {
        $this->scope             = $scope;
        $this->availableprofiles = $availableprofiles;
        $this->canexport         = $canexport;
        $this->canadmin          = $canadmin;
    }

    /**
     * Exports context data for templates/dashboard.mustache.
     *
     * @param renderer_base $output
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $payload = kpi_calculator::get_dashboard_payload($this->scope, true);
        $cascade = hierarchy_manager::get_cascade_options($this->scope);
        $f = $this->scope['filters'];

        $profileoptions = [];
        foreach ($this->availableprofiles as $p) {
            $profileoptions[] = [
                'value'    => $p,
                'label'    => get_string('profile_' . $p, 'local_ofpptdashboard'),
                'selected' => ($p === $this->scope['profile']),
            ];
        }

        $exportbase = new \moodle_url('/local/ofpptdashboard/export.php', [
            'sesskey' => sesskey(),
            'profile' => $this->scope['profile'],
        ]);

        return [
            'profile'          => $this->scope['profile'],
            'profilelabel'     => get_string('profile_' . $this->scope['profile'], 'local_ofpptdashboard'),
            'hasprofileswitch' => (count($profileoptions) > 1),
            'profileoptions'   => $profileoptions,
            'canexport'        => $this->canexport,
            'canadmin'         => $this->canadmin,
            'logoofppturl'     => (new \moodle_url('/local/ofpptdashboard/pix/logo_ofppt.jpg'))->out(false),
            'logodpaurl'       => (new \moodle_url('/local/ofpptdashboard/pix/logo_dpa.png'))->out(false),
            'ticketsurl'       => (new \moodle_url('/local/ofpptdashboard/tickets.php', ['profile' => $this->scope['profile']]))->out(false),
            'adminurl'         => (new \moodle_url('/local/ofpptdashboard/admin.php'))->out(false),
            'exportexcelurl'   => (new \moodle_url($exportbase, ['format' => 'xlsx']))->out(false),
            'exportpdfurl'     => (new \moodle_url($exportbase, ['format' => 'pdf']))->out(false),
            'sesskey'          => sesskey(),
            'datefromiso'      => date('Y-m-d', $f['datefrom']),
            'datetoiso'        => date('Y-m-d', $f['dateto']),
            'cascade'          => $cascade,
            'kpis'             => $payload['kpis'],
            'haskpis'          => !empty($payload['kpis']),
            'initialjson'      => json_encode([
                'profile'          => $this->scope['profile'],
                'kpis'             => $payload['kpis'],
                'badges'           => $payload['badges'] ?? [],
                'academic_record'  => $payload['academic_record'] ?? [],
                'at_risk_students' => $payload['at_risk_students'] ?? [],
                'popular_courses'  => $payload['popular_courses'] ?? [],
                'charts'           => $payload['charts'],
                'table'            => $payload['table'],
                'cascade'          => $cascade,
                'filters'          => $f,
            ], JSON_UNESCAPED_UNICODE),
        ];
    }
}
