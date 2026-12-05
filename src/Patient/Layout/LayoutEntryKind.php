<?php

/**
 * What a layout entry places.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Layout;

enum LayoutEntryKind
{
    /** A card from the patient card registry. */
    case Card;

    /** The cards modules add through SectionEvent to one section. */
    case Section;

    /** The Dashboard's cards that are not in the registry yet. */
    case Fixed;
}
