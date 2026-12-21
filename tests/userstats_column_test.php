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
 * Tests for the user statistics column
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
require_once($CFG->dirroot . '/blocks/configurable_reports/plugin.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/components/columns/userstats/plugin.class.php');

/**
 * Tests for the user statistics column
 *
 * @package    block_configurable_reports
 * @covers     \plugin_userstats
 */
#[CoversClass(\plugin_userstats::class)]
final class userstats_column_test extends advanced_testcase {

    /**
     * Course dedication adds up the sessions of the user's log rows in the course, a gap over the limit starting a
     * new one.
     */
    public function test_course_dedication_time(): void {
        global $DB;

        $this->resetAfterTest();
        set_config('enabled_stores', 'logstore_standard', 'tool_log');
        set_config('buffersize', 0, 'logstore_standard');
        get_log_manager(true);

        $course = $this->getDataGenerator()->create_course();
        $other = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();
        $idle = $this->getDataGenerator()->create_user();

        // Two sessions in the course, of 120 and 100 seconds, and a row in another course.
        $start = 1700000000;
        $times = [[$course, 0], [$course, 60], [$course, 120], [$course, 5000], [$course, 5100], [$other, 130]];
        foreach ($times as [$c, $offset]) {
            $DB->insert_record('logstore_standard_log', (object) [
                'eventname' => '\\core\\event\\course_viewed', 'component' => 'core', 'action' => 'viewed',
                'target' => 'course', 'crud' => 'r', 'edulevel' => 2, 'contextid' => \context_course::instance($c->id)->id,
                'contextlevel' => CONTEXT_COURSE, 'contextinstanceid' => $c->id, 'userid' => $user->id,
                'courseid' => $c->id, 'anonymous' => 0, 'timecreated' => $start + $offset,
            ]);
        }

        $report = (object) ['id' => 0, 'courseid' => $course->id, 'type' => 'users', 'components' => ''];
        $plugin = new \plugin_userstats($report);
        $data = (object) ['stat' => 'coursededicationtime', 'columname' => 'Dedication'];

        $this->assertSame(format_time(220), $plugin->execute($data, $user, $user, $course->id));
        $this->assertSame(0, $plugin->execute($data, $idle, $idle, $course->id));
    }
}
