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

    /**
     * Whether the remote database settings are filled in, so SQL reports run their queries there.
     *
     * @return bool
     */
    public static function is_remote_db_configured(): bool {
        foreach (['dbhost', 'dbname', 'dbuser', 'dbpass'] as $name) {
            if (empty(get_config('block_configurable_reports', $name))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether queries can be made read only on this database: PostgreSQL, MySQL and MariaDB.
     *
     * @param \moodle_database $db
     * @return bool
     */
    public static function is_read_only_supported(\moodle_database $db): bool {
        return in_array($db->get_dbfamily(), ['postgres', 'mysql'], true);
    }

    /**
     * Run a report query in read only transactions, so the database refuses any change to data it tries to make.
     *
     * The database then refuses changes whatever the query holds, in addition to the checks of the query itself. The
     * session is read only while the query runs, and read write again after. Each statement outside a transaction is a transaction of its own, so the query runs read only, and so do
     * the functions it calls.
     *
     * The query must be done when $query returns. It is for recordsets: MySQL buffers their results, and PostgreSQL
     * reads them at once, or, without a row limit, through a WITH HOLD cursor, filled when the statement declaring it
     * commits.
     *
     * On other databases nothing is changed. The security check warns about it, unless the remote database is set.
     *
     * @param \moodle_database $db
     * @param callable $query Runs the query on $db and returns what it returns.
     * @return mixed What $query returns.
     */
    public static function run_read_only(\moodle_database $db, callable $query) {
        if (!self::is_read_only_supported($db)) {
            return $query();
        }

        // A transaction already open stays read write, and it could not be made read only without breaking what the
        // code that opened it writes after.
        if ($db->is_transaction_started()) {
            throw new \coding_exception('SQL reports cannot run inside a database transaction, they could not run read only.');
        }

        $characteristics = $db->get_dbfamily() === 'postgres' ? 'SESSION CHARACTERISTICS AS TRANSACTION' : 'SESSION TRANSACTION';
        $db->execute("SET {$characteristics} READ ONLY");
        try {
            return $query();
        } finally {
            $db->execute("SET {$characteristics} READ WRITE");
        }
    }
}
