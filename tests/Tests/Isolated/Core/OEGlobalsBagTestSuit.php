<?php

/**
 * Backed enum fixture for the getEnum() cases above.
 *
 * @package   OpenEMR
 *
 * @link      https://www.open-emr.org
 *
 * @author    Igor Mukhin <igor.mukhin@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025-2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Core;

/**
 * Backed enum fixture for the getEnum() cases above.
 */
enum OEGlobalsBagTestSuit: string
{
    case Hearts = 'hearts';
    case Spades = 'spades';
}
