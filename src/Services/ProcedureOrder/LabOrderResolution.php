<?php

/**
 * The procedure order row an OBR resolved to, and whether it had to be reloaded.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Claudio <claazzi@gmail.com>
 * @copyright Copyright (c) 2026 Claudio
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\ProcedureOrder;

final readonly class LabOrderResolution
{
    /**
     * @param array<mixed>|null $orderRow null when a dry-run results-only feed has no order yet
     */
    private function __construct(
        public ?array $orderRow,
        public bool $reloaded,
        public ?string $errorMessage,
    ) {
    }

    /**
     * @param array<mixed>|null $orderRow
     */
    public static function resolved(?array $orderRow, bool $reloaded): self
    {
        return new self($orderRow, $reloaded, null);
    }

    public static function failed(string $message): self
    {
        return new self(null, false, $message);
    }
}
