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
 * CSV export
 *
 * @package    block_configurable_reports
 * @copyright  2020 Juan Leyva <juan@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class csv extends base {

    /**
     * Send the report as a CSV file.
     *
     * @param \stdClass $report
     * @return void
     */
    public function export(\stdClass $report): void {
        global $CFG;
        require_once($CFG->libdir . '/csvlib.class.php');

        $matrix = $this->get_matrix($report->table);
        $filename = format_string($report->name) ?? 'report';

        $csvdelimiter = get_config('block_configurable_reports', 'csvdelimiter');
        $csvexport = new \csv_export_writer("$csvdelimiter", '"', 'application/download', true);
        $csvexport->set_filename($filename);

        if (empty($matrix)) {
            // An SQL report that returned no rows has no columns either, so there is nothing to write.
            // csv_export_writer only opens its file on the first row it is given, and then reads and
            // closes that handle unconditionally, so handing it nothing fails on a null handle. Give it
            // the empty row, which writes the empty file the other export formats produce.
            $matrix[] = [];
        }

        foreach ($matrix as $col) {
            $csvexport->add_data($col);
        }
        $csvexport->download_file();
        exit;
    }
}
