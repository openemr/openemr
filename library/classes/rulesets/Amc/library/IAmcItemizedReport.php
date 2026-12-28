<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

interface IAmcItemizedReport
{
    /**
     * Returns our action data that we wish to store in the database
     *
     * @return AmcItemizedActionData
     */
    public function getItemizedDataForLastTest(): AmcItemizedActionData;

    /**
     * Returns the hydrated (language translated) data record that came from the itemized data record
     *
     * @return AmcItemizedActionData
     */
    public function hydrateItemizedDataFromRecord($actionData): AmcItemizedActionData;
}
