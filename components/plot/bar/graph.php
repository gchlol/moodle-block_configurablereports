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

require_once("../../../../../config.php");
require_once($CFG->dirroot . "/blocks/configurable_reports/locallib.php");

require_login();

// TODO check if this is correct should be int only?
$id = required_param('id', PARAM_ALPHANUM);
$reportid = required_param('reportid', PARAM_INT);
$courseid = optional_param('courseid', null, PARAM_INT);

if (!$report = $DB->get_record('block_configurable_reports', ['id' => $reportid])) {
    throw new moodle_exception('reportdoesnotexists', 'block_configurable_reports');
}

if (!$courseid || !$report->global) {
    $courseid = $report->courseid;
}

if (!$course = $DB->get_record('course', ['id' => $courseid])) {
    throw new moodle_exception('nosuchcourseid', 'block_configurable_reports');
}

// Force user login in course (SITE or Course).
if ($courseid == SITEID) {
    require_login();
    $context = context_system::instance();
} else {
    require_login($course->id);
    $context = context_course::instance($course->id);
}
require_once($CFG->dirroot . '/blocks/configurable_reports/report.class.php');
require_once($CFG->dirroot . '/blocks/configurable_reports/reports/' . $report->type . '/report.class.php');

$reportclassname = 'report_' . $report->type;
$reportclass = new $reportclassname($report);

if (!$reportclass->check_permissions($USER->id, $context)) {
    throw new moodle_exception('badpermissions', 'block_configurable_reports');
}

$components = cr_unserialize($report->components);
$graphs = $components['plot']['elements'];

if (!empty($graphs)) {
    $series = [];
    foreach ($graphs as $g) {
        $classname = cr_require_component_plugin('plot', $g['pluginname']);
        if ($g['id'] == $id) {
            $series = cr_get_graph_data($report->id, $id);
            break;
        }
    }

    if ($g['id'] == $id) {
        require_once($CFG->dirroot . "/blocks/configurable_reports/lib/pChart2/class/pDraw.php");
        require_once($CFG->dirroot . "/blocks/configurable_reports/lib/pChart2/class/pData.php");
        require_once($CFG->dirroot . "/blocks/configurable_reports/lib/pChart2/class/pColor.php");
        require_once($CFG->dirroot . "/blocks/configurable_reports/lib/pChart2/class/pException.php");
        require_once($CFG->dirroot . "/blocks/configurable_reports/lib/pChart2/class/pCharts.php");

        // Dataset definition.

        $dataset = new \pChart\pData();
        $labels = array_shift($series);

        // Invert/Reverse Hebrew labels so it can be rendered using PHP imagettftext()
        // Also find the longest value, to aid with sizing the image.
        $longestlabel = 0;
        foreach ($labels as $key => $value) {
            $labellen = strlen($value);
            $labellen > $longestlabel && $longestlabel = $labellen;
            $invertedlabels[$key] = $reportclass->chart_text(strip_tags((string) $value));
        }

        $dataset->addPoints($invertedlabels, "Labels");
        $dataset->setAbscissa("Labels");

        $longestlegend = 0;
        foreach ($series as $name => $valueset) {
            $legendlen = strlen($name);
            $legendlen > $longestlegend && $longestlegend = $legendlen;
            $dataset->addPoints($valueset, $name);
        }

        // Imported reports skip the form, so bound the image size as the line and pie charts do.
        $width = min(max((int) ($g['formdata']->width ?? 900), 100), 4000);
        $height = min(max((int) ($g['formdata']->height ?? 500), 100), 4000);

        $colorr = min(max((int) ($g['formdata']->color_r ?? 170), 0), 255);
        $colorg = min(max((int) ($g['formdata']->color_g ?? 183), 0), 255);
        $colorb = min(max((int) ($g['formdata']->color_b ?? 87), 0), 255);

        $padding = 30;
        $fontsize = 8;
        $labeloffset = $longestlabel * ($fontsize / 2);
        $minlabeloffset = $padding + 100;
        $maxlabeloffset = $height / 2 + $padding;
        if ($labeloffset < $minlabeloffset) {
            $labeloffset = $minlabeloffset;
        } else if ($labeloffset > $maxlabeloffset) {
            $labeloffset = $maxlabeloffset;
        }
        $legendoffset = ($longestlegend * ($fontsize / 2));
        $maxlegendoffset = $width / 3 + $padding;
        if ($legendoffset > $maxlegendoffset) {
            $legendoffset = $maxlegendoffset;
        }

        $mypicture = new \pChart\pDraw($width, $height);
        $mypicture->myData = $dataset;

        $mypicture->setFontProperties([
            "FontName" => $reportclass::chart_font(array_merge($invertedlabels, array_keys($series))),
            "FontSize" => $fontsize,
            "Color" => new \pChart\pColor(0, 0, 0),
        ]);

        [$legendwidth, $legendheight] = array_values($mypicture->getLegendSize());
        $legendx = $width - $legendwidth - $padding;
        $legendy = $padding;
        $colnames = array_keys($series);
        $firstcol = $colnames[0];
        $graphx = $padding + (strlen($firstcol) * ($fontsize / 2));
        $graphy = $padding;
        $graphwidth = $legendx - $padding;
        $graphheight = $height - $labeloffset;
        $mypicture->setGraphArea($graphx, $graphy, $graphwidth, $graphheight);

        $scalesettings = [
            "TickR" => 0,
            "TickG" => 0,
            "TickB" => 0,
            "LabelRotation" => 45,
            "DrawSubTicks" => true,
        ];
        $mypicture->drawScale($scalesettings);
        $mypicture->setShadow(true, [
            "X" => 1,
            "Y" => 1,
            "R" => 0,
            "G" => 0,
            "B" => 0,
            "Alpha" => 10,
        ]);

        $chartsettings = [
            "DisplayValues" => true,
            "Rounded" => true,
            "Surrounding" => 60,
            "DisplayR" => 0,
            "DisplayG" => 0,
            "DisplayB" => 0,
            "DisplayOffset" => 5,
            "DrawSubTicks" => true,
        ];

        $pcharts = new \pChart\pCharts($mypicture);
        $pcharts->drawBarChart($chartsettings);

        $mypicture->setShadow(false);
        $mypicture->drawLegend($legendx, $legendy);
        $mypicture->autoOutput();
    }
}
