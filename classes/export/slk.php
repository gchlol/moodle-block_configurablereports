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
 * SYLK export
 *
 * @package    block_configurable_reports
 * @copyright  2009 Juan Leyva <http://www.twitter.com/jleyvadelgado>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class slk extends base {

    /**
     * @var int The row the next record goes in.
     */
    protected int $row = 1;

    /**
     * Send the report as a SYLK file.
     *
     * @param \stdClass $report
     * @return void
     */
    public function export(\stdClass $report): void {
        $filename = $report->name ?? 'report';
        $table = $report->table;

        $this->send_headers($filename);

        echo "ID;P\n";

        if (!empty($table->head)) {
            $this->dump_row(array_values($table->head));
        }

        foreach ($table->data as $row) {
            $this->dump_row($row);
        }

        echo "E\n";

        exit;
    }

    /**
     * Send the headers of the file to download.
     *
     * @param string $filename
     * @return void
     */
    protected function send_headers(string $filename): void {
        global $CFG;

        $gmdate = gmdate("Ymd_Hi");
        $filename = clean_filename("$filename-$gmdate.slk");

        if (strpos($CFG->wwwroot, 'https://') === 0) { // HTTPS sites - watch out for IE! KB812935 and KB316431.
            header('Cache-Control: max-age=10');
            header('Pragma: ');
        } else { // Normal http - prevent caching at all cost.
            header('Cache-Control: private, must-revalidate, pre-check=0, post-check=0, max-age=0');
            header('Pragma: no-cache');
        }
        header('Expires: ' . gmdate('D, d M Y H:i:s', 0) . ' GMT');
        header("Content-Type: application/download; charset=iso-8859-1");
        header("Content-Disposition: attachment; filename=\"$filename\"");
    }

    /**
     * Print a row of cells as SYLK records.
     *
     * See https://en.wikipedia.org/wiki/Symbolic_Link_(SYLK).
     *
     * @param array $data
     * @return void
     */
    public function dump_row(array $data): void {
        $col = 1;

        foreach ($data as $datum) {
            $datum = htmlspecialchars_decode(strip_tags(nl2br(str_replace('"', "'", (string) $datum))));

            if (preg_match('!!u', $datum)) {
                // The file is ISO-8859-1, see the Content-Type header.
                $datum = iconv("UTF-8", "ISO-8859-1//TRANSLIT", $datum);
            }

            // A new line would start a new record and a semicolon a new field, such as a formula: SYLK escapes
            // semicolons by doubling them, and the rest of the control characters have no place in a cell.
            $datum = str_replace(';', ';;', preg_replace('/[\x00-\x1F\x7F]+/', ' ', $datum));

            echo "C;Y{$this->row};X$col;K\"$datum\"\n";

            ++$col;
        }

        ++$this->row;
    }
}
