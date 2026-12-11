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
 * Export Manager for local_ofpptdashboard: Excel (.xlsx via PhpSpreadsheet) and PDF (.pdf via Moodle TCPDF).
 *
 * @package    local_ofpptdashboard
 * @copyright  2026 OFPPT
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_ofpptdashboard;

defined('MOODLE_INTERNAL') || die();

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * Class export_manager
 */
class export_manager {

    /**
     * Generates and streams an Excel (.xlsx) workbook with 2 sheets:
     * 1. Synthese KPI (header, filters, KPI summary)
     * 2. Donnees Detaillees (full unpaginated table matching active filters)
     *
     * @param array $scope Enforced scope from hierarchy_manager::enforce_scope().
     * @return void
     */
    public static function export_excel(array $scope): void {
        global $CFG;
        // Moodle 4.1 natively autoloads PhpOffice\PhpSpreadsheet via core_component / excellib.
        if (!class_exists(Spreadsheet::class)) {
            require_once($CFG->libdir . '/excellib.class.php');
        }

        $payload = kpi_calculator::get_dashboard_payload($scope, false);
        $filtersummary = hierarchy_manager::describe_active_filters($scope['filters']);
        $profilelabel = get_string('profile_' . $scope['profile'], 'local_ofpptdashboard');
        $generatedon = userdate(time(), '%d/%m/%Y %H:%M');

        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator('OFPPT Moodle Dashboard')
            ->setTitle(get_string('export_report_title', 'local_ofpptdashboard', $profilelabel))
            ->setSubject('Suivi Multi-Niveaux OFPPT');

        // =====================================================================
        // Sheet 1: Synthese KPI
        // =====================================================================
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle(mb_substr(get_string('export_sheet_summary', 'local_ofpptdashboard'), 0, 31));

        // Institutional Banner.
        $sheet1->mergeCells('A1:C1');
        $sheet1->setCellValue('A1', get_string('export_institution', 'local_ofpptdashboard'));
        $sheet1->getStyle('A1')->applyFromArray([
            'font'      => ['bold' => true, 'size' => 13, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '003366']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet1->getRowDimension(1)->setRowHeight(28);

        $sheet1->mergeCells('A2:C2');
        $sheet1->setCellValue('A2', get_string('export_report_title', 'local_ofpptdashboard', $profilelabel));
        $sheet1->getStyle('A2')->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => '007A3D']],
        ]);

        $sheet1->setCellValue('A3', get_string('export_generated_on', 'local_ofpptdashboard'));
        $sheet1->setCellValue('B3', $generatedon);

        // Applied Filters section.
        $row = 5;
        $sheet1->mergeCells("A{$row}:C{$row}");
        $sheet1->setCellValue("A{$row}", get_string('export_applied_filters', 'local_ofpptdashboard'));
        $sheet1->getStyle("A{$row}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '007A3D']],
        ]);
        $row++;

        foreach ($filtersummary as $fname => $fval) {
            $sheet1->setCellValue("A{$row}", $fname);
            $sheet1->mergeCells("B{$row}:C{$row}");
            $sheet1->setCellValue("B{$row}", $fval);
            $sheet1->getStyle("A{$row}")->getFont()->setBold(true);
            $row++;
        }

        // KPI Summary Table.
        $row += 1;
        $sheet1->setCellValue("A{$row}", get_string('export_kpi_col', 'local_ofpptdashboard'));
        $sheet1->setCellValue("B{$row}", get_string('export_val_col', 'local_ofpptdashboard'));
        $sheet1->setCellValue("C{$row}", get_string('export_detail_col', 'local_ofpptdashboard'));
        $sheet1->getStyle("A{$row}:C{$row}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '003366']],
        ]);
        $row++;

        foreach ($payload['kpis'] as $idx => $kpi) {
            $sheet1->setCellValue("A{$row}", $kpi['label']);
            $sheet1->setCellValue("B{$row}", $kpi['value']);
            $sheet1->setCellValue("C{$row}", $kpi['sub'] ?? '');
            if ($idx % 2 === 1) {
                $sheet1->getStyle("A{$row}:C{$row}")->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()->setRGB('F4F7FA');
            }
            $sheet1->getStyle("A{$row}:C{$row}")->getBorders()->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('DCE4EE');
            $row++;
        }

        foreach (['A', 'B', 'C'] as $col) {
            $sheet1->getColumnDimension($col)->setAutoSize(true);
        }

        // =====================================================================
        // Sheet 2: Donnees Detaillees
        // =====================================================================
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle(mb_substr(get_string('export_sheet_details', 'local_ofpptdashboard'), 0, 31));

        $columns = $payload['table']['columns'] ?? [];
        $rows    = $payload['table']['rows'] ?? [];

        $colidx = 1;
        foreach ($columns as $col) {
            $colletter = Coordinate::stringFromColumnIndex($colidx);
            $sheet2->setCellValue("{$colletter}1", $col['label']);
            $colidx++;
        }

        $lastcol = Coordinate::stringFromColumnIndex(max(1, count($columns)));
        $sheet2->getStyle("A1:{$lastcol}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '003366']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $sheet2->getRowDimension(1)->setRowHeight(24);
        $sheet2->freezePane('A2');

        $rnum = 2;
        foreach ($rows as $ridx => $item) {
            $cidx = 1;
            foreach ($columns as $col) {
                $colletter = Coordinate::stringFromColumnIndex($cidx);
                $val = $item[$col['key']] ?? '-';
                $sheet2->setCellValue("{$colletter}{$rnum}", $val === null ? '-' : $val);
                $cidx++;
            }
            if ($ridx % 2 === 1) {
                $sheet2->getStyle("A{$rnum}:{$lastcol}{$rnum}")->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()->setRGB('F4F7FA');
            }
            $sheet2->getStyle("A{$rnum}:{$lastcol}{$rnum}")->getBorders()->getAllBorders()
                ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('DCE4EE');
            $rnum++;
        }

        for ($i = 1; $i <= max(1, count($columns)); $i++) {
            $sheet2->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setAutoSize(true);
        }

        $spreadsheet->setActiveSheetIndex(0);

        $filename = 'ofppt_dashboard_' . $scope['profile'] . '_' . date('Ymd_His') . '.xlsx';
        if (ob_get_length()) {
            ob_end_clean();
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: max-age=0');

        $writer = new Xlsx($spreadsheet);
        $writer->save('php://output');
        exit;
    }

    /**
     * Generates and streams a formatted PDF report via Moodle's bundled TCPDF wrapper (\pdf).
     *
     * Includes institutional OFPPT header, generation date, applied filters recap,
     * KPI summary cards, and full detailed table.
     *
     * @param array $scope Enforced scope from hierarchy_manager::enforce_scope().
     * @return void
     */
    public static function export_pdf(array $scope): void {
        global $CFG;
        require_once($CFG->libdir . '/pdflib.php');

        $payload = kpi_calculator::get_dashboard_payload($scope, false);
        $filtersummary = hierarchy_manager::describe_active_filters($scope['filters']);
        $profilelabel = get_string('profile_' . $scope['profile'], 'local_ofpptdashboard');
        $generatedon = userdate(time(), '%d/%m/%Y %H:%M');

        $pdf = new \pdf('L', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->SetCreator('OFPPT Moodle');
        $pdf->SetAuthor('OFPPT');
        $pdf->SetTitle(get_string('export_report_title', 'local_ofpptdashboard', $profilelabel));
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->SetMargins(12, 12, 12);
        $pdf->SetAutoPageBreak(true, 15);
        $pdf->SetFont('helvetica', '', 9);
        $pdf->AddPage();

        // Institutional Header Block.
        $headerhtml = '
            <table cellpadding="6" cellspacing="0" style="width:100%; background-color:#003366; color:#FFFFFF;">
                <tr>
                    <td style="width:72%;">
                        <span style="font-size:13pt; font-weight:bold;">' . s(get_string('export_institution', 'local_ofpptdashboard')) . '</span><br/>
                        <span style="font-size:10pt; color:#D8E8F8;">' . s(get_string('export_report_title', 'local_ofpptdashboard', $profilelabel)) . '</span>
                    </td>
                    <td style="width:28%; text-align:right; font-size:8.5pt;">
                        <strong>' . s(get_string('export_generated_on', 'local_ofpptdashboard')) . ' :</strong><br/>
                        ' . s($generatedon) . '
                    </td>
                </tr>
            </table>
            <div style="height:4px; background-color:#007A3D;"></div>
        ';
        $pdf->writeHTML($headerhtml, true, false, true, false, '');

        // Applied Filters Recap.
        $filtercells = [];
        foreach ($filtersummary as $k => $v) {
            $filtercells[] = '<strong>' . s($k) . ':</strong> ' . s($v);
        }
        $filterhtml = '
            <table cellpadding="5" cellspacing="0" style="width:100%; border:1px solid #DCE4EE; background-color:#F4F7FA; font-size:8pt;">
                <tr>
                    <td>
                        <strong style="color:#003366;">' . s(get_string('export_applied_filters', 'local_ofpptdashboard')) . ' :</strong><br/>
                        ' . implode(' &nbsp;|&nbsp; ', $filtercells) . '
                    </td>
                </tr>
            </table><br/>
        ';
        $pdf->writeHTML($filterhtml, true, false, true, false, '');

        // KPI Summary Table (3 cards per row).
        $kpis = $payload['kpis'];
        if (!empty($kpis)) {
            $kpihtml = '<table cellpadding="5" cellspacing="4" style="width:100%;">';
            $chunks = array_chunk($kpis, 4);
            foreach ($chunks as $chunk) {
                $kpihtml .= '<tr>';
                foreach ($chunk as $kpi) {
                    $kpihtml .= '
                        <td style="width:25%; border:1px solid #DCE4EE; border-left:3px solid #003366; background-color:#FFFFFF;">
                            <div style="font-size:7.5pt; color:#5C6B7A; text-transform:uppercase;">' . s($kpi['label']) . '</div>
                            <div style="font-size:12pt; font-weight:bold; color:#003366;">' . s($kpi['value']) . '</div>
                            <div style="font-size:7pt; color:#6C757D;">' . s($kpi['sub'] ?? '') . '</div>
                        </td>';
                }
                for ($pad = count($chunk); $pad < 4; $pad++) {
                    $kpihtml .= '<td style="width:25%;"></td>';
                }
                $kpihtml .= '</tr>';
            }
            $kpihtml .= '</table><br/>';
            $pdf->writeHTML($kpihtml, true, false, true, false, '');
        }

        // Detailed Data Table.
        $columns = $payload['table']['columns'] ?? [];
        $rows    = $payload['table']['rows'] ?? [];
        if (!empty($columns)) {
            $tablehtml = '<table cellpadding="4" cellspacing="0" border="1" style="width:100%; border-color:#DCE4EE; font-size:8pt;">';
            $tablehtml .= '<thead><tr style="background-color:#003366; color:#FFFFFF; font-weight:bold;">';
            foreach ($columns as $col) {
                $tablehtml .= '<th>' . s($col['label']) . '</th>';
            }
            $tablehtml .= '</tr></thead><tbody>';

            if (empty($rows)) {
                $tablehtml .= '<tr><td colspan="' . count($columns) . '" style="text-align:center;">'
                    . s(get_string('table_no_records', 'local_ofpptdashboard')) . '</td></tr>';
            } else {
                foreach ($rows as $idx => $r) {
                    $bg = ($idx % 2 === 1) ? 'background-color:#F4F7FA;' : '';
                    $tablehtml .= '<tr style="' . $bg . '">';
                    foreach ($columns as $col) {
                        $val = $r[$col['key']] ?? '-';
                        $tablehtml .= '<td>' . s($val === null ? '-' : (string)$val) . '</td>';
                    }
                    $tablehtml .= '</tr>';
                }
            }
            $tablehtml .= '</tbody></table>';
            $pdf->writeHTML($tablehtml, true, false, true, false, '');
        }

        $filename = 'ofppt_dashboard_' . $scope['profile'] . '_' . date('Ymd_His') . '.pdf';
        if (ob_get_length()) {
            ob_end_clean();
        }
        $pdf->Output($filename, 'D');
        exit;
    }
}
