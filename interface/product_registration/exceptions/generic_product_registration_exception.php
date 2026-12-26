<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Matthew Vita <matthewvita48@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

class GenericProductRegistrationException extends Exception
{
    public function errorMessage(): string
    {
        return $this->getMessage();
    }
}
