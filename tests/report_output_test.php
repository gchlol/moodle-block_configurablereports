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
 * Unit tests for how a report is printed and how its charts are drawn
 *
 * @package    block_configurable_reports
 * @copyright  2026 Juan Leyva
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_configurable_reports;

use advanced_testcase;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/blocks/configurable_reports/locallib.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/report.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/reports/users/report.class.php');

/**
 * Tests for report_base::print_template() and the chart helpers
 *
 * @package    block_configurable_reports
 * @covers     \report_base::print_template
 * @covers     \report_base::chart_font
 * @covers     \report_base::chart_text
 */
#[CoversClass(\report_base::class)]
final class report_output_test extends advanced_testcase {

    /**
     * A users report holding three rows, ready to print.
     *
     * @param array $config Report settings to change.
     * @return \report_users
     */
    private function report(array $config = []): \report_users {
        global $SITE, $USER;

        $report = new \report_users((object) ($config + [
            'id' => 0,
            'courseid' => $SITE->id,
            'ownerid' => $USER->id,
            'type' => 'users',
            'name' => 'Test report',
            'summary' => '',
            'components' => '',
            'export' => '',
            'remote' => 0,
            'global' => 1,
            'pagination' => 0,
            'jsordering' => 0,
            'displaytotalrecords' => 1,
            'displayprintbutton' => 0,
        ]));

        $table = new \stdClass();
        $table->head = ['id', 'name'];
        $table->data = [['1', 'Alice'], ['2', 'Bob'], ['3', 'Carol']];
        $report->finalreport = (object) ['table' => $table, 'calcs' => (object) ['data' => []]];

        return $report;
    }

    /**
     * Print a report with a template that splits a table across its header, records and footer.
     *
     * @param \report_users $report
     * @param string $header
     * @return string
     */
    private function print_template(\report_users $report, string $header = '<table><tr><th>id</th></tr>'): string {
        global $PAGE;

        $template = (object) [
            'header' => $header,
            'record' => '<tr><td>[[id]]</td><td>[[name]]</td></tr>',
            'footer' => '</table>',
        ];

        ob_start();
        $report->print_template($template, $PAGE);
        return ob_get_clean();
    }

    /**
     * CONTRIB-8014: the record count goes after the footer, not between the header and the records,
     * where it breaks the markup the template opens in its header.
     */
    public function test_template_prints_the_record_count_after_the_footer(): void {
        $this->resetAfterTest();

        $html = $this->print_template($this->report());

        $this->assertStringContainsString('Total record count = 3', $html);
        $this->assertGreaterThan(strpos($html, '</table>'), strpos($html, 'Total record count'));
        $this->assertLessThan(strpos($html, 'Total record count'), strpos($html, 'Carol'));
    }

    /**
     * The count is the number of records, with or without pagination, and not 0 when nothing is paged.
     */
    public function test_template_counts_all_records_when_paginated(): void {
        $this->resetAfterTest();

        $html = $this->print_template($this->report(['pagination' => 2]));

        $this->assertStringContainsString('Total record count = 3', $html);
        $this->assertStringContainsString('Bob', $html);
        $this->assertStringNotContainsString('Carol', $html);
    }

    /**
     * A template can place the count itself, and then it is not printed a second time.
     */
    public function test_template_can_place_the_record_count(): void {
        $this->resetAfterTest();

        $html = $this->print_template($this->report(), '<p>Records: ##totalrecords##</p><table>');

        $this->assertStringContainsString('Records: 3', $html);
        $this->assertStringNotContainsString('Total record count', $html);
    }

    /**
     * Turning off the total records setting hides the count.
     */
    public function test_template_respects_the_total_records_setting(): void {
        $this->resetAfterTest();

        $html = $this->print_template($this->report(['displaytotalrecords' => 0]));

        $this->assertStringNotContainsString('Total record count', $html);
    }

    /**
     * CONTRIB-7858: Cyrillic and Hebrew are drawn with core's font, which has their glyphs, and Arabic with Cairo.
     */
    public function test_chart_font_covers_the_script_of_the_texts(): void {
        global $CFG;

        $this->assertSame("$CFG->libdir/default.ttf", \report_base::chart_font(['Інше', 'У світі', 'Other']));
        $this->assertSame("$CFG->libdir/default.ttf", \report_base::chart_font(['שלום']));
        $this->assertSame("$CFG->libdir/default.ttf", \report_base::chart_font([]));
        $this->assertStringEndsWith('/lib/pChart2/fonts/Cairo-Regular.ttf', \report_base::chart_font(['Other', 'مرحبا']));
    }

    /**
     * Hebrew is reversed for GD, and nothing else is, Cyrillic included.
     */
    public function test_chart_text_only_reverses_hebrew(): void {
        $report = $this->report();

        $this->assertSame('У світі', $report->chart_text('У світі'));
        $this->assertSame('Other', $report->chart_text('Other'));
        $this->assertSame('םולש', $report->chart_text('שלום'));
    }


    /**
     * The summary is formatted in the format it was saved in.
     */
    public function test_summary_uses_its_format(): void {
        global $PAGE;

        $this->resetAfterTest();
        $PAGE->set_url('/blocks/configurable_reports/viewreport.php');

        $markdown = $this->report(['summary' => '**bold**', 'summaryformat' => FORMAT_MARKDOWN]);
        $this->assertStringContainsString('<strong>bold</strong>', $markdown->format_summary($PAGE));

        $plain = $this->report(['summary' => '<b>tag</b>', 'summaryformat' => FORMAT_PLAIN]);
        $this->assertStringContainsString('&lt;b&gt;tag&lt;/b&gt;', $plain->format_summary($PAGE));

        $html = $this->report(['summary' => '<p onclick="alert(1)">Text</p>', 'summaryformat' => FORMAT_HTML]);
        $this->assertStringNotContainsString('onclick', $html->format_summary($PAGE));
    }

    /**
     * The print link is handled by the AMD module, not by an inline script or a javascript: URL.
     */
    public function test_print_link_has_no_inline_javascript(): void {
        global $PAGE;

        $this->resetAfterTest();
        $PAGE->set_url('/blocks/configurable_reports/viewreport.php');

        ob_start();
        $this->report(['displayprintbutton' => 1, 'lastexecutiontime' => 0])->print_report_page($PAGE);
        $html = ob_get_clean();

        $this->assertStringContainsString('data-action="block_configurable_reports-print"', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('block_configurable_reports/main', $PAGE->requires->get_end_code());
    }
}
