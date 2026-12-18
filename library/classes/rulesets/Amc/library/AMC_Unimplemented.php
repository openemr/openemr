<?php

// Copyright (C) 2011 Ken Chapple <ken@mi-squared.com>
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//
// @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
//
require_once('AbstractAmcReport.php');

class AMC_Unimplemented extends AbstractAmcReport implements RsUnimplementedIF, IAmcItemizedReport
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
     *
     * @return array
     */
    public function hydrateItemizedDataFromRecord($actionData): AmcItemizedActionData
    {
        return new AmcItemizedActionData();
    }
}
