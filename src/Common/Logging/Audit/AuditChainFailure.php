<?php

/**
 * What the audit chain check found.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Logging\Audit;

enum AuditChainFailure: string
{
    case Break = 'break';
    case Content = 'content';
    case Missing = 'missing';
    case Anchor = 'anchor';
    case Upgrade = 'upgrade';
    case Key = 'key';
    case Omitted = 'omitted';
    case Read = 'read';
    case Truncated = 'truncated';
    case Checksum = 'checksum';
    case Deferred = 'deferred';
    case Epoch = 'epoch';
    case Restart = 'restart';
    case EarlierRestart = 'earlier-restart';
    case Rotation = 'rotation';
    case Unverified = 'unverified';
    case RetiredKey = 'retired-key';

    /**
     * Whether this finding means the log may have been tampered with.
     */
    public function isTampering(): bool
    {
        return match ($this) {
            self::Break, self::Content, self::Missing, self::Anchor, self::Omitted, self::Epoch, self::Restart => true,
            self::Key, self::Upgrade, self::Read, self::Truncated, self::Checksum, self::Deferred,
            self::EarlierRestart, self::Rotation, self::Unverified, self::RetiredKey => false,
        };
    }

    /**
     * A notice is shown beside the result and does not replace it.
     */
    public function isNotice(): bool
    {
        return $this === self::EarlierRestart || $this === self::Rotation;
    }
}
