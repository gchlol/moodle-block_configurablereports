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
 * Tests for the course parent and course child conditions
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
require_once($CFG->libdir . '/formslib.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/locallib.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/plugin.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/components/conditions/coursechild/plugin.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/components/conditions/coursechild/form.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/components/conditions/courseparent/plugin.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/components/conditions/courseparent/form.php');

/**
 * Tests for the course parent and course child conditions
 *
 * @package    block_configurable_reports
 * @covers     \plugin_coursechild
 * @covers     \plugin_courseparent
 */
#[CoversClass(\plugin_coursechild::class)]
#[CoversClass(\plugin_courseparent::class)]
final class course_meta_conditions_test extends advanced_testcase {

    /**
     * The conditions and their forms read the meta link enrolment instances.
     */
    public function test_conditions_use_meta_link_instances(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        if (!enrol_is_enabled('meta')) {
            $plugins = explode(',', get_config('core', 'enrol_plugins_enabled'));
            $plugins[] = 'meta';
            set_config('enrol_plugins_enabled', implode(',', $plugins));
            \core_plugin_manager::reset_caches();
        }

        $generator = $this->getDataGenerator();
        $parent = $generator->create_course(['fullname' => 'Parent']);
        $child1 = $generator->create_course(['fullname' => 'Child 1']);
        $child2 = $generator->create_course(['fullname' => 'Child 2']);
        $other = $generator->create_course(['fullname' => 'Other']);

        $meta = enrol_get_plugin('meta');
        $meta->add_instance($parent, ['customint1' => $child1->id]);
        $meta->add_instance($parent, ['customint1' => $child2->id]);

        $report = (object) ['id' => 0, 'courseid' => SITEID, 'type' => 'courses', 'components' => ''];

        $courseparent = new \plugin_courseparent($report);
        $children = $courseparent->execute((object) ['courseid' => $parent->id]);
        sort($children);
        $this->assertSame([(int) $child1->id, (int) $child2->id], $children);
        $this->assertSame([], $courseparent->execute((object) ['courseid' => $other->id]));

        $coursechild = new \plugin_coursechild($report);
        $this->assertSame([(int) $parent->id], $coursechild->execute((object) ['courseid' => $child1->id]));
        $this->assertSame([], $coursechild->execute((object) ['courseid' => $other->id]));

        // The forms only offer the courses that have a parent or a child.
        $this->assertEqualsCanonicalizing([0, $parent->id], $this->get_course_options(new \courseparent_form()));
        $this->assertEqualsCanonicalizing([0, $child1->id, $child2->id],
            $this->get_course_options(new \coursechild_form()));
    }

    /**
     * The values of the course select of a condition form.
     *
     * @param \moodleform $form
     * @return array
     */
    private function get_course_options(\moodleform $form): array {
        $mform = (new \ReflectionProperty(\moodleform::class, '_form'))->getValue($form);

        return array_column(array_column($mform->getElement('courseid')->_options, 'attr'), 'value');
    }
}
