<?php

/**
 * The four statement envelope choices stored in globals.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

enum StatementEnvelopeProfile: string
{
    case Default = 'default';
    case Hash9 = 'hash9';
    case Hash10 = 'hash10';
    case Custom = 'custom';
}
