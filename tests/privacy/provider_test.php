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
 * Unit tests for the privacy provider of block_configurable_reports.
 *
 * @package    block_configurable_reports
 * @category   test
 * @copyright  2026 Juan Leyva
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_configurable_reports\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use PHPUnit\Framework\Attributes\CoversClass;

defined('MOODLE_INTERNAL') || die();

/**
 * Tests for the privacy provider.
 *
 * Reports are owned by the institution: deleting the data of their creator keeps them and only clears the owner.
 *
 * @package    block_configurable_reports
 * @covers     \block_configurable_reports\privacy\provider
 */
#[CoversClass(provider::class)]
final class provider_test extends provider_testcase {

    /**
     * Store a report.
     *
     * @param int $courseid
     * @param int $ownerid
     * @param string $name
     * @return int The report id.
     */
    private function create_report(int $courseid, int $ownerid, string $name): int {
        global $DB;

        return (int) $DB->insert_record('block_configurable_reports', (object) [
            'courseid' => $courseid,
            'ownerid' => $ownerid,
            'visible' => 1,
            'name' => $name,
            'summary' => "Summary of $name",
            'type' => 'sql',
            'components' => "Components of $name",
            'remote' => 0,
        ]);
    }

    /**
     * The table is declared, including the free text fields.
     */
    public function test_get_metadata(): void {
        $collection = provider::get_metadata(new collection('block_configurable_reports'));
        $items = $collection->get_collection();

        $this->assertCount(1, $items);
        $this->assertEquals('block_configurable_reports', $items[0]->get_name());
        $fields = $items[0]->get_privacy_fields();
        foreach (['courseid', 'ownerid', 'name', 'summary', 'components'] as $field) {
            $this->assertArrayHasKey($field, $fields);
        }
    }

    /**
     * Only the user context of the creator is returned, once even with several reports.
     */
    public function test_get_contexts_for_userid(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $owner = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $this->create_report($course->id, $owner->id, 'Report A');
        $this->create_report(SITEID, $owner->id, 'Report B');

        $contextlist = provider::get_contexts_for_userid($owner->id);
        $this->assertEquals([\context_user::instance($owner->id)->id], $contextlist->get_contextids());

        $this->assertEmpty(provider::get_contexts_for_userid($other->id)->get_contextids());
    }

    /**
     * Only the creator is found, and only in their own user context.
     */
    public function test_get_users_in_context(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $owner = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $this->create_report($course->id, $owner->id, 'Report A');

        $userlist = new userlist(\context_user::instance($owner->id), 'block_configurable_reports');
        provider::get_users_in_context($userlist);
        $this->assertEquals([$owner->id], $userlist->get_userids());

        $userlist = new userlist(\context_user::instance($other->id), 'block_configurable_reports');
        provider::get_users_in_context($userlist);
        $this->assertEmpty($userlist->get_userids());

        $userlist = new userlist(\context_course::instance($course->id), 'block_configurable_reports');
        provider::get_users_in_context($userlist);
        $this->assertEmpty($userlist->get_userids());
    }

    /**
     * Every report of the creator is exported under their user context, and nothing of anyone else.
     */
    public function test_export_user_data(): void {
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course(['fullname' => 'Course 1']);
        $owner = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $this->create_report($course->id, $owner->id, 'Report A');
        $this->create_report(SITEID, $owner->id, 'Report B');
        $this->create_report($course->id, $other->id, 'Report C');

        $context = \context_user::instance($owner->id);
        $this->export_context_data_for_user($owner->id, $context, 'block_configurable_reports');

        $writer = writer::with_context($context);
        $this->assertTrue($writer->has_any_data());
        $data = $writer->get_data([get_string('pluginname', 'block_configurable_reports')]);
        $names = array_column($data->reports, 'name');
        sort($names);
        $this->assertEquals(['Report A', 'Report B'], $names);

        $reporta = array_values(array_filter($data->reports, fn($report) => $report->name === 'Report A'))[0];
        $this->assertEquals('Course 1', $reporta->coursename);
        $this->assertEquals('Summary of Report A', $reporta->summary);
        $this->assertEquals('Components of Report A', $reporta->components);
    }

    /**
     * Deleting the data of a user keeps their reports but clears the owner, and leaves other reports alone.
     */
    public function test_delete_data_for_user(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $owner = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $reporta = $this->create_report($course->id, $owner->id, 'Report A');
        $reportc = $this->create_report($course->id, $other->id, 'Report C');

        $context = \context_user::instance($owner->id);
        provider::delete_data_for_user(new approved_contextlist($owner, 'block_configurable_reports', [$context->id]));

        $this->assert_kept_without_owner($reporta, 'Report A');
        $this->assertEquals($other->id, $DB->get_field('block_configurable_reports', 'ownerid', ['id' => $reportc]));
    }

    /**
     * Deleting a user context clears the owner of its reports; a course context changes nothing.
     */
    public function test_delete_data_for_all_users_in_context(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $owner = $this->getDataGenerator()->create_user();
        $reporta = $this->create_report($course->id, $owner->id, 'Report A');

        provider::delete_data_for_all_users_in_context(\context_course::instance($course->id));
        $this->assertEquals($owner->id, $DB->get_field('block_configurable_reports', 'ownerid', ['id' => $reporta]));

        provider::delete_data_for_all_users_in_context(\context_user::instance($owner->id));
        $this->assert_kept_without_owner($reporta, 'Report A');
    }

    /**
     * Deleting a list of users in a user context clears the owner of their reports.
     */
    public function test_delete_data_for_users(): void {
        global $DB;
        $this->resetAfterTest();

        $course = $this->getDataGenerator()->create_course();
        $owner = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $reporta = $this->create_report($course->id, $owner->id, 'Report A');
        $reportc = $this->create_report($course->id, $other->id, 'Report C');

        $userlist = new approved_userlist(\context_user::instance($owner->id), 'block_configurable_reports', [$owner->id]);
        provider::delete_data_for_users($userlist);

        $this->assert_kept_without_owner($reporta, 'Report A');
        $this->assertEquals($other->id, $DB->get_field('block_configurable_reports', 'ownerid', ['id' => $reportc]));
    }

    /**
     * Check a report is still stored, unchanged, but no longer linked to its creator.
     *
     * @param int $reportid
     * @param string $name
     */
    private function assert_kept_without_owner(int $reportid, string $name): void {
        global $DB;

        $report = $DB->get_record('block_configurable_reports', ['id' => $reportid], '*', MUST_EXIST);
        $this->assertEquals(0, $report->ownerid);
        $this->assertEquals($name, $report->name);
        $this->assertEquals("Summary of $name", $report->summary);
        $this->assertEquals("Components of $name", $report->components);
    }
}
