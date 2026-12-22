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

final class InMemorySensitiveNoteStore implements SensitiveNoteStoreInterface
{
    /** @var list<SensitiveNote> */
    private array $rows = [];

    private int $nextId = 1;

    public function insert(int $pid, int $authorUserId, string $ciphertext): SensitiveNote
    {
        $note = new SensitiveNote($this->nextId, $pid, $authorUserId, $ciphertext, new DateTimeImmutable('now'));
        $this->nextId++;
        $this->rows[] = $note;
        return $note;
    }

    public function forPatient(int $pid): array
    {
        $out = [];
        foreach ($this->rows as $note) {
            if ($note->pid === $pid) {
                $out[] = $note;
            }
        }
        return $out;
    }
}
