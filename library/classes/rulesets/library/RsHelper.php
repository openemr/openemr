<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class RsHelper
{
    public static function formatClinicalRules(array $results): array
    {
        $formattedResults = [];
        foreach ($results as $result) {
            if ($result instanceof RsResultIF) {
                $formattedResults [] = $result->format();
            } else {
                throw new Exception("Result must be an instance of RsResultIF");
            }
        }

        return $formattedResults;
    }
}
