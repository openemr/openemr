<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Signature;

final class InMemorySignatureRepository implements SignatureRepositoryInterface
{
    /** @var list<SignatureRecord> */
    private array $rows = [];

    private int $nextId = 1;

    public function store(SignatureRecord $record): SignatureRecord
    {
        $stored = new SignatureRecord(
            $record->targetType,
            $record->targetId,
            $record->keyFingerprint,
            $record->payloadSha3512,
            $record->armoredSignature,
            $record->payload,
            $this->nextId++,
        );
        $this->rows[] = $stored;
        return $stored;
    }

    public function findByTarget(SignatureTargetType $type, int $targetId): array
    {
        return array_values(array_filter(
            $this->rows,
            static fn (SignatureRecord $r): bool => $r->targetType === $type && $r->targetId === $targetId,
        ));
    }
}
