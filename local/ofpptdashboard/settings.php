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
 * Plugin settings for local_ofpptdashboard (eNote integration).
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_ofpptdashboard', get_string('pluginname', 'local_ofpptdashboard'));

    $settings->add(new admin_setting_configtext(
        'local_ofpptdashboard/enote_api_url',
        'URL API eNote OFPPT',
        'Endpoint REST pour la synchronisation des notes stagiaires depuis eNote (ex: https://enote.ofppt.ma/api/v1/notes).',
        '',
        PARAM_URL
    ));

    $settings->add(new admin_setting_configpasswordunmask(
        'local_ofpptdashboard/enote_api_token',
        'Jeton API eNote (Bearer Token)',
        'Clé d\'authentification sécurisée pour interroger l\'API eNote lors de la tâche planifiée nocturne.',
        ''
    ));

    $ADMIN->add('localplugins', $settings);
}
