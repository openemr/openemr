<?php

/**
 * The response to the calendar hover box's reschedule menu and changeable lines.
 *
 * A move is a POST of `eid`, `from` (the date
 * the calendar showed the appointment on) and `to` (the new date), both Y-m-d, with the CSRF
 * token. {"saved": true} when the appointment moved; otherwise an error status with
 * {"saved": false, "reason": ...} that the box turns into a message. The caller checks the
 * user's access first.
 *
 * A line change posts `pc_change`, `eid` and `field` (a ChangeField value) with the token,
 * and either `options=1`, answered with {"current": value, "options": [{value, label, text}]},
 * or `expect` (the value the calendar showed) and `value`, answered as a move is, with the
 * optional `pid` (the patient the box showed it for) and `from` (the date, Y-m-d, it showed it
 * on).
 *
 * A drag on the day or week grid posts `pc_move`, `eid`, where the calendar showed it (`from`,
 * `from_time`, '' for a Visit List patient, and `from_provider`) and where it was dropped
 * (`to`, `time` H:i, `provider`, and `position`, the Order # on the Visit List it was dropped
 * on, `last` for after its last patient as the list is when it is saved, or '' for the grid),
 * answered as a move is. An optional `from_duration` (seconds) is the length the calendar showed,
 * refused as changed when the appointment no longer has it; an optional `duration` (1 second to
 * 30 days) is the length a Visit List patient gets on the grid: the Undo of a timed appointment
 * put on a list sends the length it had.
 *
 * A move or a drag with `check=1` is only checked, not saved: {"saved": false, "allowed": true}
 * when it would be saved, or the warning or refusal a save would get. A drag that asks before
 * saving checks first, so its question can carry the warning.
 *
 * What the site has turned off is refused as turned_off: a line change needs the hover box, a
 * grid drag needs drag and drop, and a move to another date needs either, since the box's
 * Reschedule and a drag in the month view both post it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\Reschedule;

use Closure;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final readonly class RescheduleEndpoint
{
    /**
     * @param Closure(string): bool $verifyCsrf  whether a posted CSRF token is the session's
     * @param bool                  $mayOverride whether the user may save despite a warning (a
     *                                           holiday, the provider not available), as the
     *                                           dialog lets only patients/appt write users
     * @param bool                  $followupIntervalShown whether the box shows follow-up
     *                                           intervals (gbl_appt_followup_interval); when it
     *                                           doesn't, a change to one is refused
     * @param bool                  $hoverBoxOn  whether the site shows the hover box
     *                                           (gbl_calendar_hover_box)
     * @param bool                  $dragDropOn  whether the site allows drag and drop
     *                                           (gbl_calendar_drag_drop)
     */
    public function __construct(
        private AppointmentReschedule $reschedule,
        private AppointmentChange $change,
        private AppointmentMove $drag,
        private Closure $verifyCsrf,
        private bool $mayOverride,
        private bool $followupIntervalShown = true,
        private bool $hoverBoxOn = true,
        private bool $dragDropOn = true,
    ) {
    }

    public function respond(Request $request): JsonResponse
    {
        if (!$request->isMethod('POST')) {
            return self::failure('method', JsonResponse::HTTP_METHOD_NOT_ALLOWED);
        }

        // Read the fields raw: InputBag's getters throw on an array value (eid[]=1).
        $body = $request->request->all();
        $token = $body['csrf_token_form'] ?? null;
        if (!is_string($token) || !($this->verifyCsrf)($token)) {
            return self::failure('csrf', JsonResponse::HTTP_FORBIDDEN);
        }

        $turnedOn = match (true) {
            array_key_exists('pc_change', $body) => $this->hoverBoxOn,
            array_key_exists('pc_move', $body) => $this->dragDropOn,
            default => $this->hoverBoxOn || $this->dragDropOn,
        };
        if (!$turnedOn) {
            return self::failure('turned_off', JsonResponse::HTTP_FORBIDDEN);
        }

        $eventId = self::eventId($body['eid'] ?? null);
        if ($eventId === null) {
            return self::failure('request', JsonResponse::HTTP_BAD_REQUEST);
        }
        if (array_key_exists('pc_change', $body)) {
            return $this->respondToChange($eventId, $body);
        }
        if (array_key_exists('pc_move', $body)) {
            return $this->respondToDrag($eventId, $body);
        }

        $from = self::date($body['from'] ?? null);
        $to = self::date($body['to'] ?? null);
        if ($from === null || $to === null) {
            return self::failure('request', JsonResponse::HTTP_BAD_REQUEST);
        }
        return $this->result($this->reschedule->move($eventId, $from, $to, $this->anyway($body), !self::checkOnly($body), self::sure($body)));
    }

    /**
     * A line of the box: its choices (options=1), or a change from expect to value.
     *
     * @param array<mixed> $body
     */
    private function respondToChange(int $eventId, array $body): JsonResponse
    {
        $fieldName = $body['field'] ?? null;
        $field = is_string($fieldName) ? ChangeField::tryFrom($fieldName) : null;
        // A line the box doesn't show can't be changed from it either.
        if ($field === null || ($field === ChangeField::FollowupInterval && !$this->followupIntervalShown)) {
            return self::failure('request', JsonResponse::HTTP_BAD_REQUEST);
        }

        if (($body['options'] ?? null) === '1') {
            $options = $this->change->options($eventId, $field);
            if ($options->refusal !== null) {
                return $this->result($options->refusal);
            }
            return new JsonResponse([
                'current' => $options->current,
                'options' => array_map(
                    static fn(ChangeOption $option): array => ['value' => $option->value, 'label' => $option->label, 'text' => $option->text],
                    $options->options
                ),
            ]);
        }

        $expect = $body['expect'] ?? null;
        $value = $body['value'] ?? null;
        // Typed text or a Stop # may be empty, before or after. Any other value never is, except an
        // Order # the list hasn't numbered yet, before it is given a place.
        $mayStartEmpty = $field->mayBeEmpty() || $field === ChangeField::Order;
        if (
            !is_string($expect) || !is_string($value)
            || ($value === '' && !$field->mayBeEmpty()) || ($expect === '' && !$mayStartEmpty)
        ) {
            return self::failure('request', JsonResponse::HTTP_BAD_REQUEST);
        }
        // The patient the box showed it for: a save or Undo doesn't reach an appointment since
        // given to another patient.
        $patient = $body['pid'] ?? null;
        $patientId = is_string($patient) && ctype_digit($patient) ? (int) $patient : null;
        // The date the box showed it on: a save or Undo doesn't reach an appointment since
        // moved to another date. A box loaded before the date was sent doesn't say.
        $shownDate = null;
        if (array_key_exists('from', $body)) {
            $from = self::date($body['from']);
            if ($from === null) {
                return self::failure('request', JsonResponse::HTTP_BAD_REQUEST);
            }
            $shownDate = $from->format('Y-m-d');
        }
        return $this->result($this->change->change($eventId, $field, $expect, $value, $this->anyway($body), self::sure($body), $patientId, $shownDate));
    }

    /**
     * A drag from one slot of the grid to another, or onto a Visit List.
     *
     * @param array<mixed> $body
     */
    private function respondToDrag(int $eventId, array $body): JsonResponse
    {
        // The length the calendar showed (from_duration), and the length (duration) a Visit List
        // patient gets on the grid: an Undo giving back what it had, else its category's.
        $from = self::slot($body['from'] ?? null, $body['from_time'] ?? null, $body['from_provider'] ?? null, $body['from_duration'] ?? '', PHP_INT_MAX);
        $to = self::slot($body['to'] ?? null, $body['time'] ?? null, $body['provider'] ?? null, $body['duration'] ?? '', CalendarSlot::LONGEST_DURATION);
        $position = $body['position'] ?? null;
        if ($from === null || $to === null || $to->time === '' || $to->duration === 0 || !is_string($position)) {
            return self::failure('request', JsonResponse::HTTP_BAD_REQUEST);
        }
        $place = null;
        if ($position === 'last') {
            $place = RescheduleStore::LAST_PLACE;
        } elseif ($position !== '') {
            $place = self::eventId($position);
            if ($place === null) {
                return self::failure('request', JsonResponse::HTTP_BAD_REQUEST);
            }
        }
        return $this->result($this->drag->move($eventId, $from, $to, $place, $this->anyway($body), !self::checkOnly($body), self::sure($body)));
    }

    private function result(RescheduleResult $result): JsonResponse
    {
        return match ($result) {
            RescheduleResult::Saved => new JsonResponse(['saved' => true]),
            RescheduleResult::NotFound => self::failure('not_found', JsonResponse::HTTP_NOT_FOUND),
            RescheduleResult::NotAPatientAppointment => self::failure('not_patient', JsonResponse::HTTP_CONFLICT),
            RescheduleResult::Repeating => self::failure('repeating', JsonResponse::HTTP_CONFLICT),
            RescheduleResult::MultipleProviders => self::failure('multiple_providers', JsonResponse::HTTP_CONFLICT),
            RescheduleResult::Changed => self::failure('changed', JsonResponse::HTTP_CONFLICT),
            RescheduleResult::Unchanged => self::failure('unchanged', JsonResponse::HTTP_BAD_REQUEST),
            RescheduleResult::NotChangeable => self::failure('not_changeable', JsonResponse::HTTP_CONFLICT),
            RescheduleResult::UnknownChoice => self::failure('unknown_choice', JsonResponse::HTTP_BAD_REQUEST),
            RescheduleResult::TooLong => self::failure('too_long', JsonResponse::HTTP_BAD_REQUEST),
            RescheduleResult::Holiday => $this->warning('holiday'),
            RescheduleResult::ProviderUnavailable => $this->warning('provider_unavailable'),
            RescheduleResult::SlotTaken => $this->warning('slot_taken'),
            RescheduleResult::Seen => self::failure('seen', JsonResponse::HTTP_CONFLICT),
            RescheduleResult::HasEncounter => self::failure('has_encounter', JsonResponse::HTTP_CONFLICT),
            // Any user who may move the block may answer this one.
            RescheduleResult::PastBlockDate => self::failure('past_block', JsonResponse::HTTP_CONFLICT, true),
            RescheduleResult::PastBlockProvider => self::failure('past_block_provider', JsonResponse::HTTP_CONFLICT, true),
            RescheduleResult::NoList => self::failure('no_list', JsonResponse::HTTP_CONFLICT),
            RescheduleResult::Allowed => new JsonResponse(['saved' => false, 'allowed' => true]),
        };
    }

    /**
     * Whether a move is only to be checked (check=1), not saved: a drag asks before it saves.
     *
     * @param array<mixed> $body
     */
    private static function checkOnly(array $body): bool
    {
        return ($body['check'] ?? null) === '1';
    }

    /**
     * Whether the user chose to save despite a warning (anyway=1), and may.
     *
     * @param array<mixed> $body
     */
    private function anyway(array $body): bool
    {
        return $this->mayOverride && ($body['anyway'] ?? null) === '1';
    }

    /**
     * Whether the user answered yes to moving a past Visit List block (sure=1), which any user
     * who may move the block may answer. It is its own answer, not anyway=1: a yes to it does
     * not pass the calendar's other warnings.
     *
     * @param array<mixed> $body
     */
    private static function sure(array $body): bool
    {
        return ($body['sure'] ?? null) === '1';
    }

    /**
     * A warning: the box asks whether to save anyway, or, when the user may not, says to choose
     * another (the reason ends in _choose).
     */
    private function warning(string $reason): JsonResponse
    {
        return $this->mayOverride
            ? self::failure($reason, JsonResponse::HTTP_CONFLICT, true)
            : self::failure($reason . '_choose', JsonResponse::HTTP_CONFLICT);
    }

    /**
     * A positive whole number posted as digits (an event ID, provider or place), or null.
     */
    private static function eventId(mixed $value): ?int
    {
        return is_string($value) && ctype_digit($value) && ltrim($value, '0') !== '' ? (int) $value : null;
    }

    /**
     * A slot of the grid from a posted date, time (H:i, or '' for none), provider and length
     * (seconds up to $longest, or '' for none), or null.
     */
    private static function slot(mixed $date, mixed $time, mixed $provider, mixed $duration, int $longest): ?CalendarSlot
    {
        $day = self::date($date);
        $providerId = self::eventId($provider);
        if ($day === null || $providerId === null || !is_string($time) || ($time !== '' && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1)) {
            return null;
        }
        // At most 18 digits, so the number fits in an int before it is compared with $longest.
        if (!is_string($duration) || ($duration !== '' && (!ctype_digit($duration) || strlen($duration) > 18))) {
            return null;
        }
        $seconds = $duration === '' ? null : (int) $duration;
        if ($seconds !== null && $seconds > $longest) {
            return null;
        }
        return new CalendarSlot($day, $time, $providerId, $seconds);
    }

    /**
     * A real Y-m-d date, or null.
     */
    private static function date(mixed $value): ?DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }

    /**
     * @param bool $confirm the box may ask the user and post again with anyway=1
     */
    private static function failure(string $reason, int $status, bool $confirm = false): JsonResponse
    {
        $answer = ['saved' => false, 'reason' => $reason];
        if ($confirm) {
            $answer['confirm'] = true;
        }
        return new JsonResponse($answer, $status);
    }
}
