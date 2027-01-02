<?php

/**
 * PHQ-9 report.php
 * display a form's values in the encounter summary page
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ruth Moulton <moulton ruth@muswell.me.uk>
 * @copyright Copyright (c) 2021 ruth moulton <ruth@muswell.me.uk>
 *
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\BC\Utilities;
use OpenEMR\Forms\Phq9\Phq9ReportSummary;

function phq9_report($pid, $encounter, $cols, $id): void
{
    $count = 0;
    $value = 0;

    $str_values = [0 => xl('Not at all') . ' (0)',1 => xl('Several days') . ' (1)',2 => xl('More than half of days') . ' (2)',3 => xl('Nearly every day') . ' (3)'];

    $str_difficulty_values = [0 => xl('Not at all') . ' (0)',1 => xl('Somewhat difficult') . ' (1)', 2 => xl('Very difficult') . ' (2)', 3 => xl('Extremely difficult') . ' (3)', 'undef' => xl('not answered')];

    $str_issues = ["interest_score" => xl('Loss of Interest'),"hopeless_score" => xl('Feeling Hopeless'),"sleep_score" => xl('Sleep Disturbance'),"fatigue_score" => xl('Fatigue'),"appetite_score" => xl('Change in Appetite'),"failure_score" => xl('Feel like a Failure'),"focus_score" => xl('Poor Focus'),"psychomotor_score" => xl('Psychomotor Retardation'),"suicide_score" => xl('Suicidal Thoughts'),"difficulty" => xl('Difficulty working etc.'),"total" => xl('Total PHQ-9 score')];

    $data = formFetch("form_phq9", $id);

    if (is_array($data)) {
        print "<table><tr>";
        foreach ($data as $key => $value) {
// include scores_array and total for backward compatibility
            if (in_array($key, ["id", "pid", "user", "groupname", "authorized", "activity", "date"], true) || Utilities::isDateEmpty($value) || $key == "scores_array" || $key == "total") {
                continue;
            }
            if ($key == "difficulty") {
                print "<td><span class=bold>" . text($str_issues[$key]) . ": </span><span class=text>" . text($str_difficulty_values[$value]) . "</span></td>";
            } else {
                print "<td><span class=bold>" . text($str_issues[$key]) . ": </span><span class=text>" . text($str_values[$value]) . "</span></td>";
            }
            $count++;
            if ($count == $cols) {
                $count = 0;
                print "</tr><tr>\n";
            }
        }
        // print the total
        $summary = Phq9ReportSummary::fromRow($data);
        $exp = $summary->severity->label();

        $item_nine_note = "";
        if ($summary->showsItemNineNote()) {
            $item_nine_note = "<td><span class=bold>" . text(xl('Item 9')) . ": </span><span class=text>" . text(xl('Suicidal Thoughts item is positive')) . "</span></td>";
        }
        print "<td><span class=bold>" . text($str_issues["total"]) . ": </span><span class=text>" . text((string) $summary->total) . " - " . text($exp) . "</span></td>" . $item_nine_note;
    }
    print "</tr></table>";
}
