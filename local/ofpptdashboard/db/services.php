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
 * External web services definitions for local_ofpptdashboard.
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_ofpptdashboard_get_dashboard_data' => [
        'classname'     => 'local_ofpptdashboard\external\get_dashboard_data',
        'methodname'    => 'execute',
        'description'   => 'Recupere les KPIs, graphiques, tableau pagine et filtres en cascade pour le tableau de bord OFPPT.',
        'type'          => 'read',
        'ajax'          => true,
        'loginrequired' => true,
    ],
];
