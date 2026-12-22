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
 * Class plugin_bar
 *
 * @package   block_configurable_reports
 * @author    Juan leyva <http://www.twitter.com/jleyvadelgado>
 */
class plugin_bar extends plugin_base {

    /**
     * Init
     *
     * @return void
     */
    public function init(): void {
        $this->fullname = get_string('bar', 'block_configurable_reports');
        $this->form = true;
        $this->ordering = true;
        $this->reporttypes = ['courses', 'sql', 'users', 'timeline', 'categories'];
    }

    /**
     * Summary
     *
     * @param object $data
     * @return string
     */
    public function summary(object $data): string {
        return get_string('barsummary', 'block_configurable_reports');
    }


    /**
     * Build the chart of the report rows.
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

        [$labelidx] = $this->split_field($data->label_field);
        $valuefields = is_array($data->value_fields) ? $data->value_fields : [$data->value_fields];

        $labels = [];
        $series = [];
        foreach ($finalreport as $r) {
            $labels[] = cr_chart_text($r[$labelidx] ?? '');
            foreach ($valuefields as $valuefield) {
                [$idx, $name] = $this->split_field($valuefield);
                if ($idx == $labelidx) {
                    debugging("moodle:configurable_reports:bar:  refusing to chart label field", DEBUG_DEVELOPER);
                    continue;
                }

                $value = $r[$idx] ?? null;
                if (!is_numeric($value)) {
                    // Can't just skip. That would throw off the indexes if a column has bad values in some but not all rows.
                    debugging(
                        "moodle:configurable_reports:bar:  substituting 0 for non-numeric value '$value'",
                        DEBUG_DEVELOPER
                    );
                    $value = 0;
                }
                $series[$name][] = (float) $value;
            }
        }

        $chart = new \core\chart_bar();
        $chart->set_labels($labels);
        foreach ($series as $name => $values) {
            $chart->add_series(new \core\chart_series(cr_chart_text($name), $values));
        }

        return $chart;
    }

    /**
     * The index and name of a column, from the "index,name" a field stores.
     *
     * @param string|int $field
     * @return array
     */
    protected function split_field($field): array {
        $parts = explode(',', (string) $field, 2);
        $idx = (int) $parts[0];
        $name = $parts[1] ?? '';
        if ($name === '') {
            $name = get_string('column', 'block_configurable_reports') . ' ' . ($idx + 1);
        }

        return [$idx, $name];
    }

}
