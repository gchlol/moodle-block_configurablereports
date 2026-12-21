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
 * Unit tests for the settings that allow SQL reports to write data
 *
 * @package    block_configurable_reports
 * @copyright  2026 Juan Leyva
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_configurable_reports;

use advanced_testcase;
use block_configurable_reports\check\sql_execution;
use block_configurable_reports\local\sql_security;
use core\check\result;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/blocks/configurable_reports/locallib.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/plugin.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/report.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/reports/sql/report.class.php');

/**
 * Tests for sql_security::is_execution_enabled() and the places that rely on it
 *
 * @package    block_configurable_reports
 * @covers     \block_configurable_reports\local\sql_security
 * @covers     \block_configurable_reports\check\sql_execution
 */
#[CoversClass(sql_security::class)]
#[CoversClass(sql_execution::class)]
final class sql_execution_test extends advanced_testcase {

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // SQL report queries refuse to run in an open transaction, and on PostgreSQL the test would run in one,
        // to undo its changes by rolling it back.
        $this->preventResetByRollback();
    }

    /**
     * The four combinations of the two settings.
     *
     * @return array
     */
    public static function settings_provider(): array {
        return [
            'security on, config.php off' => [true, false, false],
            'security on, config.php on' => [true, true, false],
            'security off, config.php off' => [false, false, false],
            'security off, config.php on' => [false, true, true],
        ];
    }

    /**
     * Writes need both settings, and the query check, the security check and the settings page agree on it.
     *
     * @dataProvider settings_provider
     * @param bool $sqlsecurity
     * @param bool $configexecution
     * @param bool $expected
     */
    #[DataProvider('settings_provider')]
    public function test_execution_enabled(bool $sqlsecurity, bool $configexecution, bool $expected): void {
        global $CFG;

        set_config('sqlsecurity', (int) $sqlsecurity, 'block_configurable_reports');
        $CFG->block_configurable_reports_enable_sql_execution = (int) $configexecution;

        $this->assertSame($expected, sql_security::is_execution_enabled());

        $error = \report_sql::get_query_security_error('INSERT INTO prefix_block_configurable_reports_test (id) VALUES (1)');
        if ($expected) {
            $this->assertNull($error);
        } else {
            $this->assertNotNull($error);
        }

        $check = new sql_execution();
        $this->assertSame($expected ? result::WARNING : result::OK, $check->get_result()->get_status());

        $state = sql_security::get_execution_state();
        if ($expected) {
            $this->assertSame(get_string('sqlexecutionstate_enabled', 'block_configurable_reports'), $state);
        } else if ($configexecution) {
            $this->assertSame(get_string('sqlexecutionstate_securityon', 'block_configurable_reports'), $state);
        } else {
            $this->assertSame(get_string('sqlexecutionstate_disabled', 'block_configurable_reports'), $state);
        }
    }

    /**
     * With the remote database set, statements that write data run there too, never on the Moodle database.
     */
    public function test_writes_use_remote_database(): void {
        global $CFG, $DB, $SITE, $USER;

        set_config('sqlsecurity', 0, 'block_configurable_reports');
        $CFG->block_configurable_reports_enable_sql_execution = 1;
        foreach (['dbhost' => 'remotehost', 'dbname' => 'remote', 'dbuser' => 'reports', 'dbpass' => 'secret'] as $name => $value) {
            set_config($name, $value, 'block_configurable_reports');
        }

        $sql = "INSERT INTO prefix_config_plugins (plugin, name, value) VALUES ('block_configurable_reports', 'remotetest', '1')";
        $remotedb = $this->createMock(\moodle_database::class);
        $remotedb->expects($this->once())->method('execute')
            ->with(str_replace('prefix_', $CFG->prefix, $sql))->willReturn(true);
        $connection = new \ReflectionProperty(\report_base::class, 'remotedbconnection');
        $connection->setAccessible(true);
        $connection->setValue(null, $remotedb);

        $this->setAdminUser();
        $report = (object) [
            'courseid' => $SITE->id, 'ownerid' => $USER->id, 'visible' => 1, 'name' => 'Remote write', 'summary' => '',
            'type' => 'sql', 'components' => cr_serialize([]), 'remote' => 0,
        ];
        $report->id = $DB->insert_record('block_configurable_reports', $report);
        try {
            (new \report_sql($DB->get_record('block_configurable_reports', ['id' => $report->id])))->execute_query($sql);
        } finally {
            $connection->setValue(null, null);
        }

        $this->assertFalse(get_config('block_configurable_reports', 'remotetest'));
    }
}
