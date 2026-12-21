<?php

/**
 * AppointmentSharing
 *
 * Who sees an appointment's details (pc_sharing): private (0), only to its provider; public
 * (1); busy-only (2), others see the time as busy; global (3). The values are PostCalendar's
 * SHARING_* constants (interface/main/calendar/modules/PostCalendar/common.api.php).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment;

final class AppointmentSharing
{
    /** What a new appointment is unless it replaces part of one: public. */
    public const PUBLIC = 1;

    /**
     * A stored or given pc_sharing as one of its four values; public when it is none of them
     * (not set, or not a number), as a new appointment is.
     */
    public static function of(mixed $sharing): int
    {
        return self::parse($sharing) ?? self::PUBLIC;
    }

    /**
     * Whether an appointment's text (comments, follow-up) is shared with everyone who sees it:
     * public or global, not private or busy-only (or unknown). Text from one that isn't must
     * not be copied into a row that is.
     */
    public static function isShared(mixed $sharing): bool
    {
        return in_array(self::parse($sharing), [1, 3], true);
    }

    /**
     * Whether the user may see a stored appointment's details, as the calendar decides it:
     * it is shared, or it is private or busy-only and the user is its author (pc_informant,
     * which the dialog records as the user's id).
     *
     * @param mixed $sharing   its pc_sharing
     * @param mixed $informant its pc_informant
     * @param string $userId   the user, as pc_informant records them ('' when unknown)
     */
    public static function seenBy(mixed $sharing, mixed $informant, string $userId): bool
    {
        if (self::isShared($sharing)) {
            return true;
        }
        $author = is_int($informant) ? (string) $informant : $informant;
        return $userId !== '' && $author === $userId;
    }

    /**
     * Who may see a copy of a stored appointment (Create Duplicate): its source's sharing, and
     * when that is private or busy-only, its source's author too, so the copy is inserted for
     * the same people rather than for whoever made it (informant null: the user making it).
     *
     * @param array<mixed> $source the source as read (pc_sharing, pc_informant), as
     *                             FollowupInterval::stored() reads it
     * @return array{sharing: int, informant: ?string}
     */
    public static function copyFrom(array $source): array
    {
        $sharing = self::of($source['pc_sharing'] ?? null);
        $informant = $source['pc_informant'] ?? null;
        return [
            'sharing' => $sharing,
            'informant' => self::isShared($sharing) || !is_string($informant) ? null : $informant,
        ];
    }

    /** One of the four values, or null when it is none of them. */
    private static function parse(mixed $sharing): ?int
    {
        if (is_string($sharing) && ctype_digit($sharing)) {
            $sharing = (int) $sharing;
        }
        return is_int($sharing) && in_array($sharing, [0, 1, 2, 3], true) ? $sharing : null;
    }
}
