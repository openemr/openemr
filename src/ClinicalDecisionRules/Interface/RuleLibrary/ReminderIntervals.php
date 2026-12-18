<?php

// Copyright (C) 2010-2011 Aron Racho <aron@mi-squred.com>
//
// This program is free software; you can redistribute it and/or
// modify it under the terms of the GNU General Public License
// as published by the Free Software Foundation; either version 2
// of the License, or (at your option) any later version.
//
// @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\ReminderIntervalDetail;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\ReminderIntervalRange;
use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\ReminderIntervalType;

/**
 * This object maintains a collection of OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\ReminderIntervalDetail for a given rule.
 * Reminder details are derived from the rule_reminder table.
 *
 * @author aron
 */
class ReminderIntervals
{
    public $detailMap;

    public function __construct()
    {
        $this->detailMap = [];
    }

    /**
     * Adds a OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\ReminderIntervalDetail to the collection, which is a map
     *
     * @param ReminderIntervalDetail $detail
     */
    public function addDetail($detail)
    {
        $details = $this->detailMap[$detail->intervalType->code] ?? null;
        $details ??= [];

        array_push($details, $detail);
        $this->detailMap[$detail->intervalType->code] = $details;
    }

    public function getTypes(): array
    {
        $types = [];
        foreach (array_keys($this->detailMap) as $code) {
            array_push($types, ReminderIntervalType::from($code));
        }

        return $types;
    }

    /**
     *
     * @param ReminderIntervalType $type
     * @param ReminderIntervalRange $range
     * @return array
     */
    public function getDetailFor($type, $range = null)
    {
        $details = $this->detailMap[$type->code] ?? null;
        if (is_null($range)) {
            return $details;
        }
        if (is_array($details)) {
            foreach ($details as $detail) {
                if ($detail->intervalRange == $range) {
                    return $detail;
                }
            }
        }

        return null;
    }

    public function displayDetails($type): string
    {
        $details = $this->getDetailFor($type);
        $display = "";
        foreach ($details as $detail) {
            if ($display != "") {
                $display .= ", ";
            }

            $display .= $detail->display();
        }

        return $display;
    }
}
