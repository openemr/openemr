<?php

/**
 * FollowupInterval
 *
 * An appointment's follow-up interval (pc_followup_interval) as the appointment editor
 * (add_edit_event.php) posts it: free text about this appointment, such as "4 wks".
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\AppointmentService;
use Symfony\Component\HttpFoundation\ParameterBag;

final class FollowupInterval
{
    /** The column's length, which the field enforces with maxlength. */
    public const MAX_LENGTH = 64;

    /**
     * The editor's posted form as the follow-up reads it: without form_followup_interval when
     * Show Appointment Follow-up (gbl_appt_followup_interval) is off, so a save then keeps the
     * stored follow-up as it does when the form has no such field, whatever was posted.
     *
     * @param ParameterBag $post  the editor's posted form
     * @param bool         $shown whether the setting is on
     */
    public static function form(ParameterBag $post, bool $shown): ParameterBag
    {
        if ($shown || !$post->has('form_followup_interval')) {
            return $post;
        }
        $form = $post->all();
        unset($form['form_followup_interval']);
        return new ParameterBag($form);
    }

    /**
     * Whether the posted interval is longer than the column holds. The field's maxlength stops
     * that in the browser, so only a request made some other way gets here; the editor refuses
     * it before saving anything rather than cut it.
     *
     * @param ParameterBag $post the editor's posted form
     */
    public static function isTooLong(ParameterBag $post): bool
    {
        return $post->has('form_followup_interval')
            && mb_strlen(trim($post->getString('form_followup_interval'))) > self::MAX_LENGTH;
    }

    /**
     * The interval to save: '' when the field is blank, or null when the form has no such field
     * (the Provider tab), so an update keeps what is stored. A duplicate saves what the field
     * shows, as it does the comment.
     *
     * @param ParameterBag $post the editor's posted form
     * @throws \DomainException when it is too long (see isTooLong()), rather than save it cut
     */
    public static function posted(ParameterBag $post): ?string
    {
        if (!$post->has('form_followup_interval')) {
            return null;
        }
        if (self::isTooLong($post)) {
            throw new \DomainException('The follow-up interval is longer than the column holds');
        }
        return trim($post->getString('form_followup_interval'));
    }

    /**
     * The interval for a row the editor saves from a stored appointment: one that replaces part
     * of a repeating appointment (a Current or Future save), one for an added provider, or a
     * duplicate. It is the posted one, or when the form has no such field (the Provider tab, or
     * the setting is off), the one stored, so the save doesn't drop it. A follow-up is about one
     * patient, so when the form names another patient it is '' (none) rather than the stored
     * one, which staff could not see.
     *
     * @param ParameterBag $post    the editor's posted form
     * @param int          $eventId the stored appointment, 0 when new
     */
    public static function kept(ParameterBag $post, int $eventId): ?string
    {
        $posted = self::posted($post);
        if ($posted !== null || $eventId <= 0) {
            return $posted;
        }
        $row = QueryUtils::querySingleRow(
            'SELECT pc_pid, pc_followup_interval FROM openemr_postcalendar_events WHERE pc_eid = ?',
            [$eventId]
        );
        if (!is_array($row) || !is_string($row['pc_followup_interval'] ?? null)) {
            return null;
        }
        // No patient is stored as '', NULL or 0, and posted as '' or 0.
        $storedPid = is_numeric($row['pc_pid'] ?? null) ? (int) $row['pc_pid'] : 0;
        return $storedPid === self::postedPatientId($post) ? $row['pc_followup_interval'] : '';
    }

    /**
     * The patient the editor's form names (form_pid), as pc_pid is written: "05" and " 5" are
     * patient 5. 0 when it names none, or anything that isn't a patient number.
     *
     * @param ParameterBag $post the editor's posted form
     */
    public static function postedPatientId(ParameterBag $post): int
    {
        $pid = AppointmentService::calendarPid($post->getString('form_pid'));
        return ctype_digit($pid) ? (int) $pid : 0;
    }

    /**
     * The follow-ups the field offers, from the Appointment Follow-ups list
     * (appt_followup_intervals): its active options, in order. Staff may pick one or type
     * their own.
     *
     * @return list<string>
     */
    public static function choices(): array
    {
        $titles = QueryUtils::fetchTableColumn(
            "SELECT title FROM list_options WHERE list_id = 'appt_followup_intervals' AND activity = 1 ORDER BY seq, title",
            'title'
        );
        // A title longer than a save takes would only be refused once picked, so it isn't offered.
        return array_values(array_filter(
            $titles,
            static fn(mixed $title): bool => is_string($title) && trim($title) !== '' && mb_strlen(trim($title)) <= self::MAX_LENGTH
        ));
    }
}
