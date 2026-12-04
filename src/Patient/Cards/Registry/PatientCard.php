<?php

/**
 * A card a page layout can place: it decides for itself whether it shows (ACL, globals,
 * hidden cards, data), gathers its data, and names the template that draws it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards\Registry;

interface PatientCard
{
    /**
     * The card's id in layout files. Stable: layouts name cards by it.
     */
    public function id(): string;

    /**
     * The card for the context's patient, or null when it doesn't show.
     */
    public function view(PatientCardContext $context): ?CardView;
}
