<?php

/**
 * Prints a plan: how the columns map, what will happen to the rows, and every
 * row that needs attention.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\EhiExporter\Import\Command;

use OpenEMR\Modules\EhiExporter\Import\Pipeline\RowAction;
use OpenEMR\Modules\EhiExporter\Import\Pipeline\TablePlan;
use Symfony\Component\Console\Style\SymfonyStyle;

final readonly class PlanRenderer
{
    public function __construct(private SymfonyStyle $io)
    {
    }

    /**
     * @param list<TablePlan> $plans
     * @param list<string> $unsupportedTables tables in the directory this version does not import
     */
    public function render(array $plans, array $unsupportedTables): void
    {
        foreach ($plans as $plan) {
            $this->renderTable($plan);
        }
        if ($unsupportedTables !== []) {
            $this->io->note('Not imported yet: ' . implode(', ', $unsupportedTables));
        }
    }

    private function renderTable(TablePlan $plan): void
    {
        $this->io->section($plan->table() . '.csv');

        $columns = [];
        foreach ($plan->writtenColumns() as $column) {
            $columns[] = [$column, 'written', ''];
        }
        foreach ($plan->ignoredColumns() as $column => $reason) {
            $columns[] = [$column, 'ignored', $reason];
        }
        foreach ($plan->unknownColumns() as $column) {
            $columns[] = [$column, 'unknown', 'this importer does not read it'];
        }
        $this->io->table(['Column', 'Use', 'Note'], $columns);

        $counts = [];
        foreach (RowAction::cases() as $action) {
            $counts[] = [$action->label(), (string) $plan->count($action)];
        }
        $counts[] = ['total rows', (string) count($plan->rows)];
        $this->io->table(['Action', 'Rows'], $counts);

        $problems = [];
        foreach ($plan->blockingRows() as $row) {
            $problems[] = [(string) $row->row->line, $row->sourceId, $row->action->label(), implode('; ', $row->messages)];
        }
        if ($problems !== []) {
            $this->io->table(['Line', 'Source id', 'Action', 'Problem'], $problems);
        }
    }
}
