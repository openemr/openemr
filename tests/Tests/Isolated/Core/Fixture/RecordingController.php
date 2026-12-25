<?php

/**
 * Controller fixture that records the arguments an action received.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Core\Fixture;

final class RecordingController
{
    /**
     * @return array{mixed, mixed, mixed}
     */
    public function record(mixed $patient_id, mixed $document_id, mixed $as_file = true): array
    {
        return [$patient_id, $document_id, $as_file];
    }

    /**
     * @return array{string, array<int|string, mixed>}
     */
    public function recordWithExtra(string $arg, mixed ...$extra): array
    {
        return [$arg, $extra];
    }
}
