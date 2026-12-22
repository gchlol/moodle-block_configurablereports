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
 * Class plugin_pie
 *
 * @package   block_configurable_reports
 * @author    Juan leyva <http://www.twitter.com/jleyvadelgado>
 */
class plugin_pie extends plugin_base {

    /**
     * Init
     *
     * @return void
     */
    public function init(): void {
        $this->fullname = get_string('pie', 'block_configurable_reports');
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
        return get_string('piesummary', 'block_configurable_reports');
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

        // The name and value of each slice, keyed by the name when rows with the same name make one slice.
        $names = [];
        $values = [];
        foreach ($finalreport as $r) {
            $name = cr_chart_text($r[$data->areaname] ?? '');
            $value = (isset($r[$data->areavalue]) && is_numeric($r[$data->areavalue])) ? (float) $r[$data->areavalue] : 0;

            if ($data->areaname == $data->areavalue) {
                // The slices count the rows of each name.
                $key = md5(core_text::strtolower($name));
                $value = 1.0;
            } else if (empty($data->group)) {
                $key = count($names);
            } else {
                $key = md5(core_text::strtolower($name));
            }

            if (isset($names[$key])) {
                $values[$key] += $value;
            } else {
                $names[$key] = $name;
                $values[$key] = $value;
            }
        }
        $names = array_values($names);

        $serie = new \core\chart_series(get_string('pie', 'block_configurable_reports'), array_values($values));
        $colors = $this->get_colors($data, $names);
        if ($colors) {
            // The pie chart replaces the colors of a serie that has no color of its own.
            $serie->set_color(reset($colors));
            $serie->set_colors($colors);
        }

        $chart = new \core\chart_pie();
        $chart->set_labels($names);
        $chart->add_series($serie);

        return $chart;
    }

    /**
     * The color of each slice: the one set for its name, else the next of the palette, else the site's chart colors.
     *
     * @param object $data The plugin configuration.
     * @param array $names The names of the slices.
     * @return array The CSS colors, or none when the configuration sets none.
     */
    protected function get_colors(object $data, array $names): array {
        global $CFG;

        $mappedcolors = [];
        foreach ($data->piechart_label ?? [] as $i => $label) {
            if (!empty($label) && !empty($data->piechart_label_color[$i])) {
                $mappedcolors[$label] = '#' . ltrim(trim($data->piechart_label_color[$i]), '#');
            }
        }

        $palette = [];
        foreach (explode("\n", $data->generalcolorpalette ?? '') as $color) {
            $color = ltrim(trim($color), '#');
            if ($color !== '') {
                $palette[] = '#' . $color;
            }
        }

        if (!$mappedcolors && !$palette) {
            return [];
        }

        // The colors core picks for the slices without one.
        $defaults = !empty($CFG->chart_colorset) ? $CFG->chart_colorset : ['#f3c300', '#875692', '#f38400', '#a1caf1',
            '#be0032', '#c2b280', '#7f180d', '#008856', '#e68fac', '#0067a5'];

        $colors = [];
        $unmappedindex = 0;
        foreach ($names as $i => $name) {
            if (isset($mappedcolors[$name])) {
                $colors[] = $mappedcolors[$name];
            } else if ($unmappedindex < count($palette)) {
                $colors[] = $palette[$unmappedindex++];
            } else {
                $colors[] = $defaults[$i % count($defaults)];
            }
        }

        return $colors;
    }

}
