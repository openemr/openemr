<?php

/**
 * Fired from DbRow_Signable::verify() after the built-in hash checks.
 *
 * A listener may mark verification as failed, but must never turn a failed
 * result into a success.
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

final class ESignVerifyEvent extends Event
{
    public const EVENT_NAME = 'esign.verify';

    public function __construct(
        private readonly int|string $tableId,
        private readonly string $tableName,
        private bool $valid,
    ) {
    }

    public function getTableId(): int|string
    {
        return $this->tableId;
    }

    public function getTableName(): string
    {
        return $this->tableName;
    }

    public function isValid(): bool
    {
        return $this->valid;
    }

    /**
     * Mark verification as failed. Calling this when already false is a no-op.
     * There is intentionally no way to set valid back to true.
     */
    public function markInvalid(): void
    {
        $this->valid = false;
    }
}
