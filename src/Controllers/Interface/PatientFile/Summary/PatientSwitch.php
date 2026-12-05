<?php

/**
 * What the app's patient bar needs when a patient page switched the session to a patient
 * (a link with set_pid): the patient, their encounters, and the encounter the link opened.
 * Passed to PatientCardPage.showSwitchedPatient (library/js/patientCardPage.js), which hands
 * it to left_nav the way the Dashboard's setMyPatient() does.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Controllers\Interface\PatientFile\Summary;

final readonly class PatientSwitch
{
    /**
     * @param string $dobLabel the patient bar's date-of-birth text, e.g. " DOB: 01/02/1960 Age: 66"
     * @param list<array{id: int, date: string, category: string}> $encounters the patient's
     *        encounters, newest first, with display dates and translated visit categories
     * @param ?array{id: int, date: string} $encounter the encounter the link opened, if any
     */
    public function __construct(
        public int $pid,
        public string $name,
        public string $pubpid,
        public string $dobLabel,
        public bool $hasPicture,
        public array $encounters,
        public ?array $encounter,
    ) {
    }
}
