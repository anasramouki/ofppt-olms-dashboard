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
 * PHPUnit test suite for local_ofpptdashboard.
 *
 * Run with: vendor/bin/phpunit local/ofpptdashboard/tests/kpi_calculator_test.php
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_ofpptdashboard;

defined('MOODLE_INTERNAL') || die();

/**
 * Class kpi_calculator_test
 *
 * @covers \local_ofpptdashboard\kpi_calculator
 * @covers \local_ofpptdashboard\hierarchy_manager
 */
class kpi_calculator_test extends \advanced_testcase {

    /**
     * Verifies the exact EFP composite performance index formula:
     * 25% connexion + 25% progression + 30% reussite + 20% assiduite.
     */
    public function test_performance_index_formula(): void {
        $score = kpi_calculator::calculate_performance_index(80.0, 60.0, 90.0, 70.0);
        // 0.25*80 + 0.25*60 + 0.30*90 + 0.20*70 = 20 + 15 + 27 + 14 = 76.0.
        $this->assertEquals(76.0, $score);

        $this->assertEquals(100.0, kpi_calculator::calculate_performance_index(120.0, 120.0, 120.0, 120.0));
        $this->assertEquals(0.0, kpi_calculator::calculate_performance_index(-10.0, 0.0, 0.0, 0.0));
    }

    /**
     * Verifies strict server-side isolation for Stagiaire and canonical deduplication of Secteurs/Filieres.
     */
    public function test_stagiaire_scope_isolation_and_enote_grades(): void {
        global $DB;
        $this->resetAfterTest(true);

        // Build DR -> EFP1 & EFP2 -> same Secteur ("Digital & IA") -> same Filiere ("DEV").
        $dr   = $this->getDataGenerator()->create_category(['name' => 'DR Casablanca-Settat']);
        $efp1 = $this->getDataGenerator()->create_category(['name' => 'ISTA Sidi Maarouf', 'parent' => $dr->id]);
        $efp2 = $this->getDataGenerator()->create_category(['name' => 'CMC Casablanca', 'parent' => $dr->id]);
        $sec1 = $this->getDataGenerator()->create_category(['name' => 'Digital & IA', 'parent' => $efp1->id]);
        $sec2 = $this->getDataGenerator()->create_category(['name' => 'Digital & IA', 'parent' => $efp2->id]);
        $fil1 = $this->getDataGenerator()->create_category(['name' => 'Développement Digital (DEV)', 'parent' => $sec1->id]);
        $fil2 = $this->getDataGenerator()->create_category(['name' => 'Développement Digital (DEV)', 'parent' => $sec2->id]);

        $c1 = $this->getDataGenerator()->create_course(['category' => $fil1->id, 'fullname' => 'M101 Python', 'shortname' => 'M101']);
        $c2 = $this->getDataGenerator()->create_course(['category' => $fil2->id, 'fullname' => 'M201 Java', 'shortname' => 'M201']);

        $student = $this->getDataGenerator()->create_user(['username' => 'stag.test']);
        $this->getDataGenerator()->enrol_user($student->id, $c1->id, 'student');

        // Insert official eNote grade for c1.
        $DB->insert_record('local_ofppt_enote_grades', (object)[
            'userid'          => $student->id,
            'enote_matricule' => 'CEF202600001',
            'courseid'        => $c1->id,
            'module_code'     => 'M101',
            'note_cc'         => 15.0,
            'note_efm'        => 17.0,
            'note_finale'     => 16.2,
            'session_exam'    => 'normale',
            'timesynced'      => time(),
        ]);

        // Attempt parameter tampering: student tries to request c2 and another studentid.
        $scope = hierarchy_manager::enforce_scope($student->id, hierarchy_manager::PROFILE_STAGIAIRE, [
            'courseid'  => $c2->id,
            'studentid' => 99999,
        ]);

        $this->assertEquals((int)$student->id, $scope['filters']['studentid']);
        $this->assertEquals([(int)$c1->id], $scope['allowed_courseids']);
        $this->assertTrue($scope['locked']['drid']);
        $this->assertTrue($scope['locked']['efpid']);
        $this->assertTrue($scope['locked']['studentid']);

        // Verify payload reads eNote grade 16.2.
        $payload = kpi_calculator::get_dashboard_payload($scope, true);
        $this->assertCount(1, $payload['table']['rows']);
        $this->assertEquals(16.2, $payload['table']['rows'][0]['grade']);

        // Verify Secteur & Filiere deduplication for Admin (Mgmt 3).
        $admin = get_admin();
        $admscope = hierarchy_manager::enforce_scope((int)$admin->id, hierarchy_manager::PROFILE_MGMT3, []);
        $cascade  = hierarchy_manager::get_cascade_options($admscope);
        $this->assertCount(1, $cascade['secteur']['options']);
        $this->assertCount(1, $cascade['filiere']['options']);
    }
}
