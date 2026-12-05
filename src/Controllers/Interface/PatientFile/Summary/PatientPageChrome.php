<?php

/**
 * The parts of a patient page that the legacy helpers draw: the OemrUI container class, the
 * patient menu (with the heading controls at its end) and what OemrUI adds below the
 * container. Also what PageRenderEvent listeners add around the cards, and, when the request
 * switched patients, what the app's patient bar needs to show the new one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Controllers\Interface\PatientFile\Summary;

final readonly class PatientPageChrome
{
    public function __construct(
        public string $containerClass,
        public string $patientMenu,
        public string $belowContainer,
        public string $beforeCards = '',
        public string $afterCards = '',
        public ?PatientSwitch $patientSwitch = null,
    ) {
    }
}
