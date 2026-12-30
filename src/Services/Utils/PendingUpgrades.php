<?php

/**
 * Which upgrade steps the database still needs, by comparing the version
 * targets in version.php with the database's version row.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Utils;

use OpenEMR\Services\SoftwareVersion;

final readonly class PendingUpgrades
{
    public function __construct(
        public bool $database,
        public bool $acl,
        public bool $patch,
    ) {
    }

    /**
     * A patch or access-control level the database already has, or has
     * passed, leaves nothing to apply.
     *
     * @param array{v_database: int, v_acl: int, v_realpatch: int, ...} $installed the row from VersionService::fetch()
     */
    public static function compare(SoftwareVersion $software, array $installed): self
    {
        return new self(
            database: $software->database !== $installed['v_database'],
            acl: $software->acl > $installed['v_acl'],
            patch: $software->realpatch > $installed['v_realpatch'],
        );
    }

    public function any(): bool
    {
        return $this->database || $this->acl || $this->patch;
    }
}
