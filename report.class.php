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
require_once($CFG->dirroot . '/lib/evalmath/evalmath.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/plugin.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/locallib.php');

/**
 * Class report_base
 *
 * @package   block_configurable_reports
 * @author    Juan leyva <http://www.twitter.com/jleyvadelgado>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class report_base {

    /**
     * @var int How many ids to bind in one query before reading the table instead.
     */
    const MAX_BOUND_IDS = 30000;

    /**
     * @var int
     */
    public int $id = 0;

    /**
     * @var array
     */
    public array $components = [];

    /**
     * @var object
     */
    public $finalreport;

    /**
     * @var int
     */
    public int $totalrecords = 0;

    /**
     * @var bool Whether the report row limit stopped the report short of the full result set.
     */
    public bool $truncated = false;

    /**
     * @var int The row limit that was applied, when the report was truncated.
     */
    public int $rowlimit = 0;

    /**
     * @var object|null
     */
    public ?object $currentuser;

    /**
     * @var int
     */
    public int $currentcourse = 0;

    /**
     * @var int
     */
    public int $starttime = 0;

    /**
     * @var int
     */
    public int $endtime = 0;

    /**
     * @var string
     */
    public string $sql = '';

    /**
     * @var null
     */
    public $filterform = null;

    /**
     * @var array|null The filter values of the request, see get_filter_params().
     */
    protected ?array $filterparams = null;

    /**
     * @var int
     */
    public int $currentcourseid = 0;

    /**
     * @var false|mixed|stdClass
     */
    public ?object $config;

    /**
     * @var moodle_database|null The connection to the remote database, shared by the reports of the request.
     */
    private static ?moodle_database $remotedbconnection = null;

    /**
     * reports_base
     *
     * @param object|int $report
     * @return void
     */
    public function reports_base($report): void {
        global $DB, $CFG, $USER, $remotedb;

        if (is_numeric($report)) {
            $this->config = $DB->get_record('block_configurable_reports', ['id' => $report]);
        } else {
            $this->config = $report;
        }

        // Reports imported before the import checked the report type may have plugins that do not support it.
        if (!empty($this->config->components) && !empty($this->config->type)) {
            $components = cr_unserialize($this->config->components);
            $supported = cr_remove_unsupported_component_plugins($components, $this->config);
            if ($supported != $components) {
                $this->config->components = cr_serialize($supported);
            }
        }

        $this->currentuser = $USER;
        $this->currentcourseid = $this->config->courseid;
        $this->init();

        // Reports that ask for it read from the remote database set in the plugin settings. SQL reports always do when
        // it is set, whatever the report says: their author must not be able to move them back to the Moodle database.
        $remotedb = $DB;
        if (!empty($this->config->remote) || ($this->config->type ?? '') === 'sql') {
            $remotedb = self::get_remote_connection() ?? $DB;
        }
    }

    /**
     * The connection to the remote database set in the plugin settings, if they are filled in.
     *
     * @return moodle_database|null
     */
    protected static function get_remote_connection(): ?moodle_database {
        global $DB, $CFG;

        if (!\block_configurable_reports\local\sql_security::is_remote_db_configured()) {
            return null;
        }

        // Connect once per request, not every time a report object is built.
        if (self::$remotedbconnection === null) {
            $dbclass = get_class($DB);
            $connection = new $dbclass();
            $connection->connect(
                get_config('block_configurable_reports', 'dbhost'),
                get_config('block_configurable_reports', 'dbuser'),
                get_config('block_configurable_reports', 'dbpass'),
                get_config('block_configurable_reports', 'dbname'),
                $CFG->prefix
            );
            self::$remotedbconnection = $connection;
        }

        return self::$remotedbconnection;
    }

    /**
     * __construct
     *
     * @param object|int $report
     */
    public function __construct($report) {
        $this->reports_base($report);
    }

    /**
     * Check permissions
     *
     * @param int $userid
     * @param context $context
     * @return bool|mixed|null
     */
    public function check_permissions(int $userid, context $context) {
        global $CFG;

        // Managing a report is only checked in its own course, a global report runs in the caller's course too.
        $homecontext = $this->get_home_context();
        if ($homecontext) {
            if (has_capability('block/configurable_reports:manageownreports', $homecontext, $userid) &&
                    $this->config->ownerid == $userid) {
                return true;
            }

            if (has_capability('block/configurable_reports:managereports', $homecontext, $userid)) {
                return true;
            }
        }

        if (empty($this->config->visible)) {
            return false;
        }

        $components = cr_unserialize($this->config->components);
        $permissions = $components['permissions'] ?? [];

        if (empty($permissions['elements'])) {
            return has_capability('block/configurable_reports:viewreports', $context);
        }

        $i = 1;
        $cond = [];
        foreach ($permissions['elements'] as $p) {

            $classname = cr_require_component_plugin('permissions', $p['pluginname']);
            $class = new $classname($this->config);
            $cond[$i] = $class->execute($userid, $context, $p['formdata']);
            $i++;
        }

        if (count($cond) === 1) {
            return $cond[1];
        }

        $m = new EvalMath;
        $orig = $dest = [];

        if (isset($permissions['config']->conditionexpr)) {
            $logic = trim($permissions['config']->conditionexpr);
            // Security
            // No more than: conditions * 10 chars.
            $logic = substr($logic, 0, count($permissions['elements']) * 10);
            $logic = str_replace(['and', 'or'], ['&&', '||'], strtolower($logic));
            // More Security Only allowed chars.
            $logic = preg_replace('/[^&c\d\s|()]/i', '', $logic);
            $logic = str_replace(['&&', '||'], ['*', '+'], $logic);

            for ($j = $i - 1; $j > 0; $j--) {
                $orig[] = 'c' . $j;
                $dest[] = ($cond[$j]) ? 1 : 0;
            }

            return $m->evaluate(str_replace($orig, $dest, $logic));
        }

        return false;
    }

    /**
     * The context of the course the report belongs to.
     *
     * A global report run in another course gets that course as courseid, so callers keep its own course in homecourseid.
     *
     * @return context|null Null when the course does not exist anymore.
     */
    public function get_home_context(): ?context {
        $courseid = (int) ($this->config->homecourseid ?? $this->config->courseid);

        if ($courseid === (int) SITEID) {
            return context_system::instance();
        }

        return context_course::instance($courseid, IGNORE_MISSING) ?: null;
    }

    /**
     * The report summary, formatted in its own format and in the course of the report.
     *
     * @param moodle_page $moodlepage
     * @return string
     */
    public function format_summary(moodle_page $moodlepage): string {
        return format_text($this->config->summary ?? '', $this->config->summaryformat ?? FORMAT_MOODLE,
            ['context' => $this->get_home_context() ?? $moodlepage->context]);
    }

    /**
     * add_filter_elements
     *
     * @param MoodleQuickForm $mform
     * @return void
     */
    public function add_filter_elements(MoodleQuickForm $mform): void {
        global $CFG;

        $components = cr_unserialize($this->config->components);
        $filters = $components['filters']['elements'] ?? [];

        require_once($CFG->dirroot . '/blocks/configurable_reports/plugin.class.php');
        foreach ($filters as $f) {

            if (is_array($f['pluginname'])) {
                $f['pluginname'] = $f['pluginname'][0];
            }

            $filename = clean_filename($f['pluginname']);
            $classname = cr_require_component_plugin('filters', $filename);
            $class = new $classname($this->config);

            $finalelements = $class->print_filter($mform, $f['formdata']);

        }
    }

    /**
     * check_filters_request
     *
     * @return void
     */
    public function check_filters_request(): void {
        global $CFG;

        $components = cr_unserialize($this->config->components);
        $filters = $components['filters']['elements'] ?? [];

        if (!empty($filters)) {
            require_once($CFG->dirroot . '/blocks/configurable_reports/filter_form.php');
            $filterform = new block_configurable_reports_filter_form(null, $this);

            $this->filterparams = $this->read_filter_params($filterform->get_filter_names());
            $filterform->set_data((object) $this->filterparams);

            if ($filterform->is_cancelled()) {
                $params = ['id' => $this->config->id, 'courseid' => $this->config->courseid];
                redirect(new moodle_url('/blocks/configurable_reports/viewreport.php', $params));
                die;
            }
            $this->filterform = $filterform;
        }
    }

    /**
     * The filter values of the request, keyed by parameter name.
     *
     * Filters read their own values with optional_param(), and the links to the other pages and the exports of the
     * report carry them on. Before check_filters_request() builds the filter form, only filter_var is known.
     *
     * @return array
     */
    public function get_filter_params(): array {
        if ($this->filterparams === null) {
            return $this->read_filter_params([]);
        }

        return $this->filterparams;
    }

    /**
     * Read the filter values of the request.
     *
     * @param bool[] $names The names of the filter form elements, and whether each one submits an array.
     * @return array
     */
    protected function read_filter_params(array $names): array {
        // SQL reports take filter_var from the URL, there is no element for it in the filter form.
        $names += ['filter_var' => false];

        $params = [];
        foreach ($names as $name => $isarray) {
            if ($isarray) {
                $value = optional_param_array($name, [], PARAM_CLEANHTML);
            } else {
                $value = optional_param($name, '', PARAM_CLEANHTML);
            }
            if ($value !== '' && $value !== []) {
                $params[$name] = $value;
            }
        }

        return $params;
    }

    /**
     * The filter values of the request as a URL query string, to carry them on in links.
     *
     * Keys and values are URL-encoded, otherwise a "+" in a filter value (base64 user fields) turns into a space.
     * moodle_url only takes array parameters from Moodle 4.3, so the query string is built here.
     *
     * @return string The query string, starting with "&" unless it is empty.
     */
    protected function get_filter_query(): string {
        $query = '';
        foreach ($this->get_filter_params() as $key => $val) {
            $key = rawurlencode($key);
            if (is_array($val)) {
                foreach ($val as $k => $v) {
                    $query .= '&' . $key . '[' . rawurlencode($k) . ']=' . rawurlencode($v);
                }
            } else {
                $query .= '&' . $key . '=' . rawurlencode($val);
            }
        }

        return $query;
    }

    /**
     * Warn that the report row limit stopped the report short of the full result set.
     *
     * @return void
     */
    public function print_truncation_warning(): void {
        global $OUTPUT;

        if (!$this->truncated) {
            return;
        }

        echo $OUTPUT->notification(
            get_string('reporttruncated', 'block_configurable_reports', $this->rowlimit),
            \core\output\notification::NOTIFY_WARNING,
            false
        );
    }

    /**
     * The rows of a table for the elements this report ended up with.
     *
     * Databases cap how many parameters one query may bind, and a report with no conditions ends up
     * holding every id in the table, so binding one parameter each fails outright on a large site.
     * Past that size, read the table once in the order asked for and keep the rows wanted.
     *
     * @param string $table
     * @param array $elements Ids of the rows to return.
     * @param string $sqlorder
     * @return array
     */
    protected function get_rows_by_ids(string $table, array $elements, string $sqlorder = ''): array {
        global $DB;

        if (empty($elements)) {
            return [];
        }

        if (count($elements) <= static::MAX_BOUND_IDS) {
            [$usql, $params] = $DB->get_in_or_equal($elements);

            return $DB->get_records_select($table, "id $usql", $params, $sqlorder);
        }

        // Go through the table one row at a time, so only the rows wanted are kept in memory.
        $wanted = array_flip($elements);
        $rows = [];
        $rs = $DB->get_recordset_select($table, '', [], $sqlorder);
        foreach ($rs as $row) {
            if (isset($wanted[$row->id])) {
                $rows[$row->id] = $row;
            }
        }
        $rs->close();

        return $rows;
    }

    /**
     * print_filters
     *
     * @return void
     */
    public function print_filters(): void {
        if ($this->filterform !== null) {
            $this->filterform->display();
        }
    }

    /**
     * print_graphs
     *
     * @param bool $return
     * @return string|true
     */
    public function print_graphs(bool $return = false) {
        $output = '';
        $graphs = $this->get_graphs($this->finalreport->table->data);

        if ($graphs) {
            foreach ($graphs as $g) {
                $output .= '<div class="centerpara">';
                $output .= ' <img src="' . s($g) . '" alt="' . s($this->config->name) . '"><br />';
                $output .= '</div>';
            }
        }
        if ($return) {
            return $output;
        }

        echo $output;

        return true;
    }

    /**
     * print_export_options
     *
     * @param bool $return
     * @return string|true
     */
    public function print_export_options(bool $return = false) {
        global $CFG;

        $wwwpath = $CFG->wwwroot . '/blocks/configurable_reports/viewreport.php?id=' . ((int) $this->config->id) .
            '&courseid=' . ((int) $this->config->courseid) . $this->get_filter_query();

        $output = '';
        $export = explode(',', $this->config->export);

        if (!empty($this->config->export)) {
            $output .= '<br /><div class="centerpara">';
            $output .= get_string('downloadreport', 'block_configurable_reports') . ': ';

            foreach ($export as $e) {

                if (empty($e)) {
                    continue;
                }

                $output .= '<a href="' . s($wwwpath . '&download=1&format=' . rawurlencode($e)) . '">
                                    <img src="' . $CFG->wwwroot . '/blocks/configurable_reports/export/' . s($e) . '/pix.gif"
                                     alt="' . s($e) . '">
                                    &nbsp;' . (s(strtoupper($e))) .
                    '</a>&nbsp;';
            }
            $output .= '</div>';
        }

        if ($return) {
            return $output;
        }

        echo $output;

        return true;
    }

    /**
     * Update conditions
     *
     * @param array $data
     * @param string $logic
     * @return bool|mixed|null
     */
    public function evaluate_conditions(array $data, string $logic) {
        global $CFG;

        require_once($CFG->dirroot . '/blocks/configurable_reports/reports/evalwise.class.php');

        $logic = strtolower(trim($logic));
        $logic = substr($logic, 0, count($data) * 10);
        $logic = str_replace(['or', 'and', 'not'], ['+', '*', '-'], $logic);
        $logic = preg_replace('/[^\*c\d\s\+\-()]/i', '', $logic);

        $orig = $dest = [];
        for ($j = count($data); $j > 0; $j--) {
            $orig[] = 'c' . $j;
            $dest[] = $j;
        }
        $logic = str_replace($orig, $dest, $logic);

        $m = new EvalWise();
        $m->set_data($data);

        return $m->evaluate($logic);
    }

    /**
     * get_graphs
     *
     * @param array $finalreport
     * @return array
     */
    public function get_graphs($finalreport): array {
        global $CFG;

        $components = cr_unserialize($this->config->components);
        $graphs = $components['plot']['elements'] ?? [];

        $reportgraphs = [];

        if (!empty($graphs)) {
            $series = [];

            foreach ($graphs as $g) {
                $classname = cr_require_component_plugin('plot', $g['pluginname']);
                $class = new $classname($this->config);
                $reportgraphs[] = $class->execute($g['id'], $g['formdata'], $finalreport);
            }
        }

        return $reportgraphs;
    }

    /**
     * get_calcs
     *
     * @param array $finaltable
     * @param array $tablehead
     * @return array
     */
    public function get_calcs(array $finaltable, array $tablehead): array {
        global $CFG;

        $components = cr_unserialize($this->config->components);
        $calcs = $components['calcs']['elements'] ?? [];

        // Calcs doesn't work with multi-rows so far.
        $columnscalcs = [];
        $finalcalcs = [];
        if (!empty($calcs)) {
            foreach ($calcs as $calc) {

                if (!isset($calc['formdata']->column)) {
                    continue;
                }

                $columnscalcs[$calc['formdata']->column] = [];
            }

            $columnstostore = array_keys($columnscalcs);

            foreach ($finaltable as $r) {
                foreach ($columnstostore as $c) {
                    if (isset($r[$c])) {
                        $columnscalcs[$c][] = $r[$c];
                    }
                }
            }

            foreach ($calcs as $calc) {

                if (is_array($calc['pluginname'])) {
                    $calc['pluginname'] = $calc['pluginname'][0];
                }

                $filename = clean_filename($calc['pluginname']);
                $classname = cr_require_component_plugin('calcs', $filename);

                $class = new $classname($this->config);
                $result = $class->execute($columnscalcs[$calc['formdata']->column]);
                $finalcalcs[$calc['formdata']->column] = $result;
            }

            for ($i = 0, $imax = count($tablehead); $i < $imax; $i++) {
                if (!isset($finalcalcs[$i])) {
                    $finalcalcs[$i] = '';
                }
            }

            ksort($finalcalcs);

        }

        return $finalcalcs;
    }

    /**
     * elements_by_conditions
     *
     * @param array $conditions
     * @return bool|mixed|null
     */
    public function elements_by_conditions($conditions) {
        global $CFG;

        if (empty($conditions['elements'])) {
            return $this->get_all_elements();
        }

        $finalelements = [];
        $i = 1;
        foreach ($conditions['elements'] as $c) {
            $classname = cr_require_component_plugin('conditions', $c['pluginname']);
            $class = new $classname($this->config);
            $elements[$i] = $class->execute($c['formdata'], $this->currentuser, $this->currentcourseid);
            $i++;
        }

        if (count($conditions['elements']) === 1) {
            $finalelements = $elements[1];
        } else {
            $logic = $conditions['config']->conditionexpr;
            $finalelements = $this->evaluate_conditions($elements, $logic);
            if ($finalelements === false) {
                return false;
            }
        }

        return $finalelements;
    }

    /**
     * Returns a report object
     */
    public function create_report(): bool {
        global $CFG;

        // Conditions.
        $components = cr_unserialize($this->config->components);

        $conditions = $components['conditions']['elements'] ?? [];
        $filters = $components['filters']['elements'] ?? [];
        $columns = $components['columns']['elements'] ?? [];
        $ordering = $components['ordering']['elements'] ?? [];

        $finalelements = [];

        if (!empty($conditions)) {
            $finalelements = $this->elements_by_conditions($components['conditions']);
        } else {
            // All elements.
            $finalelements = $this->get_all_elements();
        }

        // Filters.
        if (!empty($filters)) {
            foreach ($filters as $f) {
                $classname = cr_require_component_plugin('filters', $f['pluginname']);
                $class = new $classname($this->config);
                $filtered = $class->execute($finalelements, $f['formdata']);
                // Filters only narrow what the conditions selected, whatever the request asks for.
                if (in_array($this->config->type, ['courses', 'categories', 'users'], true)) {
                    $filtered = array_values(array_intersect((array) $filtered, (array) $finalelements));
                }
                $finalelements = $filtered;
            }
        }

        // Ordering.

        $sqlorder = '';

        $orderingdata = [];
        if (!empty($ordering)) {
            foreach ($ordering as $o) {
                $classname = cr_require_component_plugin('ordering', $o['pluginname']);
                $classorder = new $classname($this->config);
                $orderingdata = $o['formdata'];
                if ($classorder->sql) {
                    $sqlorder = $classorder->execute($orderingdata);
                }
            }
        }

        // COLUMNS - FIELDS.

        $rows = $this->get_rows($finalelements, $sqlorder);

        if (!$sqlorder && isset($classorder)) {
            $rows = $classorder->execute($rows, $orderingdata);
        }

        $reporttable = [];
        $tablehead = [];
        $tablealign = [];
        $tablesize = [];
        $tablewrap = [];
        $firstrow = true;

        $pluginscache = [];

        if ($rows) {
            foreach ($rows as $r) {

                $tempcols = [];
                foreach ($columns as $c) {
                    if (empty($c)) {
                        continue;
                    }

                    $classname = cr_require_component_plugin('columns', $c['pluginname']);

                    if (!isset($pluginscache[$classname])) {
                        $class = new $classname($this->config, $c);
                        $pluginscache[$classname] = $class;
                    } else {
                        $class = $pluginscache[$classname];
                    }

                    $tempcols[] = $class->execute(
                        $c['formdata'],
                        $r,
                        $this->currentuser,
                        $this->currentcourseid,
                        $this->starttime,
                        $this->endtime
                    );

                    if ($firstrow) {
                        $tablehead[] = $class->summary($c['formdata']);
                        [$align, $size, $wrap] = $class->colformat($c['formdata']);
                        $tablealign[] = $align;
                        $tablesize[] = $size;
                        $tablewrap[] = $wrap;
                    }

                }
                $firstrow = false;
                $reporttable[] = $tempcols;
            }
        }

        // EXPAND ROWS.
        $finaltable = [];

        foreach ($reporttable as $row) {
            $col = [];
            $multiple = false;
            $nrows = 0;
            $mrowsi = [];

            foreach ($row as $key => $cell) {
                if (!is_array($cell)) {
                    $col[] = $cell;
                } else {
                    $multiple = true;
                    $nrows = count($cell);
                    $mrowsi[] = $key;
                }
            }
            if ($multiple) {
                $newrows = [];
                for ($i = 0; $i < $nrows; $i++) {
                    $newrows[$i] = $row;
                    foreach ($mrowsi as $index) {
                        $newrows[$i][$index] = $row[$index][$i];
                    }
                }
                foreach ($newrows as $r) {
                    $finaltable[] = $r;
                }
            } else {
                $finaltable[] = $col;
            }
        }

        // CALCS.
        $finalcalcs = $this->get_calcs($finaltable, $tablehead);

        // Make the table, head, columns, etc...

        $table = new stdClass;
        $table->id = 'reporttable';
        $table->data = $finaltable;
        $table->head = $tablehead;
        $table->size = $tablesize;
        $table->align = $tablealign;
        $table->wrap = $tablewrap;
        $table->width = (isset($components['columns']['config'])) ? $components['columns']['config']->tablewidth : '';
        $table->summary = $this->config->summary;
        $table->tablealign = (isset($components['columns']['config'])) ? $components['columns']['config']->tablealign : 'center';
        $table->cellpadding = (isset($components['columns']['config'])) ? $components['columns']['config']->cellpadding : '5';
        $table->cellspacing = (isset($components['columns']['config'])) ? $components['columns']['config']->cellspacing : '1';
        $table->class = (isset($components['columns']['config'])) ? $components['columns']['config']->class : 'generaltable';

        $calcs = new html_table();
        $calcs->data = [$finalcalcs];
        $calcs->head = $tablehead;
        $calcs->size = $tablesize;
        $calcs->align = $tablealign;
        $calcs->wrap = $tablewrap;
        $calcs->summary = $this->config->summary;
        $calcs->attributes['class'] =
            (isset($components['columns']['config'])) ? $components['columns']['config']->class : 'generaltable';

        if (!$this->finalreport) {
            $this->finalreport = new stdClass;
        }
        $this->finalreport->name = $this->config->name;
        $this->finalreport->table = $table;
        $this->finalreport->calcs = $calcs;

        return true;

    }

    /**
     * add_jsordering
     *
     * @param moodle_page $moodlepage
     * @return void
     */
    public function add_jsordering(moodle_page $moodlepage): void {
        switch (get_config('block_configurable_reports', 'reporttableui')) {
            case 'datatables':
                cr_add_jsdatatables('#reporttable', $moodlepage);
                break;
            case 'jquery':
                cr_add_jsordering('#reporttable', $moodlepage);
                echo html_writer::tag(
                    'style',
                    '#page-blocks-configurable_reports-viewreport .generaltable {
                    overflow: auto;
                    width: 100%;
                    display: block;}'
                );
                break;
            case 'html':
                echo html_writer::tag(
                    'style',
                    '#page-blocks-configurable_reports-viewreport .generaltable {
                    overflow: auto;
                    width: 100%;
                    display: block;}'
                );
                break;
            default:
                break;
        }
    }

    /**
     * print_template
     *
     * @param object $config
     * @param moodle_page $moodlepage
     * @return void
     */
    public function print_template($config, moodle_page $moodlepage): void {
        global $OUTPUT;

        $pagecontents = [];
        $pagecontents['header'] = (isset($config->header) && $config->header) ? $config->header : '';
        $pagecontents['footer'] = (isset($config->footer) && $config->footer) ? $config->footer : '';

        $recordtpl = (isset($config->record) && $config->record) ? $config->record : '';

        $calculations = '';

        if (!empty($this->finalreport->calcs->data[0])) {
            $calculations = html_writer::table($this->finalreport->calcs);
        }

        $this->totalrecords = count($this->finalreport->table->data);

        $pagination = '';
        if ($this->config->pagination) {
            $page = optional_param('page', 0, PARAM_INT);

            $pagingbar = new paging_bar(
                $this->totalrecords,
                $page,
                $this->config->pagination,
                "viewreport.php?id=" . ((int) $this->config->id) . "&courseid=" . ((int) $this->config->courseid) .
                $this->get_filter_query()
            );
            $pagingbar->pagevar = 'page';
            $pagination = $OUTPUT->render($pagingbar);
        }

        $search = [
            '##reportname##',
            '##reportsummary##',
            '##graphs##',
            '##exportoptions##',
            '##calculationstable##',
            '##pagination##',
            '##totalrecords##',
        ];
        $replace = [
            format_string($this->config->name),
            $this->format_summary($moodlepage),
            $this->print_graphs(true),
            $this->print_export_options(true),
            $calculations,
            $pagination,
            $this->totalrecords,
        ];

        // The template places the count itself when it uses the mark, so it is not printed again below.
        $templatehascount = false;
        foreach ($pagecontents as $p) {
            $text = is_array($p) ? ($p['text'] ?? '') : $p;
            if (stripos($text, '##totalrecords##') !== false) {
                $templatehascount = true;
            }
        }

        foreach ($pagecontents as $key => $p) {
            if ($p) {
                $pagecontents[$key] = str_ireplace($search, $replace, $p);
            }
        }

        if ($this->config->jsordering) {
            $this->add_jsordering($moodlepage);
        }
        $this->print_filters();

        echo "<div id=\"printablediv\">\n";
        // Print the header.
        if (is_array($pagecontents['header'])) {
            echo format_text($pagecontents['header']['text'], $pagecontents['header']['format']);
        } else {
            echo format_text($pagecontents['header'], FORMAT_HTML);
        }

        if ($recordtpl) {
            if ($this->config->pagination) {
                $page = optional_param('page', 0, PARAM_INT);
                $this->finalreport->table->data =
                    array_slice($this->finalreport->table->data, $page * $this->config->pagination, $this->config->pagination);
            }

            foreach ($this->finalreport->table->data as $r) {
                if (is_array($recordtpl)) {
                    $recordtext = $recordtpl['text'];
                } else {
                    $recordtext = $recordtpl;
                }

                foreach ($this->finalreport->table->head as $key => $c) {
                    $recordtext = str_ireplace("[[$c]]", $r[$key], $recordtext);
                }
                echo format_text($recordtext, FORMAT_HTML);
            }
        }

        // Print the footer.
        if (is_array($pagecontents['footer'])) {
            echo format_text($pagecontents['footer']['text'], $pagecontents['footer']['format']);
        } else {
            echo format_text($pagecontents['footer'], FORMAT_HTML);
        }

        // Anything the plugin adds goes after the footer, or it would end up inside the markup that the header
        // opens and the footer closes, such as a table.
        $this->print_truncation_warning();

        if ($this->config->displaytotalrecords && !$templatehascount) {
            $a = new stdClass();
            $a->totalrecords = $this->totalrecords;
            echo html_writer::tag('div', get_string('totalrecords', 'block_configurable_reports', $a), ['id' => 'totalrecords']);
        }

        echo "</div>\n";
        if ($this->config->displayprintbutton) {
            echo '<div class="centerpara"><br />';
            echo $OUTPUT->pix_icon('print', get_string('printreport', 'block_configurable_reports'), 'block_configurable_reports');
            echo '&nbsp;' . html_writer::link('#', get_string('printreport', 'block_configurable_reports'),
                ['data-action' => 'block_configurable_reports-print', 'data-target' => 'printablediv']);
            echo "</div>\n";
        }
    }

    /**
     * print_report_page
     *
     * @param moodle_page $moodlepage
     * @return true|void
     */
    public function print_report_page(moodle_page $moodlepage) {
        global $OUTPUT;

        if ($this->config->displayprintbutton) {
            $moodlepage->requires->js_call_amd('block_configurable_reports/main', 'print_report');
        }
        $components = cr_unserialize($this->config->components);

        $template = (isset($components['template']['config']) && $components['template']['config']->enabled &&
            $components['template']['config']->record) ? $components['template']['config'] : false;

        if ($template) {
            $this->print_template($template, $moodlepage);

            return true;
        }

        // Debug.
        $debug = optional_param('debug', false, PARAM_BOOL);
        if (($debug || !empty($this->config->debug)) && block_configurable_reports_can_managesqlreports($moodlepage->context)) {
            echo html_writer::empty_tag('hr');
            echo html_writer::tag('pre', s($this->sql), ['id' => 'debug', 'style' => 'direction:ltr;text-align:left;']);
            echo html_writer::empty_tag('hr');
        }

        echo '<div class="centerpara">';
        echo $this->format_summary($moodlepage);
        echo '</div>';

        $this->print_filters();
        if ($this->finalreport->table && !empty($this->finalreport->table->data[0])) {

            echo "<div id=\"printablediv\">\n";
            $this->print_graphs();

            if ($this->config->jsordering) {
                $this->add_jsordering($moodlepage);
            }

            $this->totalrecords = count($this->finalreport->table->data);
            if ($this->config->pagination) {
                $page = optional_param('page', 0, PARAM_INT);
                $this->totalrecords = count($this->finalreport->table->data);
                $this->finalreport->table->data =
                    array_slice($this->finalreport->table->data, $page * $this->config->pagination, $this->config->pagination);
            }

            $this->print_truncation_warning();

            cr_print_table($this->finalreport->table);

            if ($this->config->pagination) {
                $pagingbar = new paging_bar(
                    $this->totalrecords,
                    $page,
                    $this->config->pagination,
                    "viewreport.php?id=" . ((int) $this->config->id) . "&courseid=" . ((int) $this->config->courseid) .
                    $this->get_filter_query()
                );
                $pagingbar->pagevar = 'page';
                echo $OUTPUT->render($pagingbar);
            }

            // Report statistics.
            if ($this->config->displaytotalrecords) {
                $a = new stdClass();
                $a->totalrecords = $this->totalrecords;
                echo html_writer::tag('div', get_string('totalrecords', 'block_configurable_reports', $a),
                    ['id' => 'totalrecords']);
            }

            echo html_writer::tag(
                'div',
                get_string('lastexecutiontime', 'block_configurable_reports', $this->config->lastexecutiontime / 1000),
                ['id' => 'lastexecutiontime']
            );

            if (!empty($this->finalreport->calcs->data[0])) {
                echo '<br /><br /><br /><div class="centerpara"><b>' .
                    get_string('columncalculations', 'block_configurable_reports') . '</b></div><br />';
                echo html_writer::table($this->finalreport->calcs);
            }
            echo "</div>";

            $this->print_export_options();
        } else {
            echo '<div class="centerpara">' . get_string('norecordsfound', 'block_configurable_reports') . '</div>';
        }

        if ($this->config->displayprintbutton) {
            echo '<div class="centerpara"><br />';
            echo $OUTPUT->pix_icon('print', get_string('printreport', 'block_configurable_reports'), 'block_configurable_reports');
            echo '&nbsp;' . html_writer::link('#', get_string('printreport', 'block_configurable_reports'),
                ['data-action' => 'block_configurable_reports-print', 'data-target' => 'printablediv']);
            echo "</div>\n";
        }
    }

    /**
     * utf8_strrev
     *
     * @param string $str
     * @return string
     */
    public function utf8_strrev(string $str): string {
        preg_match_all('/./us', $str, $ar);

        return implode('', array_reverse($ar[0]));
    }

    /**
     * A text ready to be drawn in a chart. GD draws text left to right, so Hebrew is reversed to read correctly.
     *
     * @param string $text
     * @return string
     */
    public function chart_text(string $text): string {
        return preg_match('/\p{Hebrew}/u', $text) ? $this->utf8_strrev($text) : $text;
    }

    /**
     * The font to draw a chart with, chosen so that it has glyphs for the texts in it.
     *
     * A default.ttf a site provides for the current language wins, found the same way core's graphlib does, so
     * sites can add fonts for scripts that are not covered here. Otherwise the font core ships (FreeSans) covers
     * Latin, Greek, Cyrillic and Hebrew, and Cairo is used for Arabic, which FreeSans lacks.
     *
     * @param array $texts The labels and names the chart will draw.
     * @return string The path of the font file.
     */
    public static function chart_font(array $texts): string {
        global $CFG;

        $lang = current_language();
        foreach (["$CFG->dataroot/lang/{$lang}_local/fonts", "$CFG->dataroot/lang/$lang/fonts",
                "$CFG->dirroot/lang/$lang/fonts", "$CFG->dataroot/lang"] as $dir) {
            if (file_exists("$dir/default.ttf")) {
                return "$dir/default.ttf";
            }
        }

        foreach ($texts as $text) {
            if (preg_match('/\p{Arabic}/u', (string) $text)) {
                return $CFG->dirroot . '/blocks/configurable_reports/lib/pChart2/fonts/Cairo-Regular.ttf';
            }
        }

        return "$CFG->libdir/default.ttf";
    }

}
