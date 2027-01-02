<?php

/**
 * The response to the Flow Board's dropdowns: a POST of `eid` with `status` or `room` (or
 * both), or with `category` (visit type) or `provider` (or both), ids. {"saved": true} on
 * success; otherwise an error status with {"saved": false, "reason": ...} that the board turns
 * into a generic message. Any appointment access may change a status or room, as the old
 * status popup allowed; a visit type or provider change needs appointment write access.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Appointment\FlowBoard;

use Composer\Pcre\Preg;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final readonly class FlowBoardChangeEndpoint
{
    /**
     * @param bool $canChangeDetails the user has write access to appointments
     */
    public function __construct(
        private FlowBoardChange $change,
        private FlowBoardDetailChange $detailChange,
        private bool $canChangeDetails,
    ) {
    }

    public function respond(Request $request, string $user): JsonResponse
    {
        if (!$request->isMethod('POST')) {
            return self::failure('method', JsonResponse::HTTP_METHOD_NOT_ALLOWED);
        }

        // Read the fields raw: InputBag's getters throw on an array value (eid[]=1).
        $body = $request->request->all();
        $eventId = $body['eid'] ?? null;
        // The date the board showed the appointment on (Ymd): a change doesn't reach an
        // appointment since moved to another date. A board loaded before the date was sent
        // doesn't say.
        $shownDate = null;
        if (array_key_exists('date', $body)) {
            $shownDate = self::shownDate($body['date']);
            if ($shownDate === null) {
                return self::failure('request', JsonResponse::HTTP_BAD_REQUEST);
            }
        }
        $status = $body['status'] ?? null;
        $room = $body['room'] ?? null;
        $category = $body['category'] ?? null;
        $provider = $body['provider'] ?? null;
        if (!is_string($eventId) || !ctype_digit($eventId)) {
            return self::failure('request', JsonResponse::HTTP_BAD_REQUEST);
        }

        // A status or room change and a visit type or provider change are made apart.
        if ($category !== null || $provider !== null) {
            if (
                $status !== null
                || $room !== null
                || !self::isIdOrNull($category)
                || !self::isIdOrNull($provider)
            ) {
                return self::failure('request', JsonResponse::HTTP_BAD_REQUEST);
            }
            if (!$this->canChangeDetails) {
                return self::respondTo(FlowBoardChangeResult::NotAllowed);
            }
            return self::respondTo($this->detailChange->apply(
                (int) $eventId,
                is_string($category) ? (int) $category : null,
                is_string($provider) ? (int) $provider : null,
                $shownDate,
            ));
        }

        if (
            !is_string($status) && $status !== null
            || !is_string($room) && $room !== null
            || ($status === null && $room === null)
            || $status === ''
        ) {
            return self::failure('request', JsonResponse::HTTP_BAD_REQUEST);
        }

        return self::respondTo($this->change->apply((int) $eventId, $status, $room, $user, $shownDate));
    }

    /**
     * @phpstan-assert-if-true numeric-string|null $value
     */
    private static function isIdOrNull(mixed $value): bool
    {
        return $value === null || (is_string($value) && ctype_digit($value) && $value !== '0');
    }

    private static function respondTo(FlowBoardChangeResult $result): JsonResponse
    {
        return match ($result) {
            FlowBoardChangeResult::Saved => new JsonResponse(['saved' => true]),
            FlowBoardChangeResult::NotFound => self::failure('not_found', JsonResponse::HTTP_NOT_FOUND),
            FlowBoardChangeResult::Repeating => self::failure('repeating', JsonResponse::HTTP_CONFLICT),
            FlowBoardChangeResult::UnknownStatus => self::failure('status', JsonResponse::HTTP_BAD_REQUEST),
            FlowBoardChangeResult::UnknownRoom => self::failure('room', JsonResponse::HTTP_BAD_REQUEST),
            FlowBoardChangeResult::UnknownCategory => self::failure('category', JsonResponse::HTTP_BAD_REQUEST),
            FlowBoardChangeResult::UnknownProvider => self::failure('provider', JsonResponse::HTTP_BAD_REQUEST),
            FlowBoardChangeResult::VisitList => self::failure('visit_list', JsonResponse::HTTP_CONFLICT),
            FlowBoardChangeResult::ProviderGroup => self::failure('provider_group', JsonResponse::HTTP_CONFLICT),
            FlowBoardChangeResult::Refused => self::failure('refused', JsonResponse::HTTP_CONFLICT),
            FlowBoardChangeResult::NotAllowed => self::failure('access', JsonResponse::HTTP_FORBIDDEN),
            FlowBoardChangeResult::Changed => self::failure('changed', JsonResponse::HTTP_CONFLICT),
        };
    }

    /**
     * A posted board date (Ymd) as Y-m-d, or null when it isn't a real date.
     */
    private static function shownDate(mixed $value): ?string
    {
        if (!is_string($value) || !Preg::isMatch('/^[0-9]{8}$/', $value)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Ymd', $value);
        return $date !== false && $date->format('Ymd') === $value ? $date->format('Y-m-d') : null;
    }

    private static function failure(string $reason, int $status): JsonResponse
    {
        return new JsonResponse(['saved' => false, 'reason' => $reason], $status);
    }
}
