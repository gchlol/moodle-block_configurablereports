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
 * Unit tests for reports embedded as a report column
 *
 * @package    block_configurable_reports
 * @copyright  2026 Juan Leyva
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_configurable_reports;

use advanced_testcase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversFunction;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/blocks/configurable_reports/locallib.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/plugin.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/report.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/components/columns/reportcolumn/plugin.class.php');

/**
 * Tests that an embedded report only shows what the user could see by opening it
 *
 * @package    block_configurable_reports
 * @covers     \plugin_reportcolumn
 * @covers     ::cr_import_xml
 * @covers     ::cr_clean_imported_report_columns
 */
#[CoversClass(\plugin_reportcolumn::class)]
#[CoversFunction('cr_import_xml')]
#[CoversFunction('cr_clean_imported_report_columns')]
final class reportcolumn_security_test extends advanced_testcase {

    /** @var \stdClass Course of the report author */
    private \stdClass $coursea;

    /** @var \stdClass Course the report author is not enrolled in */
    private \stdClass $courseb;

    /** @var \stdClass User who can manage their own reports in course A only */
    private \stdClass $author;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // SQL report queries refuse to run in an open transaction, and on PostgreSQL the test would run in one,
        // to undo its changes by rolling it back.
        $this->preventResetByRollback();

        $generator = $this->getDataGenerator();
        $this->coursea = $generator->create_course();
        $this->courseb = $generator->create_course();
        $this->author = $generator->create_user();
        $generator->enrol_user($this->author->id, $this->coursea->id, 'student');

        $roleid = $generator->create_role();
        assign_capability('block/configurable_reports:manageownreports', CAP_ALLOW, $roleid, \context_system::instance());
        $generator->role_assign($roleid, $this->author->id, \context_course::instance($this->coursea->id)->id);
    }

    /**
     * Create a report.
     *
     * @param int $courseid
     * @param int $ownerid
     * @param string $type
     * @param array $components
     * @return \stdClass
     */
    private function create_report(int $courseid, int $ownerid, string $type, array $components = []): \stdClass {
        global $DB;

        $report = (object) [
            'courseid' => $courseid, 'ownerid' => $ownerid, 'visible' => 1, 'name' => "Report $type", 'summary' => '',
            'type' => $type, 'components' => cr_serialize($components), 'remote' => 0, 'export' => '',
        ];
        $report->id = $DB->insert_record('block_configurable_reports', $report);

        return $DB->get_record('block_configurable_reports', ['id' => $report->id]);
    }

    /**
     * A users report in course B showing emails that anyone can view.
     *
     * @return \stdClass
     */
    private function create_course_b_users_report(): \stdClass {
        return $this->create_report($this->courseb->id, get_admin()->id, 'users', [
            'columns' => ['elements' => [[
                'id' => 'email', 'pluginname' => 'userfield', 'fullname' => 'userfield', 'summary' => 'email',
                'formdata' => (object) ['column' => 'email', 'columname' => 'Email', 'align' => 'left', 'size' => '',
                    'wrap' => ''],
            ]]],
            'permissions' => ['elements' => [
                ['id' => 'anyone', 'pluginname' => 'anyone', 'fullname' => 'anyone', 'formdata' => new \stdClass()],
            ]],
        ]);
    }

    /**
     * Imported reports can only embed the reports the user could choose in the report column form.
     */
    public function test_import_drops_reports_the_user_cannot_embed(): void {
        global $DB;

        $other = $this->create_course_b_users_report();
        $own = $this->create_report($this->coursea->id, $this->author->id, 'users');

        $components = ['columns' => ['elements' => [
            ['id' => 'own', 'pluginname' => 'reportcolumn', 'formdata' => (object) ['reportid' => $own->id, 'column' => 0]],
            ['id' => 'other', 'pluginname' => 'reportcolumn', 'formdata' => (object) ['reportid' => $other->id, 'column' => 0]],
            ['id' => 'name', 'pluginname' => 'coursefield', 'formdata' => (object) ['column' => 'fullname']],
        ]]];
        $xml = '<?xml version="1.0" encoding="UTF-8" ?>' . "\n" . '<report version="2024051300">' .
            '<name><![CDATA[Imported]]></name><type><![CDATA[courses]]></type>' .
            '<components><![CDATA[' . base64_encode(cr_serialize($components)) . ']]></components></report>';

        $this->setUser($this->author);
        $this->assertTrue(cr_import_xml($xml, $this->coursea));

        $imported = $DB->get_record('block_configurable_reports', ['courseid' => $this->coursea->id, 'type' => 'courses']);
        $stored = cr_unserialize($imported->components);
        $this->assertSame(['own', 'name'], array_column($stored['columns']['elements'], 'id'));
    }

    /**
     * An embedded report shows nothing to users who cannot see its course.
     */
    public function test_embedded_report_requires_course_access(): void {
        global $DB;

        $student = $this->getDataGenerator()->create_user(['email' => 'crhidden@example.invalid']);
        $this->getDataGenerator()->enrol_user($student->id, $this->courseb->id, 'student');
        $other = $this->create_course_b_users_report();
        $parent = $this->create_report($this->coursea->id, $this->author->id, 'courses');
        $row = $DB->get_record('course', ['id' => $this->courseb->id]);
        $data = (object) ['reportid' => $other->id, 'column' => 0];

        $this->setUser($this->author);
        $plugin = new \plugin_reportcolumn($parent);
        $this->assertSame('', $plugin->execute($data, clone $row, $this->author, $this->coursea->id));

        $this->getDataGenerator()->enrol_user($this->author->id, $this->courseb->id, 'student');
        $plugin = new \plugin_reportcolumn($parent);
        $this->assertContains('crhidden@example.invalid', $plugin->execute($data, clone $row, $this->author, $this->coursea->id));
    }
}
