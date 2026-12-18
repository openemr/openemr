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
use Symfony\Component\HttpFoundation\ParameterBag;

final class FollowupInterval
{
    /** The column's length, which the field enforces with maxlength. */
    public const MAX_LENGTH = 64;

    /**
     * The common intervals the editor offers in a menu beside the field, which still takes any
     * text. Each is translated where it is shown and saved as shown.
     */
    public const CHOICES = ['NPV', '1 wk', '2 wk', '3 wk', '4 wk', '1 month', '3 month', '6 month'];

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
     * The interval for a row that replaces part of a repeating appointment (a Current or Future
     * save): the posted one, or when the form has no such field, the one the series has, so a
     * save from the Provider tab doesn't drop it.
     *
     * @param ParameterBag $post    the editor's posted form
     * @param int          $eventId the repeating appointment being split
     */
    public static function kept(ParameterBag $post, int $eventId): ?string
    {
        $stored = QueryUtils::fetchSingleValue(
            'SELECT pc_followup_interval FROM openemr_postcalendar_events WHERE pc_eid = ?',
            'pc_followup_interval',
            [$eventId]
        );
        return self::posted($post) ?? (is_string($stored) ? $stored : null);
    }
}
