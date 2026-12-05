<?php

/**
 * A page layout: which patient pages a chart has and which cards each one holds, in what
 * order. A site chooses one in Globals (Appearance > Patient Page Layout).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Layout;

final readonly class PageLayout
{
    /**
     * @param string $id the file name without .json
     * @param string $label the name Globals shows, untranslated
     * @param LayoutPage $dashboard the Dashboard page
     * @param list<LayoutPage> $otherPages the layout's other pages, in file order
     */
    public function __construct(
        public string $id,
        public string $label,
        public LayoutPage $dashboard,
        public array $otherPages = [],
    ) {
    }

    /**
     * The page with this id, or null when the layout has none.
     */
    public function page(string $id): ?LayoutPage
    {
        if ($id === LayoutPage::DASHBOARD) {
            return $this->dashboard;
        }
        foreach ($this->otherPages as $page) {
            if ($page->id === $id) {
                return $page;
            }
        }

        return null;
    }
}
