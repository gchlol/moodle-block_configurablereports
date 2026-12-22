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
 * Configurable Reports a Moodle block for creating customizable reports
 *
 * @copyright  2020 Juan Leyva <juan@moodle.com>
 * @package    block_configurable_reports
 * @author     Juan leyva <http://www.twitter.com/jleyvadelgado>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
defined('MOODLE_INTERNAL') || die;
require_once($CFG->dirroot . '/blocks/configurable_reports/plugin.class.php');

/**
 * Class plugin_line
 *
 * @package   block_configurable_reports
 * @author    Juan leyva <http://www.twitter.com/jleyvadelgado>
 */
class plugin_line extends plugin_base {

    /**
     * Init
     *
     * @return void
     */
    public function init(): void {
        $this->fullname = get_string('line', 'block_configurable_reports');
        $this->form = true;
        $this->ordering = true;
        $this->reporttypes = ['timeline', 'sql', 'timeline'];
    }

    /**
     * Summary
     *
     * @param object $data
     * @return string
     */
    public function summary(object $data): string {
        return get_string('linesummary', 'block_configurable_reports');
    }


    /**
     * Build the chart of the report rows.
     *
     * Each value of the serie column is a line, which has the value of the Y axis column at each value of the
     * X axis column.
     *
     * @param string $id The id of the chart in the report.
     * @param object $data The plugin configuration.
     * @param array $finalreport The report rows.
     * @return \core\chart_base|null Null when there is nothing to chart.
     */
    public function execute($id, $data, $finalreport) {
        if (!$finalreport) {
            return null;
        }

        // The form counts the columns from 1, as 0 is its "Choose" option.
        $xaxis = (int) $data->xaxis - 1;
        $yaxis = (int) $data->yaxis - 1;
        $serieid = (int) $data->serieid - 1;
        $group = !empty($data->group);

        $labels = [];
        $names = [];
        $points = [];
        $minvalue = 0;
        foreach ($finalreport as $r) {
            $label = cr_chart_text($r[$xaxis] ?? '');
            $name = cr_chart_text($r[$serieid] ?? '');
            $hash = md5(core_text::strtolower($name));
            $val = (isset($r[$yaxis]) && is_numeric($r[$yaxis])) ? (float) $r[$yaxis] : 0;

            $labels[$label] = $label;
            $names[$hash] = $names[$hash] ?? $name;
            if ($group && isset($points[$hash][$label])) {
                $val += $points[$hash][$label];
            }
            $points[$hash][$label] = $val;
            $minvalue = min($minvalue, $val);
        }

        $chart = new \core\chart_line();
        $chart->set_labels(array_map('strval', array_values($labels)));
        foreach ($points as $hash => $serie) {
            // A line has no point where the report has no row for it.
            $values = [];
            foreach ($labels as $label) {
                $values[] = $serie[$label] ?? null;
            }
            // Without a serie column, every row is on one line, named after the Y axis.
            $name = $names[$hash] !== '' ? $names[$hash] : get_string('yaxis', 'block_configurable_reports');
            $chart->add_series(new \core\chart_series($name, $values));
        }

        // The scale starts at zero, or lower when there are negative values.
        $yaxisobject = new \core\chart_axis();
        $yaxisobject->set_min($minvalue);
        $chart->set_yaxis($yaxisobject);

        return $chart;
    }

}
