<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once('AbstractAmcReport.php');

class AmcUnimplemented extends AbstractAmcReport implements RsUnimplementedIF, IAmcItemizedReport
{
    public function __construct()
    {
        parent::__construct([], [], null, []);
    }

    public function getObjectToCount(): null
    {
        return null;
    }

    public function createDenominator(): null
    {
        return null;
    }

    public function createNumerator(): null
    {
        return null;
    }

    /**
     * Returns our action data that we wish to store in the database
     *
     * @return AmcItemizedActionData
     */
    public function getItemizedDataForLastTest(): AmcItemizedActionData
    {
        return new AmcItemizedActionData();
    }

    /**
     * Returns the hydrated (language translated) data record that was generated
     */
    public function hydrateItemizedDataFromRecord($actionData): AmcItemizedActionData
    {
        return new AmcItemizedActionData();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(AmcUnimplemented::class, 'AMC_Unimplemented');
