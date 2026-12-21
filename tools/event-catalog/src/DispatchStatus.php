<?php

/**
 * Where an event name is dispatched, as the catalog counts it
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\EventCatalog;

enum DispatchStatus
{
    /** At least one dispatch site outside interface/modules/. */
    case Core;
    /** Dispatched only from an in-tree module. */
    case ModuleOnly;
    /** Not dispatched in PHP, but the notes file says how it fires (from Twig, say). */
    case Noted;
    /** Nothing in the tree dispatches it. */
    case Nowhere;
}
