<?php

/**
 * The patients a live patient search found, and whether there were more than it lists.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Lookup;

final readonly class PatientLookupResult
{
    /**
     * @param list<PatientMatch> $patients   active, living patients first, each part by name
     * @param bool               $more       more patients matched than are listed
     * @param bool               $incomplete the term was not searched, being shorter than the
     *                                       site's minimum or an SSN search of fewer than four
     *                                       digits: more must be typed, which is not
     *                                       the same as no patient matching
     */
    public function __construct(
        public array $patients = [],
        public bool $more = false,
        public bool $incomplete = false,
    ) {
    }
}
