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
 * Capability definitions for local_ofpptdashboard.
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$capabilities = [
    // Profil 1: Stagiaire.
    'local/ofpptdashboard:viewstagiaire' => [
        'captype'      => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes'   => [
            'student' => CAP_ALLOW,
            'user'    => CAP_ALLOW,
        ],
    ],

    // Profil 2: Formateur.
    'local/ofpptdashboard:viewformateur' => [
        'captype'      => 'read',
        'contextlevel' => CONTEXT_COURSE,
        'archetypes'   => [
            'teacher'        => CAP_ALLOW,
            'editingteacher' => CAP_ALLOW,
        ],
    ],

    // Profil 3: Management Niveau 1 (Directeur de Complexe / EFP).
    'local/ofpptdashboard:viewmgmt1' => [
        'riskbitmask'  => RISK_PERSONAL,
        'captype'      => 'read',
        'contextlevel' => CONTEXT_COURSECAT,
        'archetypes'   => [
            'manager' => CAP_ALLOW,
        ],
    ],

    // Profil 4: Management Niveau 2 (Directeur Regional / Chef SCQ / Auditeurs Regionaux).
    'local/ofpptdashboard:viewmgmt2' => [
        'riskbitmask'  => RISK_PERSONAL,
        'captype'      => 'read',
        'contextlevel' => CONTEXT_COURSECAT,
        'archetypes'   => [
            'manager' => CAP_ALLOW,
        ],
    ],

    // Profil 5: Management Niveau 3 (Administration Centrale DF, DRIF, DOSI, SCQ Central, Auditeurs).
    'local/ofpptdashboard:viewmgmt3' => [
        'riskbitmask'  => RISK_PERSONAL | RISK_CONFIG,
        'captype'      => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes'   => [
            'manager' => CAP_ALLOW,
        ],
    ],

    // Export Excel / PDF.
    'local/ofpptdashboard:export' => [
        'riskbitmask'  => RISK_PERSONAL,
        'captype'      => 'read',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes'   => [
            'student'        => CAP_ALLOW,
            'teacher'        => CAP_ALLOW,
            'editingteacher' => CAP_ALLOW,
            'manager'        => CAP_ALLOW,
        ],
    ],

    // Administration integree (comptes management, completude cours, referentiels).
    'local/ofpptdashboard:manageadmin' => [
        'riskbitmask'  => RISK_PERSONAL | RISK_CONFIG | RISK_DATALOSS,
        'captype'      => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes'   => [
            'manager' => CAP_ALLOW,
        ],
    ],
];
