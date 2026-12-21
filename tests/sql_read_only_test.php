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
 * Unit tests for running SQL report queries read only
 *
 * @package    block_configurable_reports
 * @copyright  2026 Juan Leyva
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_configurable_reports;

use advanced_testcase;
use block_configurable_reports\local\sql_security;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/blocks/configurable_reports/locallib.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/plugin.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/report.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/reports/sql/report.class.php');

/**
 * Tests for sql_security::run_read_only() and report_sql::execute_query()
 *
 * @package    block_configurable_reports
 * @covers     \block_configurable_reports\local\sql_security
 * @covers     \report_sql
 */
#[CoversClass(sql_security::class)]
#[CoversClass(\report_sql::class)]
final class sql_read_only_test extends advanced_testcase {

    protected function setUp(): void {
        global $DB;

        parent::setUp();
        $this->resetAfterTest();
        // SQL report queries refuse to run in an open transaction, and on PostgreSQL the test would run in one,
        // to undo its changes by rolling it back.
        $this->preventResetByRollback();

        if (!sql_security::is_read_only_supported($DB)) {
            $this->markTestSkipped('Queries cannot run read only on ' . $DB->get_dbfamily());
        }
        set_config('readonlytest', 'original', 'block_configurable_reports');
    }

    /**
     * The value the tests try to change.
     *
     * @return string
     */
    private function get_value(): string {
        global $DB;

        return $DB->get_field('config_plugins', 'value', ['plugin' => 'block_configurable_reports', 'name' => 'readonlytest']);
    }

    /**
     * Change the value.
     *
     * @return void
     */
    private function write(): void {
        global $DB;

        $DB->execute("UPDATE {config_plugins} SET value = 'changed' WHERE plugin = ? AND name = ?",
            ['block_configurable_reports', 'readonlytest']);
    }

    /**
     * The database refuses a change made while the query runs, and accepts changes again after.
     */
    public function test_run_read_only_refuses_writes(): void {
        global $DB;

        try {
            sql_security::run_read_only($DB, function() {
                $this->write();
            });
            $this->fail('The database accepted a change in a read only query');
        } catch (\dml_exception $e) {
            $this->assertInstanceOf(\dml_write_exception::class, $e);
        }
        $this->assertSame('original', $this->get_value());

        // The session is read write again, even though the query failed.
        $this->write();
        $this->assertSame('changed', $this->get_value());
    }

    /**
     * On PostgreSQL, a DO block cannot change data either.
     */
    public function test_run_read_only_refuses_do_block(): void {
        global $DB;

        if ($DB->get_dbfamily() !== 'postgres') {
            $this->markTestSkipped('DO blocks are PostgreSQL only');
        }

        // The semicolon is escaped because moodle_database::execute() refuses them.
        $sql = "DO E'BEGIN UPDATE {config_plugins} SET value = ''changed'' WHERE name = ''readonlytest''\\x3b END'";
        try {
            sql_security::run_read_only($DB, function() use ($DB, $sql) {
                $DB->execute($sql);
            });
            $this->fail('The database accepted a change in a read only query');
        } catch (\dml_exception $e) {
            $this->assertInstanceOf(\dml_write_exception::class, $e);
        }
        $this->assertSame('original', $this->get_value());
    }

    /**
     * Report queries return their rows, and leave the session read write.
     */
    public function test_execute_query_reads(): void {
        global $DB, $SITE, $USER;

        $this->setAdminUser();
        $report = (object) [
            'courseid' => $SITE->id, 'ownerid' => $USER->id, 'visible' => 1, 'name' => 'Read only', 'summary' => '',
            'type' => 'sql', 'components' => cr_serialize([]), 'remote' => 0,
        ];
        $report->id = $DB->insert_record('block_configurable_reports', $report);
        $reportclass = new \report_sql($DB->get_record('block_configurable_reports', ['id' => $report->id]));

        $rs = $reportclass->execute_query("SELECT value FROM prefix_config_plugins
                                            WHERE plugin = 'block_configurable_reports' AND name = 'readonlytest'");
        $rows = iterator_to_array($rs, false);
        $rs->close();
        $this->assertSame('original', $rows[0]->value);

        $columns = $reportclass->get_column_names();
        $this->assertSame([], $columns);

        $this->write();
        $this->assertSame('changed', $this->get_value());
    }

    /**
     * A transaction already open cannot be made read only, so the query is not run in one.
     */
    public function test_run_read_only_refuses_transaction(): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            sql_security::run_read_only($DB, function() {
                $this->write();
            });
            $this->fail('The query ran in a read write transaction');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('transaction', $e->getMessage());
        } finally {
            $transaction->allow_commit();
        }
        $this->assertSame('original', $this->get_value());
    }
}
