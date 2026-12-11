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
 * Navigation hooks for local_ofpptdashboard.
 *
 * Adds "Tableau de bord OFPPT" to Moodle 4.1 navigation for authorized non-guest users.
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use local_ofpptdashboard\hierarchy_manager;

/**
 * Extends global navigation with a direct link to the OFPPT dashboard.
 *
 * @param global_navigation $navigation
 * @return void
 */
function local_ofpptdashboard_extend_navigation(global_navigation $navigation): void {
    global $USER;

    if (!isloggedin() || isguestuser()) {
        return;
    }

    $profiles = hierarchy_manager::get_available_profiles((int)$USER->id);
    if (empty($profiles)) {
        return;
    }

    $node = $navigation->add(
        get_string('pluginname', 'local_ofpptdashboard'),
        new moodle_url('/local/ofpptdashboard/index.php'),
        navigation_node::TYPE_CUSTOM,
        null,
        'local_ofpptdashboard',
        new pix_icon('i/report', '')
    );
    $node->showinflatnavigation = true;
}
