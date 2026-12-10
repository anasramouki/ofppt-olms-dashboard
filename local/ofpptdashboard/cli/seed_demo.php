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
 * CLI script to seed sample OFPPT sessions, eNote grades, course metadata, and referentials
 * on a Moodle 4.1.22 staging instance.
 *
 * Usage: sudo -u www-data /usr/bin/php8.1 local/ofpptdashboard/cli/seed_demo.php
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

cli_heading('local_ofpptdashboard — Staging Demo Seeder');

$courses = $DB->get_records_select('course', 'id <> :siteid', ['siteid' => SITEID], 'id ASC', 'id, fullname, shortname, timemodified', 0, 50);
if (empty($courses)) {
    cli_error('No courses found in Moodle. Create DR -> EFP -> Secteur -> Filiere categories and courses first.');
}

$now = time();
$seededmeta = 0;
$seededenote = 0;

foreach ($courses as $c) {
    if (!$DB->record_exists('local_ofppt_course_meta', ['courseid' => $c->id])) {
        $DB->insert_record('local_ofppt_course_meta', (object)[
            'courseid'            => $c->id,
            'has_programme'       => 1,
            'has_guide'           => 1,
            'has_evaluations'     => 1,
            'is_complete'         => 1,
            'last_content_update' => (int)$c->timemodified ?: $now,
        ]);
        $seededmeta++;
    }

    $ctx = context_course::instance($c->id);
    $students = get_enrolled_users($ctx, 'mod/assign:submit', 0, 'u.id', null, 0, 30);
    foreach ($students as $s) {
        if (!$DB->record_exists('local_ofppt_enote_grades', ['userid' => $s->id, 'courseid' => $c->id])) {
            $cc  = round(mt_rand(900, 1850) / 100, 2);
            $efm = round(mt_rand(850, 1900) / 100, 2);
            $fin = round(0.4 * $cc + 0.6 * $efm, 2);
            $DB->insert_record('local_ofppt_enote_grades', (object)[
                'userid'          => $s->id,
                'enote_matricule' => sprintf('CEF2026%05d', $s->id),
                'courseid'        => $c->id,
                'module_code'     => $c->shortname,
                'note_cc'         => $cc,
                'note_efm'        => $efm,
                'note_finale'     => $fin,
                'session_exam'    => 'normale',
                'timesynced'      => $now,
            ]);
            $seededenote++;
        }
    }
}

cli_writeln("Seeded {$seededmeta} course_meta rows and {$seededenote} eNote grade rows.");
cli_writeln("Done. Now run: sudo -u www-data /usr/bin/php8.1 admin/cli/scheduled_task.php --execute='\\local_ofpptdashboard\\task\\aggregate_kpis_task'");
