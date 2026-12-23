<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Wot;

enum TrustLevel: string
{
    case AnchorSigned = 'anchor_signed';
    case OneHop = 'one_hop';
    case TwoHops = 'two_hops';
    case Unknown = 'unknown';
    case BreakGlass = 'break_glass';
    case Revoked = 'revoked';
    case RbacDenied = 'rbac_denied';
}
