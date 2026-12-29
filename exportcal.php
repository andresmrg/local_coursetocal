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
 * Export a single Courses to Calendar event as an iCalendar file.
 *
 * The file is streamed directly to the logged-in user. Only events created by
 * this plugin can be exported, and only when the current user may see the
 * related course.
 *
 * @package    local_coursetocal
 * @copyright  2020 LMS Doctor
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/calendar/lib.php');
require_once($CFG->libdir . '/bennu/bennu.inc.php');

require_login(null, true, null, false, false);

$eventid = required_param('eventid', PARAM_INT);

$PAGE->set_context(context_system::instance());
$PAGE->set_url('/local/coursetocal/exportcal.php', ['eventid' => $eventid]);

if (empty($CFG->enablecalendarexport)) {
    throw new moodle_exception('nopermissions', 'error', '', get_string('pluginname', 'local_coursetocal'));
}

// Reject the request without revealing anything about the event.
$deny = function (): void {
    throw new moodle_exception('nopermissions', 'error', '', get_string('pluginname', 'local_coursetocal'));
};

if ($eventid <= 0 || !$DB->record_exists('event', ['id' => $eventid])) {
    throw new moodle_exception('invalidrecordunknown', 'error');
}
$event = \calendar_event::load($eventid);

// Only events created by this plugin may be exported here.
if ((string)$event->component !== 'local_coursetocal') {
    $deny();
}

// The plugin stores the related course id in uuid. The event itself is a site event (courseid = SITEID).
$courseid = (int)$event->uuid;
if ($courseid <= 0 || $courseid === SITEID) {
    $deny();
}
$course = $DB->get_record('course', ['id' => $courseid]);
if (!$course) {
    $deny();
}

$coursecontext = context_course::instance($course->id);
$category = \core_course_category::get($course->category, IGNORE_MISSING, true);

$publiclyvisible = !empty($event->visible)
    && !empty($course->visible)
    && $category
    && $category->is_uservisible($USER)
    && \core_course_category::can_view_course_info($course, $USER);

if (!$publiclyvisible) {
    $privileged = has_capability('moodle/course:viewhiddencourses', $coursecontext, $USER)
        || can_access_course($course, $USER);
    if (!$privileged) {
        $deny();
    }
}

$ical = new iCalendar();
$ical->add_property('method', 'PUBLISH');
$ical->add_property('prodid', '-//Moodle Pty Ltd//NONSGML Moodle Version ' . $CFG->version . '//EN');

$hostaddress = preg_replace('#^https?://#', '', $CFG->wwwroot);

$ev = new \iCalendar_event();
$ev->add_property('uid', $event->id . '@' . $hostaddress);
$ev->add_property('summary', format_string($event->name, true));

$description = format_text($event->description, $event->format);
$description = html_to_text($description, 0);
$ev->add_property('description', $description);

$ev->add_property('class', 'PUBLIC');
$ev->add_property('last-modified', Bennu::timestamp_to_datetime($event->timemodified));

if (!empty($event->location)) {
    $ev->add_property('location', $event->location);
}

$ev->add_property('dtstamp', Bennu::timestamp_to_datetime());
if ($event->timeduration > 0) {
    $ev->add_property('dtstart', Bennu::timestamp_to_datetime($event->timestart));
    $ev->add_property('dtend', Bennu::timestamp_to_datetime($event->timestart + $event->timeduration));
} else if ($event->timeduration == 0) {
    $ev->add_property('dtstart', Bennu::timestamp_to_datetime($event->timestart));
    $ev->add_property('dtend', Bennu::timestamp_to_datetime($event->timestart));
} else {
    throw new coding_exception('Negative duration is not supported yet.');
}

$ical->add_component($ev);

$serialized = $ical->serialize();
if (empty($serialized)) {
    throw new moodle_exception('error');
}

header('Last-Modified: ' . gmdate('D, d M Y H:i:s', time()) . ' GMT');
header('Cache-Control: private, must-revalidate, pre-check=0, post-check=0, max-age=0');
header('Expires: ' . gmdate('D, d M Y H:i:s', 0) . 'GMT');
header('Pragma: no-cache');
header('Accept-Ranges: none');
header('Content-disposition: attachment; filename=icalexport.ics');
header('Content-length: ' . strlen($serialized));
header('Content-type: text/calendar; charset=utf-8');

echo $serialized;
