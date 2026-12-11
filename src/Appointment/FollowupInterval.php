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

use Symfony\Component\HttpFoundation\ParameterBag;

final class FollowupInterval
{
    /** The column's length, which the field enforces with maxlength. */
    public const MAX_LENGTH = 64;

    /**
     * The interval to save: '' when the field is blank, or null when there is none to save.
     * That is when the form has no such field, so an update keeps what is stored, and when the
     * appointment is duplicated, since the interval is about the original appointment.
     *
     * @param ParameterBag $post the editor's posted form
     */
    public static function posted(ParameterBag $post): ?string
    {
        if (!$post->has('form_followup_interval') || $post->getString('form_action') === 'duplicate') {
            return null;
        }
        return mb_substr(trim($post->getString('form_followup_interval')), 0, self::MAX_LENGTH);
    }
}
