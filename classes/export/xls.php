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

namespace block_configurable_reports\export;

/**
 * Excel (XLS) export
 *
 * @package    block_configurable_reports
 * @copyright  2020 Juan Leyva <juan@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class xls extends base {

    /**
     * Send the report as a Excel (XLS) spreadsheet.
     *
     * @param \stdClass $report
     * @return void
     */
    public function export(\stdClass $report): void {
        global $CFG;
        require_once($CFG->dirroot . '/lib/excellib.class.php');

        $matrix = $this->get_matrix($report->table);
        $reportname = format_string($report->name) ?? 'report';
        $filename = $reportname . (time()) . '.xls';

        $downloadfilename = clean_filename($filename);
        // Creating a workbook.
        $workbook = new \MoodleExcelWorkbook("-");
        // Sending HTTP headers.
        $workbook->send($downloadfilename);
        // Adding the worksheet.
        $worksheet = $workbook->add_worksheet($filename);
        $this->write_worksheet($worksheet, $matrix);

        $workbook->close();
        exit;
    }
}
