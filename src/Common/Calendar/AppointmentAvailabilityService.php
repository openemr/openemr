<?php

/**
 * Appointment availability computation service.
 *
 * Extracts the duplicated bitmap and free-slot logic from
 * interface/main/calendar/find_appt_popup.php and portal/find_appt_popup_user.php
 * into a single pure-computation class. No database access, no globals, no I/O.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Calendar;

/**
 * Pure computation service for appointment availability bitmaps and free-slot starts.
 */
final class AppointmentAvailabilityService
{
    /**
     * Resolve a raw requested category ID from popup input.
     *
     * Mirrors legacy semantics: falsy input disables filtering (0); a non-zero
     * numeric integral value enables filtering at that ID; anything else returns
     * null, meaning filtering is active but matches nothing (the preference
     * check excludes null).
     *
     * Pure-integer strings parse without going through float, preserving
     * precision past 2^53.
     */
    public static function resolveRequestedCatid(mixed $raw): ?int
    {
        // Falsy input disables filtering (legacy `if ($input_catid)`).
        if (!$raw) {
            return 0;
        }

        if (is_int($raw)) {
            return $raw;
        }

        if (is_float($raw)) {
            if ($raw == (int) $raw) {
                return (int) $raw;
            }
            return null;
        }

        if (is_string($raw)) {
            // Numeric strings with integral value -> filtering at that ID.
            // This preserves legacy loose == matching for zero-padded IDs
            // such as '05' -> 5 without loosening validateInt itself.
            if (is_numeric($raw)) {
                // Pure-integer strings: parse without going through float, which
                // would round values past 2^53. PHP's direct (int) cast preserves
                // precision up to PHP_INT_MAX and saturates for overflows.
                if (strpbrk($raw, '.eE') === false) {
                    $intVal = (int) $raw;
                    return $intVal === 0 ? null : $intVal;
                }
                // Float strings (e.g. '5.0', '5.5'): go through float to check
                // integrality.
                $floatVal = (float) $raw;
                if ($floatVal == (int) $floatVal) {
                    $intVal = (int) $floatVal;
                    // A truthy raw evaluating to 0 ('000', '0.0', '-0') kept filtering
                    // ACTIVE in legacy (`if ($input_catid)`), matching only prefcatid 0.
                    // Returning 0 would disable filtering and widen availability.
                    return $intVal === 0 ? null : $intVal;
                }
                return null;
            }
            return null;
        }

        return null;
    }

    /**
     * Build the per-slot bitmap for a date range.
     *
     * Bitmap bits (values 0-7):
     *   bit 0 (1) = in-office occurs here
     *   bit 1 (2) = out-of-office occurs here
     *   bit 2 (4) = reserved (other events or provider not in-office)
     *
     * @param array<AvailabilityEvent> $events      Pre-expanded events from fetchEvents()
     * @param string                   $fromDate    Inclusive start date 'Y-m-d'
     * @param string                   $toDate      Exclusive end date 'Y-m-d' (day after last)
     * @param int                      $slotSecs    Seconds per slot (calendar_interval * 60)
     * @param int|null                 $requestedCatid Requested category (0 = off, null = unresolved)
     * @param AvailabilityVariant      $variant     Staff or Portal bitmap rules
     *
     * @return array<int, int> Bitmap array indexed by absolute slot index (0 = $fromDate 00:00:00)
     */
    public static function buildBitmap(
        array $events,
        string $fromDate,
        string $toDate,
        int $slotSecs,
        ?int $requestedCatid,
        AvailabilityVariant $variant = AvailabilityVariant::Staff
    ): array {
        $slotstime = strtotime("$fromDate 00:00:00");
        $slotetime = strtotime("$toDate 00:00:00");
        $slotbase  = (int) ($slotstime / $slotSecs);
        $slotcount = (int) ($slotetime / $slotSecs) - $slotbase;

        if ($slotcount <= 0) {
            return [];
        }

        $slots = array_fill(0, $slotcount + 1, 0);

        foreach ($events as $event) {
            // An empty/NULL start time cannot be resolved to a slot; legacy's
            // strtotime('', ...) yielded false and the row was skipped. Keep an
            // explicit '00:00:00' valid (it parses to midnight).
            if ($event->startTime === '') {
                continue;
            }

            $udate = strtotime($event->eventDate . ' ' . $event->startTime);
            if ($udate < $slotstime) {
                continue;
            }

            $i = (int) ($udate / $slotSecs) - $slotbase;
            // Legacy's writer has no upper bound on $i: reservations past the
            // nominal range are marked at their actual index and the popups'
            // display loops (which scan $j < $i + $evslots without a slotcount
            // bound) read them to reject spans that reach them.

            $iend = (int) (($event->duration + $slotSecs - 1) / $slotSecs) + $i;
            if ($iend > $slotcount) {
                $iend = $slotcount;
            }

            if ($iend <= $i) {
                $iend = $i + 1; // zero-duration event inside the range -> one slot
            }

            for (; $i < $iend; ++$i) {
                // Legacy auto-vivified far-out indices; initialise explicitly instead.
                if (!array_key_exists($i, $slots)) {
                    $slots[$i] = 0;
                }
                if ($event->catid === 2) { // in-office
                    if ($requestedCatid !== 0) {
                        // The sentinel must never match a stored preference: legacy treated an
                        // unresolved category as a mismatch. Preference 0 still matches.
                        $prefMatches = ($event->prefcatid === 0
                            || ($requestedCatid !== null && $event->prefcatid === $requestedCatid));
                        if ($variant === AvailabilityVariant::Staff) {
                            // Staff: empty slot with mismatched prefcatid -> OUT (bit 2)
                            if ($prefMatches) {
                                $slots[$i] |= 1;
                            } else {
                                $slots[$i] |= 2;
                            }
                        } else {
                            // Portal: empty slot with mismatched prefcatid -> IN (bit 1)
                            if ($slots[$i] === 0) {
                                $slots[$i] |= 1;
                            } elseif ($prefMatches) {
                                $slots[$i] |= 1;
                            } else {
                                $slots[$i] |= 2;
                            }
                        }
                    } else {
                        $slots[$i] |= 1;
                    }
                    break; // ignore any positive duration for IN
                } elseif ($event->catid === 3) { // out-of-office
                    $slots[$i] |= 2;
                    break; // ignore any positive duration for OUT
                } else { // all other events reserve time
                    $slots[$i] |= 4;
                }
            }
        }

        return $slots;
    }

    /**
     * Apply the in-office pass: mark slots as reserved (bit 4) where provider is not in-office.
     *
     * This mirrors the loop in both popups that scans slots per day and tracks
     * an $inoffice flag toggled by IN (bit 1) and OUT (bit 2) events.
     *
     * When $outOfOffice is provided, it is populated with the indices the pass
     * marks reserved specifically because the provider is out-of-office (i.e.
     * the !$inoffice branches). Slots reserved by appointments while the provider
     * is in-office are NOT included, so callers can distinguish "provider not
     * available" from "slot already used".
     *
     * @param array<int, int> $slots         Bitmap from buildBitmap() (modified in place)
     * @param int             $slotSecs      Seconds per slot
     * @param int             $slotCount     Total number of slots
     * @param array<int>|null $outOfOffice   If non-null, indices marked out-of-office
     */
    public static function applyInOfficePass(
        array &$slots,
        int $slotSecs,
        int $slotCount,
        ?array &$outOfOffice = null
    ): void {
        $slotsperday = (int) (60 * 60 * 24 / $slotSecs);
        $inoffice = false;

        for ($i = 0; $i < $slotCount; ++$i) {
            if (($i % $slotsperday) === 0) {
                $inoffice = false;
            }

            if ($slots[$i] & 1) {
                $inoffice = true;
            }

            if ($slots[$i] & 2) {
                $inoffice = false;
            }

            if (!$inoffice) {
                $slots[$i] |= 4;
                if ($outOfOffice !== null) {
                    $outOfOffice[] = $i;
                }
            }
        }
    }

    /**
     * Compute non-overlapping free slot start timestamps.
     *
     * Mirrors the display loop in both popups: advance by $durationSlots,
     * skip reserved slots (bitmap >= 4), and honor ConfiguredScheduleHours.
     *
     * The start scan is bounded by the nominal $slotCount so the span never
     * reads past the boundary slot (index $slotCount).
     *
     * @param array<int, int> $slots           Bitmap from buildBitmap() + applyInOfficePass()
     * @param int             $slotSecs        Seconds per slot
     * @param int             $slotBase        Absolute slot index of $fromDate 00:00:00
     * @param int             $slotCount       Nominal slot count (boundary slot at index $slotCount is reserved-read-only)
     * @param int             $durationSlots   Appointment duration in slots (evslots/catslots)
     * @param int             $scheduleStartHour Configured schedule start hour (0-23)
     * @param int             $scheduleEndHour   Configured schedule end hour (1-24, exclusive)
     *
     * @return array<int> Unix timestamps of free slot starts
     */
    public static function freeSlotStarts(
        array $slots,
        int $slotSecs,
        int $slotBase,
        int $slotCount,
        int $durationSlots,
        int $scheduleStartHour,
        int $scheduleEndHour
    ): array {
        $freeStarts = [];

        // Nonpositive duration cannot fit any span.
        if ($durationSlots <= 0) {
            return [];
        }

        for ($i = 0; $i < $slotCount; ++$i) {
            // Span must fit within [0, $slotCount] inclusive of the boundary slot.
            if ($i + $durationSlots - 1 > $slotCount) {
                continue;
            }

            $available = true;
            for ($j = $i; $j < $i + $durationSlots; ++$j) {
                $bits = $slots[$j] ?? 0;
                // An explicit OUT at the boundary never gains bit 4, so reject it.
                if ($bits >= 4 || ($j === $slotCount && ($bits & 2) !== 0)) {
                    $available = false;
                    break;
                }
            }

            if (!$available) {
                continue;
            }

            $utime = ($slotBase + $i) * $slotSecs;
            if (!ConfiguredScheduleHours::containsSlot($utime, $durationSlots, $slotSecs, $scheduleStartHour, $scheduleEndHour)) {
                continue;
            }

            $freeStarts[] = $utime;

            // Advance by durationSlots - 1 because the for loop will ++$i
            $i += $durationSlots - 1;
        }

        return $freeStarts;
    }

    /**
     * Check if a specific slot (by minutes from start of range) is available.
     *
     * Mirrors the staff popup's cktime revalidation logic.
     *
     * @param array<int, int> $slots           Bitmap from buildBitmap() + applyInOfficePass()
     * @param int             $slotSecs        Seconds per slot
     * @param int             $slotBase        Absolute slot index of range start
     * @param int             $ckindex         Slot index to check (minutes * 60 / slotSecs)
     * @param int             $slotCount       Nominal slot count (boundary slot at index $slotCount is reserved-read-only)
     * @param int             $durationSlots   Appointment duration in slots
     * @param int             $scheduleStartHour Configured schedule start hour
     * @param int             $scheduleEndHour   Configured schedule end hour
     *
     * @return bool True if slot is available
     */
    public static function isSlotAvailable(
        array $slots,
        int $slotSecs,
        int $slotBase,
        int $ckindex,
        int $slotCount,
        int $durationSlots,
        int $scheduleStartHour,
        int $scheduleEndHour
    ): bool {
        // Nonpositive duration cannot be available.
        if ($durationSlots <= 0) {
            return false;
        }

        // Reject a start outside the bitmap, or a span needing an unrepresented slot.
        // The boundary slot (index $slotCount) is a valid LAST read, matching
        // freeSlotStarts(); a start at the boundary itself is still rejected.
        if ($ckindex < 0 || $ckindex >= $slotCount || $ckindex + $durationSlots - 1 > $slotCount) {
            return false;
        }

        $ckUtime = ($slotBase + $ckindex) * $slotSecs;

        // Same clinic-hours gate the staff cktime path applies.
        if (!ConfiguredScheduleHours::containsSlot($ckUtime, $durationSlots, $slotSecs, $scheduleStartHour, $scheduleEndHour)) {
            return false;
        }

        for ($j = $ckindex; $j < $ckindex + $durationSlots; ++$j) {
            $bits = $slots[$j] ?? 0;
            // applyInOfficePass() covers only the nominal range, so an explicit OUT
            // at the boundary never gains bit 4. Reject it explicitly.
            if ($bits >= 4 || ($j === $slotCount && ($bits & 2) !== 0)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Key provider-unavailable slot indices for the staff cktime lookup.
     *
     * cktime uses isset($prov[$j]) with $j a SLOT INDEX, so a plain list would
     * collide offsets with indices and report "Provider not available" for
     * occupied in-office slots.
     *
     * @param array<int> $outOfOffice
     * @return array<int, true>
     */
    public static function providerUnavailableKeys(array $outOfOffice): array
    {
        return array_fill_keys($outOfOffice, true);
    }

    /**
     * Convenience: compute slot base, count, and slots-per-day from date range and slot seconds.
     *
     * @return array{slotBase: int, slotCount: int, slotsPerDay: int}
     */
    public static function computeSlotMeta(string $fromDate, string $toDate, int $slotSecs): array
    {
        $slotstime = strtotime("$fromDate 00:00:00");
        $slotetime = strtotime("$toDate 00:00:00");
        $slotbase  = (int) ($slotstime / $slotSecs);
        $slotcount = (int) ($slotetime / $slotSecs) - $slotbase;
        $slotsperday = (int) (60 * 60 * 24 / $slotSecs);

        return [
            'slotBase' => $slotbase,
            'slotCount' => $slotcount,
            'slotsPerDay' => $slotsperday,
        ];
    }
}
