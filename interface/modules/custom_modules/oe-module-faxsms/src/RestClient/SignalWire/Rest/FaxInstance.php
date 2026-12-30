<?php

/**
 * A single fax resource. camelCase properties mapped from API snake_case.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\FaxSMS\RestClient\SignalWire\Rest;

/**
 * A single fax resource. camelCase properties mapped from API snake_case.
 */
final class FaxInstance
{
    public ?string $sid = null;
    public ?string $status = null;
    public ?string $direction = null;
    public ?string $from = null;
    public ?string $to = null;
    public ?int $numPages = null;
    public ?int $duration = null;
    public ?\DateTimeImmutable $dateCreated = null;
    public ?string $mediaUrl = null;

    /**
     * @param array<mixed, mixed> $raw
     */
    public static function fromArray(array $raw): self
    {
        $fax = new self();
        $fax->sid = self::str($raw['sid'] ?? null);
        $fax->status = self::str($raw['status'] ?? null);
        $fax->direction = self::str($raw['direction'] ?? null);
        $fax->from = self::str($raw['from'] ?? null);
        $fax->to = self::str($raw['to'] ?? null);
        $fax->numPages = self::intOrNull($raw['num_pages'] ?? $raw['pages'] ?? null);
        $fax->duration = self::intOrNull($raw['duration'] ?? null);
        $fax->mediaUrl = self::str($raw['media_url'] ?? null);
        $fax->dateCreated = self::toDate($raw['date_created'] ?? null);

        return $fax;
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
        // SignalWire LaML returns RFC 2822 / ISO 8601 dates. date_create_immutable()
        // returns false on a bad string instead of throwing, which avoids catching
        // \Exception (and thus \ErrorException).
        $date = date_create_immutable($value);
        return $date instanceof \DateTimeImmutable ? $date : null;
    }
}
