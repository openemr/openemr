<?php

/**
 * The end-of-run summary the HL7 results poller writes to its plaintext batch log.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Procedure;

final class ResultsPollLog
{
    /**
     * The poller's results without its patient-match requests and selections, which are only counted.
     *
     * Their keys are patient demographics (names, birth dates, SSNs, addresses), and the batch log
     * is written unencrypted, so they must not appear in it.
     *
     * @param array<mixed> $info the array poll_hl7_results() fills in
     */
    public static function summarize(array $info): string
    {
        $requests = self::countOf($info['match'] ?? null);
        $selections = self::countOf($info['select'] ?? null);
        unset($info['match'], $info['select']);
        return print_r($info, true)
            . 'Patient match requests: ' . $requests . PHP_EOL
            . 'Patient match selections: ' . $selections . PHP_EOL;
    }

    private static function countOf(mixed $value): int
    {
        return is_array($value) ? count($value) : 0;
    }
}
