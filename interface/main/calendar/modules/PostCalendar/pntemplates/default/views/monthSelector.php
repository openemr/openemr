<?php

/**
 * Month picker of the calendar views
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Kevin Yeh <kevin.y@integralemr.com>
 * @copyright Copyright (c) 2011 IntegralEMR LLC <kevin.y@integralemr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

$DOMClass = "DOMDocument";
if (!class_exists($DOMClass)) {
    error_log("Creation of month drop down failed:" . PHP_EOL . "Do you have php-xml installed?");
    return;
}

$DOM = new $DOMClass();

$divMonths = $DOM->createElement("div");
$divMonths->setAttribute("id", "monthPicker");
$divMonths->setAttribute("style", "display: none; position: absolute; top: 15px;");
$DOM->appendChild($divMonths);
$tblMonths = $DOM->createElement("table");
$divMonths->appendChild($tblMonths);
$tbodyMonths = $DOM->createElement("tbody");
$tblMonths->appendChild($tbodyMonths);
$pMonth = date("m");
$pYear = date("Y");

$tdClasses = "tdDatePicker tdMonthName-small";
for ($idx = 0; $idx < 13; $idx++) {
    $pDay = $cDay ?? (int) date('d');

    if ($pMonth > 12) {
        $pMonth -= 12;
        $pYear += 1;
    }

    while (! checkdate($pMonth, $pDay, $pYear)) {
        $pDay -= 1;
    }

    $pDate = sprintf("%d%02d%02d", $pYear, $pMonth, $pDay);
    $trMonth = $DOM->createElement("tr");
    $tdMonth = $DOM->createElement("td", xl(date("F", strtotime($pDate))) . " " . $pYear);
    $tdMonth->setAttribute("id", $pDate);
    $tdMonth->setAttribute("class", $tdClasses);
    $trMonth->appendChild($tdMonth);
    $tbodyMonths->appendChild($trMonth);
    $pMonth += 1;
}

echo $DOM->saveXML($divMonths);
