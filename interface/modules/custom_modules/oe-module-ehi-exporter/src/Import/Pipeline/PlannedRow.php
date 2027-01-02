<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Pipeline;

use OpenEMR\Modules\EhiExporter\Import\Source\SourceRow;

/**
 * A source row with the action the import will take for it.
 */
final readonly class PlannedRow
{
    /**
     * @param array<string, string|int|null> $data the values to write, for RowAction::Insert
     * @param ?int $targetId the existing OpenEMR record, for RowAction::Link and RowAction::Skip
     * @param list<string> $messages why the row is Ambiguous or Invalid
     */
    private function __construct(
        public SourceRow $row,
        public string $sourceId,
        public RowAction $action,
        public array $data = [],
        public ?int $targetId = null,
        public array $messages = [],
    ) {
    }

    /**
     * @param array<string, string|int|null> $data
     */
    public static function insert(SourceRow $row, string $sourceId, array $data): self
    {
        return new self($row, $sourceId, RowAction::Insert, data: $data);
    }

    public static function link(SourceRow $row, string $sourceId, int $targetId): self
    {
        return new self($row, $sourceId, RowAction::Link, targetId: $targetId);
    }

    public static function skip(SourceRow $row, string $sourceId, int $targetId): self
    {
        return new self($row, $sourceId, RowAction::Skip, targetId: $targetId);
    }

    /**
     * @param list<int> $candidates the OpenEMR records the row matches
     */
    public static function ambiguous(SourceRow $row, string $sourceId, array $candidates): self
    {
        return new self(
            $row,
            $sourceId,
            RowAction::Ambiguous,
            messages: ['Matches ' . count($candidates) . ' existing records: ' . implode(', ', $candidates)],
        );
    }

    /**
     * @param non-empty-list<string> $messages
     */
    public static function invalid(SourceRow $row, string $sourceId, array $messages): self
    {
        return new self($row, $sourceId, RowAction::Invalid, messages: $messages);
    }
}
