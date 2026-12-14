<?php

/**
 * Which changes an update makes that a task's history keeps: its status, owner, queue, priority
 * and due date. TaskService compares the row it is about to update with the fields it writes, and
 * keeps each change in task_note in the same transaction.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Task;

use OpenEMR\Common\Uuid\UuidRegistry;

final class TaskChanges
{
    /** The task columns read to compare: the owner is one change, owner_type and owner_uuid together. */
    public const COLUMNS = ['status', 'owner_type', 'owner_uuid', 'queue', 'priority', 'due_date', 'snoozed_until', 'description', 'recurrence'];

    /** The kind each compared column is kept as, other than the owner. */
    private const KINDS = [
        'status' => 'status',
        'queue' => 'queue',
        'priority' => 'priority',
        'due_date' => 'due',
        'snoozed_until' => 'snooze',
        'description' => 'description',
        'recurrence' => 'recurrence',
    ];

    /**
     * The changes, by kind (status, owner, queue, priority, due, snooze, description, recurrence): the value before and after, the
     * owner as {type}/{uuid}. A column the update doesn't write isn't compared.
     *
     * @param array<mixed> $before the stored row, uuids as bytes
     * @param array<string, string|null> $fields the update's fields, uuids as strings
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    public static function between(array $before, array $fields): array
    {
        $changes = [];
        foreach (self::KINDS as $column => $kind) {
            if (!array_key_exists($column, $fields)) {
                continue;
            }
            $old = self::text($before[$column] ?? null);
            $new = self::text($fields[$column]);
            if ($old !== $new) {
                $changes[$kind] = [$old, $new];
            }
        }
        if (array_key_exists('owner_type', $fields) || array_key_exists('owner_uuid', $fields)) {
            $storedType = self::text($before['owner_type'] ?? null);
            $storedUuid = self::text($before['owner_uuid'] ?? null);
            $storedUuid = $storedUuid === null ? null : UuidRegistry::uuidToString($storedUuid);
            $old = self::reference($storedType, $storedUuid);
            // A field the update leaves out keeps its stored value; one it sends as null clears it.
            $new = self::reference(
                array_key_exists('owner_type', $fields) ? self::text($fields['owner_type']) : $storedType,
                array_key_exists('owner_uuid', $fields) ? self::text($fields['owner_uuid']) : $storedUuid,
            );
            if ($old === null ? $new !== null : ($new === null || strcasecmp($old, $new) !== 0)) {
                $changes['owner'] = [$old, $new];
            }
        }
        return $changes;
    }

    /** An owner as {type}/{uuid}, or null for none. */
    private static function reference(?string $type, ?string $uuid): ?string
    {
        return $type === null || $uuid === null ? null : $type . '/' . $uuid;
    }

    /** A stored or written value, or null for none or empty. */
    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
