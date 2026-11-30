<?php

/**
 * The options a patient card page passes to PatientCardPage.init (library/js/patientCardPage.js).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Controllers\Interface\PatientFile\Summary;

final class PatientCardPageConfig
{
    /**
     * @param list<array{url: string, target: string, embedded: bool, restoreSession: bool}> $fragments
     *        cards whose contents load after the page: the script to fetch and the element to fill
     * @return array{csrfToken: string, fragments: list<array{url: string, target: string, embedded: bool, restoreSession: bool}>, labels: array<string, string>}
     */
    public static function build(string $csrfToken, array $fragments): array
    {
        return [
            'csrfToken' => $csrfToken,
            'fragments' => $fragments,
            'labels' => [
                'close' => xl('Close'),
                'patientImages' => xl('Patient Images'),
            ],
        ];
    }
}
