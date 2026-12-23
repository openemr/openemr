<?php

/**
 * Fired after a successful insert into esign_signatures.
 *
 * With no listeners attached, e-sign behaviour is unchanged.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Events\ESign;

use Symfony\Contracts\EventDispatcher\Event;

final class ESignSignedEvent extends Event
{
    public const EVENT_NAME = 'esign.signed';

    /** @var list<string> */
    private array $warnings = [];

    /**
     * @param array<mixed> $data Signable payload from SignableIF::getData()
     */
    public function __construct(
        private readonly int|string $signatureId,
        private readonly int|string $tableId,
        private readonly string $tableName,
        private readonly int $userId,
        private readonly bool $locked,
        private readonly mixed $amendment,
        private readonly array $data,
    ) {
    }

    public function getSignatureId(): int|string
    {
        return $this->signatureId;
    }

    public function getTableId(): int|string
    {
        return $this->tableId;
    }

    public function getTableName(): string
    {
        return $this->tableName;
    }

    public function getUserId(): int
    {
        return $this->userId;
    }

    public function isLocked(): bool
    {
        return $this->locked;
    }

    public function getAmendment(): mixed
    {
        return $this->amendment;
    }

    /**
     * @return array<mixed>
     */
    public function getData(): array
    {
        return $this->data;
    }

    public function addWarning(string $message): void
    {
        if ($message === '') {
            return;
        }
        $this->warnings[] = $message;
    }

    /**
     * @return list<string>
     */
    public function getWarnings(): array
    {
        return $this->warnings;
    }
}
