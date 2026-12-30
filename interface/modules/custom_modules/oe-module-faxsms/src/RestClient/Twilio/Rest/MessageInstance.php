<?php

/**
 * A single Message resource. camelCase properties mapped from API snake_case;
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\FaxSMS\RestClient\Twilio\Rest;

/**
 * A single Message resource. camelCase properties mapped from API snake_case;
 * date fields are \DateTime to match the SDK the controller was written against.
 */
final class MessageInstance
{
    public ?string $sid = null;
    public ?string $uri = null;
    public ?string $to = null;
    public ?string $from = null;
    public ?string $body = null;
    public ?string $status = null;
    public ?string $direction = null;
    public ?string $errorCode = null;
    public ?string $errorMessage = null;
    public ?int $numSegments = null;
    public ?\DateTimeImmutable $dateCreated = null;
    public ?\DateTimeImmutable $dateUpdated = null;
    public ?\DateTimeImmutable $dateSent = null;

    /**
     * @param array<mixed, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        $m = new self();
        $m->sid = self::str($raw['sid'] ?? null);
        $m->uri = self::str($raw['uri'] ?? null);
        $m->to = self::str($raw['to'] ?? null);
        $m->from = self::str($raw['from'] ?? null);
        $m->body = self::str($raw['body'] ?? null);
        $m->status = self::str($raw['status'] ?? null);
        $m->direction = self::str($raw['direction'] ?? null);
        $m->errorCode = self::str($raw['error_code'] ?? null);
        $m->errorMessage = self::str($raw['error_message'] ?? null);
        $m->numSegments = self::intOrNull($raw['num_segments'] ?? null);
        $m->dateCreated = self::toDate($raw['date_created'] ?? null);
        $m->dateUpdated = self::toDate($raw['date_updated'] ?? null);
        $m->dateSent = self::toDate($raw['date_sent'] ?? null);
        return $m;
    }

    private static function str(mixed $value): ?string
    {
        return is_scalar($value) ? (string)$value : null;
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_scalar($value) ? (int)$value : null;
    }

    private static function toDate(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        // Twilio returns RFC 2822 dates (e.g. "Mon, 01 Jan 2024 12:00:00 +0000").
        // date_create() returns false on a bad string instead of throwing, which
        // avoids catching \Exception (and thus \ErrorException).
        $date = date_create_immutable($value);
        return $date instanceof \DateTimeImmutable ? $date : null;
    }
}
