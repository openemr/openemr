<?php

/**
 * RescheduleEndpoint
 *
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
 * or `expect` (the value the calendar showed) and `value`, answered as a move is.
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
     * @param Closure(string): bool $verifyCsrf whether a posted CSRF token is the session's
     */
    public function __construct(
        private AppointmentReschedule $reschedule,
        private AppointmentChange $change,
        private Closure $verifyCsrf,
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

        $eventId = self::eventId($body['eid'] ?? null);
        if ($eventId === null) {
            return self::failure('request', JsonResponse::HTTP_BAD_REQUEST);
        }
        if (array_key_exists('pc_change', $body)) {
            return $this->respondToChange($eventId, $body);
        }

        $from = self::date($body['from'] ?? null);
        $to = self::date($body['to'] ?? null);
        if ($from === null || $to === null) {
            return self::failure('request', JsonResponse::HTTP_BAD_REQUEST);
        }
        return self::result($this->reschedule->move($eventId, $from, $to));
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
        if ($field === null) {
            return self::failure('request', JsonResponse::HTTP_BAD_REQUEST);
        }

        if (($body['options'] ?? null) === '1') {
            $options = $this->change->options($eventId, $field);
            if ($options->refusal !== null) {
                return self::result($options->refusal);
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
        // A comment may be empty, before or after; a picked value never is.
        if (!is_string($expect) || !is_string($value) || ($field->isPicked() && ($expect === '' || $value === ''))) {
            return self::failure('request', JsonResponse::HTTP_BAD_REQUEST);
        }
        return self::result($this->change->change($eventId, $field, $expect, $value));
    }

    private static function result(RescheduleResult $result): JsonResponse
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
        };
    }

    /**
     * A positive event ID posted as digits, or null.
     */
    private static function eventId(mixed $value): ?int
    {
        return is_string($value) && ctype_digit($value) && ltrim($value, '0') !== '' ? (int) $value : null;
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

    private static function failure(string $reason, int $status): JsonResponse
    {
        return new JsonResponse(['saved' => false, 'reason' => $reason], $status);
    }
}
