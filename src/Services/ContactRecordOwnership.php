<?php

/**
 * Checks that submitted addresses, telecoms and relations belong to the contact being saved
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use OpenEMR\Common\Database\QueryUtils;

final readonly class ContactRecordOwnership
{
    /**
     * Check every row before any of them is saved, so a refused save changes nothing.
     *
     * An added row gets a new id, so the id submitted with it doesn't matter.
     *
     * @param array<mixed> $rows submitted rows
     * @throws ContactRecordOwnershipException when a row that isn't being added is not one of the contact's
     */
    public function assertOwned(ContactRecordTable $table, int $contactId, array $rows): void
    {
        $ids = [];
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['data_action'] ?? '') === 'ADD') {
                continue;
            }
            $id = $row[$table->idField()] ?? null;
            // Callers skip a row with no id.
            if (in_array($id, [null, '', '0', 0], true)) {
                continue;
            }
            $ids[] = $this->parseId($id);
        }
        if ($ids === []) {
            return;
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $owned = QueryUtils::fetchTableColumn(
            "SELECT id FROM {$table->value} WHERE contact_id = ? AND id IN ($placeholders)",
            'id',
            [$contactId, ...$ids]
        );
        $ownedIds = array_map(intval(...), array_filter($owned, is_numeric(...)));
        if (array_diff($ids, $ownedIds) !== []) {
            throw new ContactRecordOwnershipException('A submitted record does not belong to this contact');
        }
    }

    /**
     * Accept whole numbers only: MySQL would read "12x" as 12.
     */
    private function parseId(mixed $id): int
    {
        if (is_int($id) || (is_string($id) && ctype_digit($id))) {
            return (int) $id;
        }
        throw new ContactRecordOwnershipException('A submitted record id is not a number');
    }
}
