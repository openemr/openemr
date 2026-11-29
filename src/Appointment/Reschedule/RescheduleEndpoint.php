<?php

/**
 * RescheduleEndpoint
 *
 * The response to the calendar hover box's reschedule menu: a POST of `eid`, `from` (the date
 * the calendar showed the appointment on) and `to` (the new date), both Y-m-d, with the CSRF
 * token. {"saved": true} when the appointment moved; otherwise an error status with
 * {"saved": false, "reason": ...} that the box turns into a message. The caller checks the
 * user's access first.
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

        $eventId = $body['eid'] ?? null;
        $from = self::date($body['from'] ?? null);
        $to = self::date($body['to'] ?? null);
        if (!is_string($eventId) || !ctype_digit($eventId) || $eventId === '0' || $from === null || $to === null) {
            return self::failure('request', JsonResponse::HTTP_BAD_REQUEST);
        }

        return match ($this->reschedule->move((int) $eventId, $from, $to)) {
            RescheduleResult::Moved => new JsonResponse(['saved' => true]),
            RescheduleResult::NotFound => self::failure('not_found', JsonResponse::HTTP_NOT_FOUND),
            RescheduleResult::NotAPatientAppointment => self::failure('not_patient', JsonResponse::HTTP_CONFLICT),
            RescheduleResult::Repeating => self::failure('repeating', JsonResponse::HTTP_CONFLICT),
            RescheduleResult::MultipleProviders => self::failure('multiple_providers', JsonResponse::HTTP_CONFLICT),
            RescheduleResult::Changed => self::failure('changed', JsonResponse::HTTP_CONFLICT),
            RescheduleResult::SameDate => self::failure('same_date', JsonResponse::HTTP_BAD_REQUEST),
        };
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
