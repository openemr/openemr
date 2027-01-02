<?php

/**
 * Why a new epoch of the audit chain was opened.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

enum AuditChainEpochKind: string
{
    case Restart = 'restart';
    case Rotation = 'rotation';

    public function event(): string
    {
        return match ($this) {
            self::Restart => 'audit-chain-restart',
            self::Rotation => 'audit-chain-rotate',
        };
    }
}
