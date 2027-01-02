<?php

/**
 * AppointmentReason
 *
 * Why the patient is coming, as staff chose or typed it: one or more reasons, in the order staff
 * put them in. They are stored with the appointment as text (pc_reason, "Diabetes; Knee pain")
 * with each reason's code at the same place in pc_reason_code ("SNOMED-CT:73211009;"), empty for
 * a reason that was typed. A reason is not the comment, which stays in pc_hometext.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2027 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment;

use Composer\Pcre\Preg;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use Symfony\Component\HttpFoundation\ParameterBag;

final readonly class AppointmentReason
{
    /** The length of pc_reason and of pc_reason_code, in characters. */
    public const MAX_LENGTH = 255;

    /** The reason an encounter gets when the appointment has none, in English. */
    public const DEFAULT_VISIT_REASON = 'Please indicate visit reason';

    /**
     * @param string $text  the reasons, separated by "; ", or '' for none
     * @param string $codes each reason's code in the same order, separated by ";", or '' when
     *                      none has one
     */
    public function __construct(
        public string $text = '',
        public string $codes = '',
    ) {
    }

    /**
     * Whether the site shows the appointment reason (UI/UX Enhancements > Show Appointment
     * Reason). Saved reasons are kept while it doesn't.
     */
    public static function enabled(): bool
    {
        return OEGlobalsBag::getInstance()->getBoolean('gbl_appt_reason');
    }

    /**
     * Reasons as typed or posted, with each one's code: the one it already has on this
     * appointment, else the one the Appointment Reasons list gives its title, else none.
     *
     * @param array<array-key, string> $listCodes the list's codes by lowercase title
     *                                            (AppointmentReasonList::codes())
     */
    public static function fromText(string $text, self $stored, array $listCodes): self
    {
        $kept = $stored->codesByReason();
        $reasons = self::split($text);
        $codes = [];
        foreach ($reasons as $reason) {
            $key = mb_strtolower($reason);
            $codes[] = ($kept[$key] ?? '') !== '' ? $kept[$key] : ($listCodes[$key] ?? '');
        }
        return new self(implode('; ', $reasons), array_filter($codes, static fn(string $code): bool => $code !== '') === [] ? '' : implode(';', $codes));
    }

    /**
     * The text as it is saved: one line, one space after each semicolon, no empty reason and no
     * reason twice.
     */
    public static function normalize(string $text): string
    {
        return implode('; ', self::split($text));
    }

    /**
     * Whether either column is too short for it. A save refuses it rather than cut it.
     */
    public function isTooLong(): bool
    {
        return mb_strlen($this->text) > self::MAX_LENGTH || mb_strlen($this->codes) > self::MAX_LENGTH;
    }

    /**
     * The reasons the appointment editor posted, or null when they are not to change: the form
     * has no such field (the Provider tab), or the setting is off, whatever was posted.
     *
     * @param ParameterBag $post    the editor's posted form
     * @param bool         $shown   whether the setting is on
     * @param int          $eventId the stored appointment, 0 when new
     */
    public static function posted(ParameterBag $post, bool $shown, int $eventId): ?self
    {
        if (!$shown || !$post->has('form_reason')) {
            return null;
        }
        return self::fromText($post->getString('form_reason'), self::stored($eventId), AppointmentReasonList::codes());
    }

    /**
     * The reasons for a row the editor saves from a stored appointment: one that replaces part
     * of a repeating appointment, one for an added provider, or a duplicate. They are the posted
     * ones, or when those are not to change, the stored ones. As with the follow-up, another
     * patient doesn't inherit them: staff could not see them.
     *
     * @param ParameterBag $post    the editor's posted form
     * @param bool         $shown   whether the setting is on
     * @param int          $eventId the stored appointment, 0 when new
     */
    public static function kept(ParameterBag $post, bool $shown, int $eventId): self
    {
        return self::posted($post, $shown, $eventId) ?? self::stored($eventId, FollowupInterval::postedPatientId($post));
    }

    /**
     * The reasons an appointment has; none when it doesn't exist, or is for another patient than
     * $patientId when that is given (0 for no patient).
     */
    public static function stored(int $eventId, ?int $patientId = null): self
    {
        if ($eventId <= 0) {
            return new self();
        }
        $row = QueryUtils::querySingleRow(
            'SELECT pc_pid, pc_reason, pc_reason_code FROM openemr_postcalendar_events WHERE pc_eid = ?',
            [$eventId]
        );
        if (!is_array($row)) {
            return new self();
        }
        $storedPid = is_numeric($row['pc_pid'] ?? null) ? (int) $row['pc_pid'] : 0;
        if ($patientId !== null && $storedPid !== $patientId) {
            return new self();
        }
        return new self(
            is_string($row['pc_reason'] ?? null) ? $row['pc_reason'] : '',
            is_string($row['pc_reason_code'] ?? null) ? $row['pc_reason_code'] : ''
        );
    }

    /**
     * The visit reason of an encounter created from an appointment while the setting is on: the
     * appointment's reasons, else the text that asks for one. Never the comment.
     *
     * @param mixed $reason pc_reason
     */
    public static function forEncounter(mixed $reason): string
    {
        return is_string($reason) && trim($reason) !== '' ? $reason : xl(self::DEFAULT_VISIT_REASON);
    }

    /**
     * The chief complaint a document gets while the setting is on: the encounter's own reason,
     * which check-in filled from the appointment and the provider may have changed since; while
     * nobody has given it one, the appointment's. Never the comment.
     *
     * @param mixed $encounterReason form_encounter.reason
     * @param mixed $events          that day's appointments, from fetchEvents()
     * @param mixed $patientId       pid of the encounter
     */
    public static function chiefComplaint(mixed $encounterReason, mixed $events, mixed $patientId): string
    {
        $encounter = is_string($encounterReason) ? $encounterReason : '';
        $none = ['', self::DEFAULT_VISIT_REASON, xl(self::DEFAULT_VISIT_REASON)];
        if (!in_array(trim($encounter), $none, true) || !is_iterable($events) || !is_numeric($patientId)) {
            return $encounter;
        }
        foreach ($events as $event) {
            $reason = is_array($event) ? $event['pc_reason'] ?? null : null;
            if (is_string($reason) && trim($reason) !== '' && is_numeric($event['pid'] ?? null) && (int) $event['pid'] === (int) $patientId) {
                $encounter = $reason; // the day's last, as with comments
            }
        }
        return $encounter;
    }

    /**
     * @return array<array-key, string> codes by lowercase reason
     */
    private function codesByReason(): array
    {
        $codes = explode(';', $this->codes);
        $byReason = [];
        foreach (self::split($this->text) as $index => $reason) {
            $byReason[mb_strtolower($reason)] = trim($codes[$index] ?? '');
        }
        return $byReason;
    }

    /**
     * @return list<string>
     */
    private static function split(string $text): array
    {
        $reasons = [];
        // The spaces JavaScript's \s matches, a no-break space among them, as the Reason field does.
        foreach (explode(';', mb_scrub($text)) as $part) {
            $reason = trim(Preg::replace('/[\s\p{Z}\x{FEFF}]+/u', ' ', $part));
            if ($reason !== '') {
                $reasons[mb_strtolower($reason)] ??= $reason;
            }
        }
        return array_values($reasons);
    }
}
