<?php

/**
 * One patient page in a layout: its id, its patient menu label and place, and the cards in
 * each of its regions.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Layout;

final readonly class LayoutPage
{
    /** The Dashboard's page id. Every layout has it, and a chart opens on it. */
    public const DASHBOARD = 'dashboard';

    /**
     * @param string $label the patient menu label, untranslated
     * @param ?string $menuAfter the patient menu item this page's item follows; null for the
     *                           Dashboard, which keeps its own place
     * @param array<value-of<LayoutRegion>, list<LayoutEntry>> $regions
     */
    public function __construct(
        public string $id,
        public string $label,
        public ?string $menuAfter,
        private array $regions,
    ) {
    }

    public function isDashboard(): bool
    {
        return $this->id === self::DASHBOARD;
    }

    /**
     * @return list<LayoutEntry>
     */
    public function entries(LayoutRegion $region): array
    {
        return $this->regions[$region->value] ?? [];
    }
}
