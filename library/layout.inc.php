<?php

/**
 * Sql functions/classes for OpenEMR.
 *
 * Things related to layout based forms in general.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2017-2021 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2022 Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2022 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// array of the data_types of the fields
// TODO: Move these all to a statically typed class with constants that can be referenced throughout the codebase!
$datatypes = [
    "1"  => xl("List box"),
    "2"  => xl("Textbox"),
    "3"  => xl("Textarea"),
    "4"  => xl("Text-date"),
    "10" => xl("Providers"),
    "11" => xl("Providers NPI"),
    "12" => xl("Pharmacies"),
    "14" => xl("Organizations"),
    "15" => xl("Billing codes"),
    "16" => xl("Insurances"),
    "18" => xl("Visit Categories"),
    "21" => xl("Checkbox(es)"),
    "22" => xl("Textbox list"),
    "23" => xl("Exam results"),
    "24" => xl("Patient allergies"),
    "25" => xl("Checkboxes w/text"),
    "26" => xl("List box w/add"),
    "27" => xl("Radio buttons"),
    "28" => xl("Lifestyle status"),
    "31" => xl("Static Text"),
    "32" => xl("Smoking Status"),
    "33" => xl("Race/Ethnicity"),
    "34" => xl("NationNotes"),
    "35" => xl("Facilities"),
    "36" => xl("Multiple Select List"),
    "37" => xl("Lab Results"),
    "40" => xl("Image canvas"),
    "41" => xl("Patient Signature"),
    "42" => xl("User Signature"),
    "43" => xl("List box w/search"),
    "44" => xl("Multi-Select Facilities"),
    "45" => xl("Multi-Select Provider"),
    "46" => xl("List box w/comment"),
    "51" => xl("Patient"),
    "52" => xl("Previous Names"),
    "53" => xl("Patient Encounters List"),
    "54" => xl("Address List"),
    "55" => xl("Telecom List"),
    "56" => xl("Related Person List")
];

// These are the data types that can reference a list.
$typesUsingList = [1, 21, 22, 23, 25, 26, 27, 32, 33, 34, 36, 37, 43, 46];

$sources = [
    'F' => xl('Form'),
    'D' => xl('Patient'),
    'H' => xl('History'),
    'E' => xl('Visit'),
    'V' => xl('VisForm'),
];

$UOR = [
    0 => xl('Unused'),
    1 => xl('Optional'),
    2 => xl('Required'),
];
