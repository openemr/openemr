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

use OpenEMR\Common\Database\QueryUtils;

final class PhiAccessDisclosureService
{
    public function record(
        mixed $date,
        mixed $event,
        mixed $patientId,
        mixed $recipient,
        mixed $description,
        mixed $user,
    ): void {
        $this->write(
            'INSERT INTO extended_log (date, event, user, recipient, patient_id, description) VALUES (?, ?, ?, ?, ?, ?)',
            [
                self::text($date),
                self::text($event),
                self::text($user),
                self::text($recipient),
                self::id($patientId),
                self::text($description),
            ],
        );
    }

    /**
     * True when the disclosure id belongs to this patient and the row changed.
     */
    public function update(
        mixed $date,
        mixed $event,
        mixed $recipient,
        mixed $description,
        mixed $id,
        mixed $patientId,
    ): bool {
        $affected = $this->write(
            'UPDATE extended_log SET event = ?, date = ?, recipient = ?, description = ? WHERE id = ? AND patient_id = ?',
            [
                self::text($event),
                self::text($date),
                self::text($recipient),
                self::text($description),
                self::id($id),
                self::id($patientId),
            ],
        );

        return $affected > 0;
    }

    /**
     * True when the disclosure id belongs to this patient and the row was removed.
     */
    public function delete(mixed $id, mixed $patientId): bool
    {
        $affected = $this->write(
            'DELETE FROM extended_log WHERE id = ? AND patient_id = ?',
            [self::id($id), self::id($patientId)],
        );

        return $affected > 0;
    }

    /**
     * @param list<int|string> $binds
     */
    private function write(string $sql, array $binds): int
    {
        QueryUtils::sqlStatementThrowException($sql, $binds, noLog: true);
        $affected = QueryUtils::affectedRows();

        return is_int($affected) ? $affected : 0;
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

    private static function id(mixed $value): int|string
    {
        if (is_int($value) || is_string($value)) {
            return $value;
        }

        return 0;
    }
}
