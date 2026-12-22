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
 * Unit tests for the report charts
 *
 * @package    block_configurable_reports
 * @copyright  2026 Juan Leyva
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_configurable_reports;

use advanced_testcase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/blocks/configurable_reports/locallib.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/plugin.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/components/plot/bar/plugin.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/components/plot/line/plugin.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/components/plot/pie/plugin.class.php');

/**
 * Tests for the plot plugins, which build the charts with the Charts API
 *
 * @package    block_configurable_reports
 * @covers     \plugin_bar
 * @covers     \plugin_line
 * @covers     \plugin_pie
 * @covers     ::cr_chart_text
 */
#[CoversClass(\plugin_bar::class)]
#[CoversClass(\plugin_line::class)]
#[CoversClass(\plugin_pie::class)]
#[CoversFunction('cr_chart_text')]
final class charts_test extends advanced_testcase {

    /**
     * The chart a plot plugin builds for the rows.
     *
     * @param string $plot
     * @param object $formdata
     * @param array $rows
     * @return \core\chart_base|null
     */
    private function chart(string $plot, object $formdata, array $rows): ?\core\chart_base {
        $classname = cr_require_component_plugin('plot', $plot);
        $plugin = new $classname((object) ['id' => 7, 'courseid' => SITEID, 'type' => 'sql']);

        return $plugin->execute('g1', $formdata, $rows);
    }

    /**
     * The values of each serie of a chart, keyed by its label.
     *
     * @param \core\chart_base $chart
     * @return array
     */
    private function series(\core\chart_base $chart): array {
        $series = [];
        foreach ($chart->get_series() as $serie) {
            $series[$serie->get_label()] = $serie->get_values();
        }

        return $series;
    }

    /**
     * A report without rows has no chart.
     */
    public function test_no_rows_no_chart(): void {
        $this->assertNull($this->chart('bar', (object) ['label_field' => '0,Name', 'value_fields' => ['1,Count']], []));
        $this->assertNull($this->chart('line', (object) ['xaxis' => 1, 'yaxis' => 2, 'serieid' => 1], []));
        $this->assertNull($this->chart('pie', (object) ['areaname' => 0, 'areavalue' => 1], []));
    }

    /**
     * The bar chart has a bar per row, labelled with plain text, and a serie per value column.
     */
    public function test_bar_chart(): void {
        $chart = $this->chart('bar', (object) ['label_field' => '0,Name', 'value_fields' => ['1,Count', '2,Total']],
            [['<a href="#">Ada &amp; Co</a>', 3, 'n/a'], ['Bob', '5', 7]]);
        $this->assertDebuggingCalled("moodle:configurable_reports:bar:  substituting 0 for non-numeric value 'n/a'");

        $this->assertInstanceOf(\core\chart_bar::class, $chart);
        $this->assertSame(['Ada & Co', 'Bob'], $chart->get_labels());
        $this->assertSame(['Count' => [3.0, 5.0], 'Total' => [0.0, 7.0]], $this->series($chart));
    }

    /**
     * Bar charts of SQL reports saved with column indexes only name their series after the column.
     */
    public function test_bar_chart_with_index_only_fields(): void {
        $chart = $this->chart('bar', (object) ['label_field' => '0', 'value_fields' => '1'], [['Ada', 3], ['Bob', 5]]);

        $column = get_string('column', 'block_configurable_reports');
        $this->assertSame(['Ada', 'Bob'], $chart->get_labels());
        $this->assertSame([$column . ' 2' => [3.0, 5.0]], $this->series($chart));
    }

    /**
     * The line chart has a line per value of the serie column, with a point at each value of the X axis column.
     */
    public function test_line_chart(): void {
        $formdata = (object) ['xaxis' => 1, 'serieid' => 2, 'yaxis' => 3];
        $rows = [['2024', 'Ada', 3], ['2025', 'Ada', 5], ['2025', 'Bob', -1], ['2025', 'ada', 2]];

        $chart = $this->chart('line', $formdata, $rows);
        $this->assertInstanceOf(\core\chart_line::class, $chart);
        $this->assertSame(['2024', '2025'], $chart->get_labels());
        // Bob has no row for 2024, and the last row of a point wins.
        $this->assertSame(['Ada' => [3.0, 2.0], 'Bob' => [null, -1.0]], $this->series($chart));
        $this->assertSame(-1.0, $chart->get_yaxis(0)->get_min());

        // Grouped, the rows of a point add up.
        $formdata->group = 1;
        $chart = $this->chart('line', $formdata, $rows);
        $this->assertSame(['Ada' => [3.0, 7.0], 'Bob' => [null, -1.0]], $this->series($chart));

        // Without a serie column, the rows make one line, named after the Y axis.
        $chart = $this->chart('line', (object) ['xaxis' => 1, 'serieid' => 0, 'yaxis' => 3], $rows);
        $this->assertSame([get_string('yaxis', 'block_configurable_reports') => [3.0, 2.0]], $this->series($chart));
    }

    /**
     * The pie chart has a slice per row, or per name when grouped or counting rows.
     */
    public function test_pie_chart(): void {
        $rows = [['Ada', 3], ['Bob', 5], ['Ada', 1]];

        $chart = $this->chart('pie', (object) ['areaname' => 0, 'areavalue' => 1], $rows);
        $this->assertInstanceOf(\core\chart_pie::class, $chart);
        $this->assertSame(['Ada', 'Bob', 'Ada'], $chart->get_labels());
        $this->assertSame([3.0, 5.0, 1.0], $chart->get_series()[0]->get_values());
        $this->assertSame([], $chart->get_series()[0]->get_colors());

        $chart = $this->chart('pie', (object) ['areaname' => 0, 'areavalue' => 1, 'group' => 1], $rows);
        $this->assertSame(['Ada', 'Bob'], $chart->get_labels());
        $this->assertSame([4.0, 5.0], $chart->get_series()[0]->get_values());

        $chart = $this->chart('pie', (object) ['areaname' => 0, 'areavalue' => 0], $rows);
        $this->assertSame(['Ada', 'Bob'], $chart->get_labels());
        $this->assertSame([2.0, 1.0], $chart->get_series()[0]->get_values());
    }

    /**
     * Slices take the color set for their name, then the colors of the palette, then the default ones.
     */
    public function test_pie_chart_colors(): void {
        $chart = $this->chart('pie', (object) [
            'areaname' => 0,
            'areavalue' => 1,
            'piechart_label' => ['Bob', ''],
            'piechart_label_color' => ['#ff0000', ''],
            'generalcolorpalette' => "#00ff00\r\n",
        ], [['Ada', 3], ['Bob', 5], ['Cy', 1]]);

        $serie = $chart->get_series()[0];
        $this->assertSame(['#00ff00', '#ff0000', '#f38400'], $serie->get_colors());
        $this->assertTrue($serie->has_colored_values());
        $this->assertSame('#00ff00', $serie->get_color());
    }

    /**
     * The report shows its charts with the Charts API.
     */
    public function test_report_renders_the_charts(): void {
        global $CFG, $PAGE;
        require_once($CFG->dirroot . '/blocks/configurable_reports/report.class.php');
        require_once($CFG->dirroot . '/blocks/configurable_reports/reports/sql/report.class.php');

        $this->resetAfterTest();
        $PAGE->set_url('/blocks/configurable_reports/viewreport.php');

        $components = ['plot' => ['elements' => [[
            'id' => 'g1',
            'pluginname' => 'bar',
            'formdata' => (object) ['label_field' => '0,Name', 'value_fields' => ['1,Count']],
        ]]]];
        $report = new \report_sql((object) ['id' => 7, 'courseid' => SITEID, 'type' => 'sql', 'name' => 'R',
            'components' => cr_serialize($components)]);
        $report->finalreport = (object) ['table' => (object) ['data' => [['Ada', 3], ['Bob', 5]]]];

        $html = $report->print_graphs(true);
        $this->assertStringContainsString('chart-area', $html);
        $this->assertStringNotContainsString('<img', $html);
    }
}
