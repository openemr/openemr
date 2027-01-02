<?php

/**
 * The condition of an audit chain epoch when the next one was opened.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

enum AuditChainState: string
{
    case Verified = 'verified';
    case KeyMissing = 'key-missing';
    case AnchorMissing = 'anchor-missing';
    case AnchorInvalid = 'anchor-invalid';
    case TailMissing = 'tail-missing';
    case ChainDamaged = 'chain-damaged';
}
