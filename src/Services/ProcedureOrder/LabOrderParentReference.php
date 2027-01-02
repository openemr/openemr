<?php

/**
 * The parent report and result a child OBR references.
 *
 * OBR-29 names the parent report by its filler identifier and OBR-26 the parent
 * result. A bidirectional child whose parent is not in the current patient group
 * is refused unless the OBR has an order number of its own, because otherwise it
 * would fall back to the preceding OBR's order. A results-only report resolves
 * its own order from OBR-3 instead.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Claudio <claazzi@gmail.com>
 * @copyright Copyright (c) 2026 Claudio
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\ProcedureOrder;

use OpenEMR\Common\Hl7\Hl7Field;

final readonly class LabOrderParentReference
{
    private function __construct(
        private bool $present,
        private string $parentReportKey,
        private string $parentResultKey,
    ) {
    }

    /**
     * @param non-empty-string $componentSeparator
     */
    public static function fromObr(
        string $obr29Field,
        string $obr26Field,
        string $componentSeparator,
        string $fieldSeparator,
        string $escapeCharacter,
    ): self {
        if ($obr29Field === '') {
            return new self(false, '', '');
        }

        $reportParts = explode($componentSeparator, $obr29Field);
        $parentReportKey = str_replace(
            $escapeCharacter,
            $componentSeparator,
            Hl7Field::firstComponent($reportParts[1] ?? '', $componentSeparator)
        );
        if ($parentReportKey === '') {
            return new self(false, '', '');
        }

        $resultParts = explode($componentSeparator, $obr26Field);
        $parentResultIdentifier = str_replace(
            $escapeCharacter,
            $componentSeparator,
            Hl7Field::firstComponent($resultParts[0] ?? '', $componentSeparator)
        );
        $parentResultSubId = Hl7Field::firstComponent($resultParts[1] ?? '', $componentSeparator);

        return new self(
            true,
            $parentReportKey,
            $parentResultIdentifier . $fieldSeparator . $parentResultSubId,
        );
    }

    public function parentReportKey(): string
    {
        return $this->present ? $this->parentReportKey : '';
    }

    public function parentResultKey(): string
    {
        return $this->present ? $this->parentResultKey : '';
    }

    /**
     * Returns the error to log when a bidirectional child cannot resolve its
     * parent and has no order number of its own.
     */
    public function unresolvedParentError(bool $parentFound, bool $hasOwnOrderNumber): ?string
    {
        if (!$this->present || $parentFound || $hasOwnOrderNumber) {
            return null;
        }

        return xl('Parent report not found in this patient group') . ': ' . $this->parentReportKey;
    }
}
