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
use OpenEMR\Forms\Phq9\Phq9Severity;

function phq9_report($pid, $encounter, $cols, $id): void
{
    $count = 0;
    $phq9_total = 0;
    $suicide_score = 0;
    $value = 0;

    $str_values = [0 => xl('Not at all') . ' (0)',1 => xl('Several days') . ' (1)',2 => xl('More than half of days') . ' (2)',3 => xl('Nearly every day') . ' (3)'];

    $str_difficulty_values = [0 => xl('Not at all') . ' (0)',1 => xl('Somewhat difficult') . ' (1)', 2 => xl('Very difficult') . ' (2)', 3 => xl('Extremely difficult') . ' (3)', 'undef' => xl('not answered')];

    $str_issues = ["interest_score" => xl('Loss of Interest'),"hopeless_score" => xl('Feeling Hopeless'),"sleep_score" => xl('Sleep Disturbance'),"fatigue_score" => xl('Fatigue'),"appetite_score" => xl('Change in Appetite'),"failure_score" => xl('Feel like a Falure'),"focus_score" => xl('Poor Focus'),"psychomotor_score" => xl('Psychomotor Retardation'),"suicide_score" => xl('Suicidal Thoughts'),"difficulty" => xl('Difficulty working etc.'),"total" => xl('Total PHQ-9 score')];

    $data = formFetch("form_phq9", $id);

    if ($data) {
        print "<table><tr>";
        foreach ($data as $key => $value) {
// include scores_array and total for backward compatibility
            if (in_array($key, ["id", "pid", "user", "groupname", "authorized", "activity", "date"]) || Utilities::isDateEmpty($value) || $key == "scores_array" || $key == "total") {
                continue;
            }
            if ($key == "difficulty") {
                print "<td><span class=bold>" . text($str_issues[$key]) . ": </span><span class=text>" . text($str_difficulty_values[$value]) . "</span></td>";
            } else {
                print "<td><span class=bold>" . text($str_issues[$key]) . ": </span><span class=text>" . text($str_values[$value]) . "</span></td>";
                if (is_numeric($value)) {
                    $phq9_total += $value;
                    if ($key == "suicide_score") {
                        $suicide_score = (int) $value;
                    }
                }
            }
            $count++;
            if ($count == $cols) {
                $count = 0;
                print "</tr><tr>\n";
            }
        }
        // print the total
        $severity = Phq9Severity::fromTotal((int) $phq9_total);
        $exp = match ($severity) {
            Phq9Severity::None => xl('No depressive disorder'),
            Phq9Severity::Minimal => xl('Minimal depressive disorder'),
            Phq9Severity::Mild => xl('Mild Depression'),
            Phq9Severity::Moderate => xl('Moderate Depression'),
            Phq9Severity::ModeratelySevere => xl('Moderately Severe Depression'),
            Phq9Severity::Severe => xl('Severe Depression'),
        };

        $item_nine_note = "";
        if ($severity->showsItemNineNote($suicide_score)) {
            $item_nine_note = "<td><span class=bold>" . text(xl('Item 9')) . ": </span><span class=text>" . text(xl('Suicidal Thoughts item is positive')) . "</span></td>";
        }
        print "<td><span class=bold>" . text($str_issues["total"]) . ": </span><span class=text>" . text($phq9_total) . " - " . text($exp) . "</span></td>" . $item_nine_note;
    }

    print "</tr></table>";
}
