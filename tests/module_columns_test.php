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
 * Tests for the user module outline and user module actions columns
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
require_once($CFG->dirroot . '/blocks/configurable_reports/components/columns/usermodoutline/plugin.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/components/columns/usermodactions/plugin.class.php');
require_once($CFG->dirroot . '/mod/choice/lib.php');

/**
 * Tests for the user module outline and user module actions columns
 *
 * @package    block_configurable_reports
 * @covers     \plugin_usermodoutline
 * @covers     \plugin_usermodactions
 */
#[CoversClass(\plugin_usermodoutline::class)]
#[CoversClass(\plugin_usermodactions::class)]
final class module_columns_test extends advanced_testcase {

    /**
     * The columns only read the modules of the report's course, whatever module an imported report names.
     */
    public function test_modules_of_other_courses_are_ignored(): void {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();

        $generator = $this->getDataGenerator();
        $coursea = $generator->create_course();
        $courseb = $generator->create_course();
        $user = $generator->create_and_enrol($courseb, 'student');
        $choiceb = $generator->create_module('choice', ['course' => $courseb->id, 'option' => ['Yes', 'No']]);
        $choicea = $generator->create_module('choice', ['course' => $coursea->id, 'option' => ['Yes', 'No']]);

        // The user answers the choice of course B.
        $option = $DB->get_field_select('choice_options', 'id',
            'choiceid = :choiceid AND ' . $DB->sql_compare_text('text') . ' = ' . $DB->sql_compare_text(':text'),
            ['choiceid' => $choiceb->id, 'text' => 'Yes']);
        $cm = get_coursemodule_from_instance('choice', $choiceb->id);
        choice_user_submit_response($option, $DB->get_record('choice', ['id' => $choiceb->id]), $user->id, $courseb, $cm);

        $row = $DB->get_record('user', ['id' => $user->id]);
        $reportb = (object) ['id' => 0, 'courseid' => $courseb->id, 'type' => 'users', 'components' => ''];
        $reporta = (object) ['id' => 0, 'courseid' => $coursea->id, 'type' => 'users', 'components' => ''];
        $data = (object) ['cmid' => $choiceb->cmid, 'columname' => 'Answer', 'donotshowtime' => 1];

        // In its own course the column shows the answer.
        $outline = new \plugin_usermodoutline($reportb);
        $this->assertStringContainsString('Yes', $outline->execute($data, clone $row, $row, $courseb->id));
        $this->assertStringContainsString($choiceb->name, $outline->summary($data));

        // A report of another course does not.
        $outline = new \plugin_usermodoutline($reporta);
        $this->assertSame('', $outline->execute($data, clone $row, $row, $coursea->id));
        $this->assertSame('Answer', $outline->summary($data));

        $actions = new \plugin_usermodactions($reporta);
        $this->assertSame(0, $actions->execute($data, clone $row));
        $this->assertSame('Answer', $actions->summary($data));

        // The modules of the report's course still work.
        $dataa = (object) ['cmid' => $choicea->cmid, 'columname' => 'Answer'];
        $this->assertStringContainsString($choicea->name, $actions->summary($dataa));
    }
}
