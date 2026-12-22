<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Notes;

use DateTimeImmutable;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\OpenPgp\Schema\SmartcardSchema;

final class DbSensitiveNoteStore implements SensitiveNoteStoreInterface
{
    public function insert(int $pid, int $authorUserId, string $ciphertext): SensitiveNote
    {
        SmartcardSchema::ensure();
        $id = QueryUtils::sqlInsert(
            'INSERT INTO `openpgp_sensitive_notes` (`pid`, `author_user_id`, `ciphertext`)
             VALUES (?, ?, ?)',
            [$pid, $authorUserId, $ciphertext],
        );
        return new SensitiveNote($id, $pid, $authorUserId, $ciphertext, new DateTimeImmutable('now'));
    }

    public function forPatient(int $pid): array
    {
        SmartcardSchema::ensure();
        $rows = QueryUtils::fetchRecords(
            'SELECT `id`, `pid`, `author_user_id`, `ciphertext`, `created`
             FROM `openpgp_sensitive_notes`
             WHERE `pid` = ?
             ORDER BY `id` ASC',
            [$pid],
        );
        $out = [];
        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            $author = $row['author_user_id'] ?? null;
            $cipher = $row['ciphertext'] ?? null;
            $created = $row['created'] ?? null;
            if (!is_string($cipher) || !is_string($created)) {
                continue;
            }
            $nid = is_int($id) ? $id : (is_string($id) && ctype_digit($id) ? (int) $id : 0);
            $aid = is_int($author) ? $author : (is_string($author) && ctype_digit($author) ? (int) $author : 0);
            $out[] = new SensitiveNote($nid, $pid, $aid, $cipher, new DateTimeImmutable($created));
        }
        return $out;
    }
}
