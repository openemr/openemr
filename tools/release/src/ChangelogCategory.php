<?php

/**
 * Release-notes section a merged PR is listed under. Cases are declared in
 * render order, after the advisory-driven Security Fixes block.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc.
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Release;

enum ChangelogCategory
{
    /** A PR whose title carries the `!` marker, whatever its type. */
    case Breaking;
    case Fixed;
    case Added;
    case Changed;
    case Dependencies;

    /**
     * Category for a non-breaking PR with this lowercase Conventional
     * Commits type.
     */
    public static function fromCommitType(string $type): self
    {
        return match ($type) {
            'feat' => self::Added,
            'fix' => self::Fixed,
            'deps' => self::Dependencies,
            default => self::Changed,
        };
    }

    public function heading(): string
    {
        return match ($this) {
            self::Breaking => 'Breaking Changes',
            self::Fixed => 'Fixed',
            self::Added => 'Added',
            self::Changed => 'Changed',
            self::Dependencies => 'Dependencies',
        };
    }
}
