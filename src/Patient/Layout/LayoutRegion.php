<?php

/**
 * The places on a patient page that a layout fills with cards.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Layout;

/**
 * Backed because the values are the keys of a layout file's page object.
 */
enum LayoutRegion: string
{
    /** A full-width row above the two columns. */
    case Top = 'top';

    /** The wide column. */
    case Main = 'main';

    /** The narrow column. */
    case Side = 'side';

    /** A full-width row below the two columns. */
    case Bottom = 'bottom';
}
