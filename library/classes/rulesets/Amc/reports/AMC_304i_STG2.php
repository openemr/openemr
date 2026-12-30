<?php

/**
 * AMC 304i STAGE2
 *
 * @package OpenEMR
 * @author  Ensoftek
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2015 Ensoftek, Inc
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


class Amc304iSTG2 extends AbstractAmcReport
{
    public function getTitle(): string
    {
        return "AMC_304i_STG2";
    }

    public function getObjectToCount(): string
    {
        // @see AbstractAmcReport for how transitions-out is retrieved and calculated
        return "transitions-out";
    }

    /**
     * 2015 Rule:  DENOMINATOR Number of transitions of care and referrals during the performance period for which the MIPS eligible
     * clinician was the transferring or referring clinician.
     */
    public function createDenominator(): AmcFilterIF
    {
        return new Amc304iStg2Denominator();
    }

    /**
     * 2015 Rule: NUMERATOR: The number of transitions of care and referrals in the denominator where a
     * summary of care record was created using CEHRT and exchanged electronically.
     */
    public function createNumerator(): AmcFilterIF
    {
        return new Amc304iStg2Numerator();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Amc304iSTG2::class, 'AMC_304i_STG2');
