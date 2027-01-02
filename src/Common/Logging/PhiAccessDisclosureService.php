<?php

/**
 * Accounting of disclosures.
 *
 * This is the HIPAA disclosure list in extended_log. It is separate from the
 * immutable event log: a disclosure entry can be corrected or removed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging;

use Composer\Pcre\Preg;
use OpenEMR\Common\Database\QueryUtils;

final class PhiAccessDisclosureService
{
    public const MAX_RECIPIENT_LENGTH = 255;

    /** @var callable(string, list<int|string>): (array<mixed>|false) */
    private $queryRow;

    /** @var callable(string, list<int|string>): (array<mixed>|false) */
    private $readRow;

    /** @var callable(string, list<int|string>): int */
    private $executeWrite;

    /**
     * @param (callable(string, list<int|string>): (array<mixed>|false))|null $queryRow
     * @param (callable(string, list<int|string>): int)|null                  $executeWrite
     * @param (callable(string, list<int|string>): (array<mixed>|false))|null $readRow
     */
    public function __construct(
        ?callable $queryRow = null,
        ?callable $executeWrite = null,
        ?callable $readRow = null,
    ) {
        $this->queryRow = $queryRow ?? static fn (string $sql, array $binds): array|false => QueryUtils::querySingleRow($sql, $binds, log: false);
        $this->readRow = $readRow ?? $queryRow ?? static fn (string $sql, array $binds): array|false => QueryUtils::querySingleRow($sql, $binds);
        $this->executeWrite = $executeWrite ?? static function (string $sql, array $binds): int {
            QueryUtils::sqlStatementThrowException($sql, $binds, noLog: true);
            $affected = QueryUtils::affectedRows();

            return is_int($affected) ? $affected : 0;
        };
    }

    public function record(
        mixed $date,
        mixed $event,
        mixed $patientId,
        mixed $recipient,
        mixed $description,
        mixed $user,
    ): void {
        $patientValue = self::positiveId($patientId);
        if ($patientValue === null) {
            throw new \InvalidArgumentException('A disclosure needs a patient');
        }
        $recipientValue = self::recipient($recipient);
        if (!$this->chartRowExists($patientValue)) {
            throw new \InvalidArgumentException('A disclosure needs an open chart');
        }
        $this->write(
            'INSERT INTO extended_log (date, event, user, recipient, patient_id, description) VALUES (?, ?, ?, ?, ?, ?)',
            [
                self::text($date),
                self::text($event),
                self::text($user),
                $recipientValue,
                $patientValue,
                self::text($description),
            ],
        );
    }

    /**
     * True when patient_data still has this chart. A merged source pid does not.
     */
    private function chartRowExists(int $patientId): bool
    {
        $row = ($this->queryRow)(
            <<<'SQL'
            SELECT pid
            FROM patient_data
            WHERE pid = ?
            SQL,
            [$patientId],
        );
        if (!is_array($row)) {
            return false;
        }
        $pid = $row['pid'] ?? null;

        return $pid === $patientId
            || (is_string($pid) && ctype_digit($pid) && (int) $pid === $patientId);
    }

    /**
     * The disclosure row for this patient, or null when it is not on the chart.
     *
     * @return array{date: string, recipient: string, description: string, event: string}|null
     */
    public function find(mixed $id, mixed $patientId): ?array
    {
        $idValue = self::positiveId($id);
        $patientValue = self::positiveId($patientId);
        if ($idValue === null || $patientValue === null) {
            return null;
        }
        $row = ($this->readRow)(
            <<<'SQL'
            SELECT
                date,
                recipient,
                description,
                event
            FROM extended_log
            WHERE id = ? AND patient_id = ?
            SQL,
            [$idValue, $patientValue],
        );
        if (!is_array($row)) {
            return null;
        }
        $date = $row['date'] ?? null;
        $recipient = $row['recipient'] ?? null;
        $description = $row['description'] ?? null;
        $event = $row['event'] ?? null;

        return [
            'date' => is_string($date) ? $date : '',
            'recipient' => is_string($recipient) ? $recipient : '',
            'description' => is_string($description) ? $description : '',
            'event' => is_string($event) ? $event : '',
        ];
    }

    /**
     * True when this patient owns the disclosure.
     * A row that already holds these values still belongs to the patient.
     */
    public function update(
        mixed $date,
        mixed $event,
        mixed $recipient,
        mixed $description,
        mixed $id,
        mixed $patientId,
    ): bool {
        $idValue = self::positiveId($id);
        $patientValue = self::positiveId($patientId);
        if ($idValue === null || $patientValue === null) {
            return false;
        }
        $recipientValue = self::recipient($recipient);
        $affected = $this->write(
            'UPDATE extended_log SET event = ?, date = ?, recipient = ?, description = ? WHERE id = ? AND patient_id = ?',
            [
                self::text($event),
                self::text($date),
                $recipientValue,
                self::text($description),
                $idValue,
                $patientValue,
            ],
        );
        if ($affected > 0) {
            return true;
        }

        return $this->owns($idValue, $patientValue, $date, $event, $recipientValue, $description);
    }

    /**
     * True when extended_log still has this id for this patient with the exact
     * requested values, including date (prevents a date-only edit after a merge
     * race from being reported as saved).
     */
    private function owns(int $id, int $patientId, mixed $date, mixed $event, mixed $recipient, mixed $description): bool
    {
        $row = ($this->queryRow)(
            <<<'SQL'
            SELECT
                date,
                event,
                recipient,
                description
            FROM extended_log
            WHERE id = ? AND patient_id = ?
            SQL,
            [$id, $patientId],
        );
        if (!is_array($row)) {
            return false;
        }

        return self::normalizeDate($row['date'] ?? '') === self::normalizeDate($date)
            && self::text($row['event'] ?? '') === self::text($event)
            && self::text($row['recipient'] ?? '') === self::text($recipient)
            && self::text($row['description'] ?? '') === self::text($description);
    }

    /**
     * True when the disclosure id belongs to this patient and the row was removed.
     */
    public function delete(mixed $id, mixed $patientId): bool
    {
        $idValue = self::positiveId($id);
        $patientValue = self::positiveId($patientId);
        if ($idValue === null || $patientValue === null) {
            return false;
        }
        $affected = $this->write(
            'DELETE FROM extended_log WHERE id = ? AND patient_id = ?',
            [$idValue, $patientValue],
        );

        return $affected > 0;
    }

    /**
     * @param list<int|string> $binds
     */
    private function write(string $sql, array $binds): int
    {
        return ($this->executeWrite)($sql, $binds);
    }

    private static function recipient(mixed $value): string
    {
        $recipient = self::text($value);
        if (mb_strlen($recipient, 'UTF-8') > self::MAX_RECIPIENT_LENGTH) {
            throw new \InvalidArgumentException('Recipient must be 255 characters or fewer');
        }

        return $recipient;
    }

    private static function normalizeDate(mixed $value): string
    {
        $text = trim(self::text($value));
        $pattern = '/\A(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T](\d{1,2}):(\d{1,2})(?::(\d{1,2}))?)?\z/';
        if (Preg::match($pattern, $text, $parts) === 1) {
            return sprintf(
                '%s-%02d-%02d %02d:%02d:%02d',
                $parts[1] ?? '',
                (int) ($parts[2] ?? 0),
                (int) ($parts[3] ?? 0),
                (int) ($parts[4] ?? 0),
                (int) ($parts[5] ?? 0),
                (int) ($parts[6] ?? 0),
            );
        }

        return $text;
    }

    private static function text(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value)) {
            return (string) $value;
        }

        return '';
    }

    /**
     * Null when the value is not a disclosure id or a patient id.
     * Zero and an empty string would match a patient_id of 0.
     */
    private static function positiveId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && ctype_digit($value)) {
            $number = (int) $value;
            $canonical = ltrim($value, '0');
            if ($number <= 0 || (string) $number !== $canonical) {
                return null;
            }

            return $number;
        }

        return null;
    }
}
