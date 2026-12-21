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
 * Unit tests for the message shown when a SQL report query fails
 *
 * @package    block_configurable_reports
 * @copyright  2026 Juan Leyva
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_configurable_reports;

use advanced_testcase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/locallib.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/plugin.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/report.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/reports/sql/report.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/components/customsql/form.php');

/**
 * Tests for report_sql::get_query_failed_message() and the report form that shows it
 *
 * @package    block_configurable_reports
 * @covers     \report_sql
 * @covers     \customsql_form
 */
#[CoversClass(\report_sql::class)]
#[CoversClass(\customsql_form::class)]
final class sql_error_message_test extends advanced_testcase {

    /** @var string Query that fails with a database error naming what the query holds */
    private const FAILING_QUERY = 'SELECT crunknowncolumn FROM prefix_user';

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // SQL report queries refuse to run in an open transaction, and on PostgreSQL the test would run in one,
        // to undo its changes by rolling it back.
        $this->preventResetByRollback();
        $this->setAdminUser();
    }

    /**
     * Both SQL Security modes, each with developer debugging off and on.
     *
     * @return array
     */
    public static function modes_provider(): array {
        return [
            'high security' => [true, false],
            'high security, developer debugging' => [true, true],
            'low security' => [false, false],
            'low security, developer debugging' => [false, true],
        ];
    }

    /**
     * The form shows the database error only to developers.
     *
     * @dataProvider modes_provider
     * @param bool $highsecurity
     * @param bool $debugdeveloper
     */
    #[DataProvider('modes_provider')]
    public function test_form_hides_database_error(bool $highsecurity, bool $debugdeveloper): void {
        global $CFG, $DB, $SITE, $USER;

        set_config('sqlsecurity', (int) $highsecurity, 'block_configurable_reports');
        $CFG->debugdeveloper = $debugdeveloper;

        $report = (object) [
            'courseid' => $SITE->id, 'ownerid' => $USER->id, 'visible' => 1, 'name' => 'Errors', 'summary' => '',
            'type' => 'sql', 'components' => cr_serialize([]), 'remote' => 0,
        ];
        $report->id = $DB->insert_record('block_configurable_reports', $report);
        $form = new \customsql_form(null, ['reportclass' => new \report_sql($report)]);

        $errors = $form->validation(['querysql' => self::FAILING_QUERY], []);

        $this->assertArrayHasKey('querysql', $errors);
        if ($debugdeveloper) {
            $this->assertStringContainsString('crunknowncolumn', $errors['querysql']);
        } else {
            $this->assertSame(get_string('queryfailedgeneric', 'block_configurable_reports'), $errors['querysql']);
        }
    }

    /**
     * The database error shown to developers is escaped.
     */
    public function test_message_is_escaped(): void {
        global $CFG;

        $CFG->debugdeveloper = true;
        $e = new \dml_read_exception('<script>alert(1)</script>');

        $message = \report_sql::get_query_failed_message($e);

        $this->assertStringNotContainsString('<script>', $message);
        $this->assertStringContainsString('&lt;script&gt;', $message);
    }
}
