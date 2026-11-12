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

namespace block_configurable_reports\local;

/**
 * What SQL reports are allowed to do on the database.
 *
 * @package    block_configurable_reports
 * @copyright  2026 Juan Leyva <juan@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sql_security {

    /**
     * Whether SQL reports may run statements that write data (INSERT and CREATE).
     *
     * It takes two settings: the SQL Security setting turned off, and
     * $CFG->block_configurable_reports_enable_sql_execution set in config.php. The second one cannot be changed from
     * the web, so whoever takes over an administrator account cannot turn writes on by themselves.
     *
     * @return bool
     */
    public static function is_execution_enabled(): bool {
        global $CFG;

        return !get_config('block_configurable_reports', 'sqlsecurity') &&
            !empty($CFG->block_configurable_reports_enable_sql_execution);
    }

    /**
     * Whether config.php sets $CFG->block_configurable_reports_enable_sql_execution.
     *
     * @return bool
     */
    public static function is_execution_allowed_in_config(): bool {
        global $CFG;

        return !empty($CFG->block_configurable_reports_enable_sql_execution);
    }

    /**
     * The description of the current state, shown with the SQL Security setting.
     *
     * @return string
     */
    public static function get_execution_state(): string {
        if (self::is_execution_enabled()) {
            return get_string('sqlexecutionstate_enabled', 'block_configurable_reports');
        }
        if (self::is_execution_allowed_in_config()) {
            return get_string('sqlexecutionstate_securityon', 'block_configurable_reports');
        }

        return get_string('sqlexecutionstate_disabled', 'block_configurable_reports');
    }
}
