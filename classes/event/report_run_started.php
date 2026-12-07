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

namespace block_configurable_reports\event;

use coding_exception;
use stdClass;

/**
 * Event triggered before a configurable report is run.
 *
 * This is logged before the report query executes, so that a report which
 * crashes the site while running (for example an excessively large report)
 * remains traceable even though it never finishes and shows its output.
 *
 * @package    block_configurable_reports
 * @copyright  2026 Gold Coast Health
 * @author     Yucheng Zhu
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_run_started extends report_event {
    /**
     * Initialises the event metadata for a report run start event.
     *
     * @return void Sets the CRUD action, education level, and source table for the event.
     */
    protected function init(): void {
        parent::init();
        $this->data['crud'] = 'r';
    }

    /**
     * Gets the localised name of the event.
     *
     * @return string The localised event name.
     */
    public static function get_name(): string {
        return get_string('event:reportrunstarted', 'block_configurable_reports');
    }

    /**
     * Gets the localised description of the started report run event.
     *
     * @return string The localised event description.
     */
    public function get_description(): string {
        return get_string('event:reportrunstarted:desc', 'block_configurable_reports', (object) [
            'userid'   => $this->userid,
            'objectid' => $this->objectid,
        ]);
    }
}
