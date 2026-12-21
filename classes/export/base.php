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
 * A report export format
 *
 * Each format of the export folder has a class of the same name here, and its icon in export/<format>/pix.gif.
 *
 * @package    block_configurable_reports
 * @copyright  2020 Juan Leyva <juan@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class base {

    /**
     * Send the report as a file to download, and end the request.
     *
     * @param \stdClass $report The final report, with its name and table.
     * @return void
     */
    abstract public function export(\stdClass $report): void;

    /**
     * The exporter of a format.
     *
     * @param string $format
     * @return base|null Null for unknown formats.
     */
    public static function get(string $format): ?base {
        $classname = __NAMESPACE__ . '\\' . $format;
        if ($format === '' || !preg_match('/^[a-z]+$/', $format) || !class_exists($classname) ||
                !is_subclass_of($classname, self::class)) {
            return null;
        }

        return new $classname();
    }

    /**
     * The header and the rows of the report table as plain text, one row per line of a spreadsheet.
     *
     * @param object $table A html_table, or an object with its head and data.
     * @return array
     */
    protected function get_matrix(object $table): array {
        $matrix = [];

        if (!empty($table->head)) {
            foreach ($table->head as $key => $heading) {
                $matrix[0][$key] = $this->plain_text($heading);
            }
        }

        if (!empty($table->data)) {
            foreach ($table->data as $rkey => $row) {
                foreach ($row as $key => $item) {
                    $matrix[$rkey + 1][$key] = $this->plain_text($item);
                }
            }
        }

        return $matrix;
    }

    /**
     * A cell as plain text on one line.
     *
     * @param mixed $value
     * @return string
     */
    protected function plain_text($value): string {
        return str_replace("\n", ' ', htmlspecialchars_decode(strip_tags(nl2br(format_string($value)))));
    }

    /**
     * Write a matrix to a worksheet. Numbers go in as numbers so spreadsheets can sum and sort them. Values with
     * leading zeros, or too many digits for a float to hold exactly (such as ID numbers), stay text.
     *
     * @param \MoodleExcelWorksheet|\MoodleODSWorksheet $worksheet
     * @param array $matrix
     * @return void
     */
    protected function write_worksheet($worksheet, array $matrix): void {
        foreach ($matrix as $ri => $col) {
            foreach ($col as $ci => $cv) {
                if ($ri > 0 && preg_match('/^-?(0|[1-9]\d{0,14})(\.\d+)?$/', $cv)) {
                    $worksheet->write_number($ri, $ci, (float) $cv);
                } else {
                    $worksheet->write_string($ri, $ci, $cv);
                }
            }
        }
    }
}
