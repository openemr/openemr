<?php

/**
 * Creates CQM report objects by class name.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// Copyright (C) 2011 Ken Chapple <ken@mi-squared.com>
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//
class CqmReportFactory extends RsReportFactoryAbstract
{
    public function __construct()
    {
        foreach (glob(__DIR__ . "/library/*.php") as $filename) {
            require_once($filename);
        }

        foreach (glob(__DIR__ . "/reports/*.php") as $filename) {
            require_once($filename);
        }
    }

    public function createReport($className, $rowRule, $patientData, $dateTarget, $options): object
    {
        if (class_exists($className)) {
            $reportObject = new $className($rowRule, $patientData, $dateTarget, $options);
        } else {
            $reportObject = new NQF_Unimplemented();
        }

        return $reportObject;
    }
}
