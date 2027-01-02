<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    duhlman
 * @copyright Copyright (c) duhlman
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Rx;

class Person
{
    public $last_name;
    public $first_name;
    public $user_name;

    /**
     * Constructor sets all Prescription attributes to their default value
     */
    public function __construct(public $id = "")
    {
    }

    public function populate()
    {
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Person::class, 'Person');
