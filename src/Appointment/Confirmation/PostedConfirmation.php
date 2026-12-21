<?php

/**
 * The confirmation the appointment dialog posted (form_confirmation), read as the value to save:
 * null when the dialog had no such field (the switch is off, or a group or provider event), so
 * the appointment keeps what it has; '' for not contacted yet; otherwise the code.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Confirmation;

use OpenEMR\Common\Database\QueryUtils;
use Symfony\Component\HttpFoundation\ParameterBag;

final class PostedConfirmation
{
    /** The longest code pc_confirmation holds. */
    public const MAX_LENGTH = 31;

    public const FIELD = 'form_confirmation';

    /**
     * Null when nothing usable was posted: no field, an array, or a code too long to store.
     */
    public static function posted(ParameterBag $post): ?string
    {
        $value = $post->all()[self::FIELD] ?? null;
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        return mb_strlen($value) > self::MAX_LENGTH ? null : $value;
    }

    /**
     * Whether the dialog is for a patient's appointment: not the Provider tab (prov) or a group
     * session (group). Read as the dialog reads them (empty()): any value but none, '' or '0'
     * is set.
     */
    public static function isPatientDialog(ParameterBag $query): bool
    {
        $isSet = static function (mixed $value): bool {
            return !in_array($value, [null, '', '0', false, []], true);
        };
        $all = $query->all();
        if ($isSet($all['group'] ?? null)) {
            return false;
        }
        return !$isSet($all['prov'] ?? null);
    }

    /**
     * The confirmation InsertEvent() writes: the one its caller set in $args['confirmation'] (a
     * row split off an appointment keeps the appointment's), else what the dialog posted, if
     * $post is given. '' or null is none.
     *
     * @param mixed $args InsertEvent()'s arguments
     */
    public static function forInsert(mixed $args, ?ParameterBag $post): ?string
    {
        $set = is_array($args) ? ($args['confirmation'] ?? null) : null;
        if (is_string($set)) {
            return $set;
        }
        return $post === null ? null : self::posted($post);
    }

    /**
     * What a new row split off an appointment (one date of a repeating series, or the dates
     * from one on) starts with: the posted value, else the appointment's own ('' for none).
     */
    public static function kept(ParameterBag $post, int $eventId): string
    {
        $posted = self::posted($post);
        if ($posted !== null) {
            return $posted;
        }
        if ($eventId <= 0) {
            return '';
        }
        $row = QueryUtils::querySingleRow('SELECT `pc_confirmation` FROM `openemr_postcalendar_events` WHERE `pc_eid` = ?', [$eventId]);
        $stored = is_array($row) ? ($row['pc_confirmation'] ?? null) : null;
        return is_string($stored) ? $stored : '';
    }
}
