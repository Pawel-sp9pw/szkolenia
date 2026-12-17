<?php
namespace auth_manualapproval;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/enrol/cohort/locallib.php');

class portal_wiedzy {
    private const ROOT_CATEGORY_IDNUMBER = 'FUB-PW';
    private const COHORT_IDNUMBER = 'FUB-PORTAL-WIEDZY';

    public static function is_portal_category(int $categoryid): bool {
        global $DB;

        static $rootid = null;
        if ($rootid === null) {
            $rootid = (int)$DB->get_field(
                'course_categories',
                'id',
                ['idnumber' => self::ROOT_CATEGORY_IDNUMBER]
            );
        }

        if ($rootid <= 0) {
            return false;
        }

        if ($categoryid === $rootid) {
            return true;
        }

        $path = (string)$DB->get_field('course_categories', 'path', ['id' => $categoryid]);
        if ($path === '') {
            return false;
        }

        $ids = array_values(array_filter(array_map('intval', explode('/', trim($path, '/')))));
        return in_array($rootid, $ids, true);
    }

    public static function ensure_course_enrolment(int $courseid, bool $resync = false): bool {
        global $DB;

        if ($courseid === SITEID) {
            return false;
        }

        $course = $DB->get_record('course', ['id' => $courseid], '*', IGNORE_MISSING);
        if (!$course || !self::is_portal_category((int)$course->category)) {
            return false;
        }

        $cohort = $DB->get_record('cohort', [
            'idnumber' => self::COHORT_IDNUMBER,
            'contextid' => \context_system::instance()->id,
        ]);
        if (!$cohort) {
            return false;
        }

        $existing = $DB->get_record('enrol', [
            'courseid' => $course->id,
            'enrol' => 'cohort',
            'customint1' => $cohort->id,
        ]);

        if (!enrol_is_enabled('cohort')) {
            throw new \RuntimeException('Wtyczka enrol_cohort jest wyłączona.');
        }
        $plugin = enrol_get_plugin('cohort');
        $changed = false;

        if (!$existing) {
            $studentrole = $DB->get_record('role', ['shortname' => 'student'], '*', MUST_EXIST);
            $plugin->add_instance($course, [
                'customint1' => $cohort->id,
                'roleid' => $studentrole->id,
                'status' => ENROL_INSTANCE_ENABLED,
            ]);
            $changed = true;
        } else if ((int)$existing->status !== ENROL_INSTANCE_ENABLED) {
            $plugin->update_status($existing, ENROL_INSTANCE_ENABLED);
            $changed = true;
        }

        if (!$changed && !$resync) {
            // Repair missing or suspended enrolments without syncing every healthy course.
            $sql = "SELECT 1
                      FROM {cohort_members} cm
                      JOIN {user} u ON u.id = cm.userid AND u.deleted = 0
                 LEFT JOIN {user_enrolments} ue
                        ON ue.userid = cm.userid AND ue.enrolid = :enrolid
                     WHERE cm.cohortid = :cohortid
                       AND (ue.id IS NULL OR ue.status <> :active)";
            if (!$DB->record_exists_sql($sql, [
                'enrolid' => $existing->id,
                'cohortid' => $cohort->id,
                'active' => ENROL_USER_ACTIVE,
            ])) {
                return false;
            }
        }

        $trace = new \null_progress_trace();
        enrol_cohort_sync($trace, $course->id);
        $trace->finished();

        return true;
    }
}
