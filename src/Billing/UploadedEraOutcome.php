<?php

/**
 * What came of keeping an uploaded ERA.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final readonly class UploadedEraOutcome
{
    /**
     * @param bool $stored whether the ERA is in documents/era, ready to post
     * @param string $message what to tell the user, or '' for nothing
     */
    public function __construct(
        public bool $stored,
        public string $message,
    ) {
    }
}
