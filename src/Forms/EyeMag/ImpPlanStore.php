<?php

/**
 * Saves the eye exam's Impression/Plan list.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\EyeMag;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\Json;

/**
 * The form sends its whole Impression/Plan list on every change, and the list
 * replaces what is stored. The delete and the inserts run in one transaction
 * so that a read made while a save is under way (the form's autosave reply,
 * the report) sees the old list or the new one, never an empty or partial one.
 */
final class ImpPlanStore
{
    /**
     * The item fields stored, in insert order after form_id and pid.
     */
    public const FIELDS = ['title', 'code', 'codetype', 'codedesc', 'codetext', 'plan', 'PMSFH_link'];

    /**
     * Reads the list the form posts: a JSON array of objects. A missing field,
     * or one sent as null, is stored as ''. An empty array clears the list;
     * anything else that is not an array of objects (`{}`, `[[]]`) is refused.
     *
     * @return list<array<string, string>>
     * @throws \InvalidArgumentException when the text is not a JSON array of objects with scalar fields
     */
    public static function parse(string $json): array
    {
        try {
            // Objects stay objects, so {} is not mistaken for an empty list.
            $decoded = Json::decodeObjects($json);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('Impression/Plan list is not valid JSON', 0, $e);
        }
        if (!is_array($decoded)) {
            throw new \InvalidArgumentException('Impression/Plan list is not an array');
        }

        $items = [];
        foreach ($decoded as $item) {
            if (!$item instanceof \stdClass) {
                throw new \InvalidArgumentException('Impression/Plan item is not an object');
            }
            $fields = get_object_vars($item);
            $row = [];
            foreach (self::FIELDS as $field) {
                $value = $fields[$field] ?? '';
                if (!is_scalar($value)) {
                    throw new \InvalidArgumentException('Impression/Plan field is not a scalar');
                }
                $row[$field] = is_bool($value) ? ($value ? '1' : '') : (string) $value;
            }
            $items[] = $row;
        }
        return $items;
    }

    /**
     * Replaces the stored list for one form with $items, in their order.
     *
     * The table keeps one row per title and plan start (INSERT IGNORE), so an
     * item matching an earlier one in both is not stored.
     *
     * @param list<array<string, string>> $items as returned by parse()
     * @return list<int> the positions in $items of the items not stored
     */
    public static function replace(int $formId, int $pid, array $items): array
    {
        $skipped = [];
        QueryUtils::inTransaction(static function () use ($formId, $pid, $items, &$skipped): void {
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM form_eye_mag_impplan WHERE form_id = ? AND pid = ?',
                [$formId, $pid]
            );
            $insert = <<<'SQL'
                INSERT IGNORE INTO form_eye_mag_impplan (
                    form_id,
                    pid,
                    title,
                    code,
                    codetype,
                    codedesc,
                    codetext,
                    plan,
                    IMPPLAN_order,
                    PMSFH_link
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                SQL;
            foreach ($items as $order => $item) {
                QueryUtils::sqlStatementThrowException($insert, [
                    $formId,
                    $pid,
                    $item['title'],
                    $item['code'],
                    $item['codetype'],
                    $item['codedesc'],
                    $item['codetext'],
                    $item['plan'],
                    $order,
                    $item['PMSFH_link'],
                ]);
                if (QueryUtils::affectedRows() === 0) {
                    $skipped[] = $order;
                }
            }
        });
        return $skipped;
    }
}
