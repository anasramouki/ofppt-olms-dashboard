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
 * CLI Performance Benchmark for local_ofpptdashboard on OLMS (Moodle 4.1.22 / PHP 8.1).
 *
 * Usage: sudo -u www-data /usr/bin/php8.1 local/ofpptdashboard/cli/benchmark.php
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use local_ofpptdashboard\hierarchy_manager;
use local_ofpptdashboard\kpi_calculator;
use local_ofpptdashboard\system_monitor;

cli_heading('local_ofpptdashboard — Performance Benchmark');

$admin = get_admin();
$profiles = [
    hierarchy_manager::PROFILE_MGMT3,
    hierarchy_manager::PROFILE_MGMT2,
    hierarchy_manager::PROFILE_MGMT1,
];

foreach ($profiles as $profile) {
    $t0 = microtime(true);
    $scope = hierarchy_manager::enforce_scope((int)$admin->id, $profile, []);
    $payload = kpi_calculator::get_dashboard_payload($scope, true);
    $ms = round((microtime(true) - $t0) * 1000, 2);
    $rows = $payload['table']['total'] ?? 0;
    cli_writeln(sprintf('Profile %-10s | %8.2f ms | KPIs: %d | Rows: %d', $profile, $ms, count($payload['kpis']), $rows));
}

$health = system_monitor::get_health_snapshot();
cli_writeln('System Health: DB Latency=' . $health['db_latency_ms'] . 'ms | Mem=' . $health['memory_mb'] . 'MB | Load1m=' . $health['load_1m']);
