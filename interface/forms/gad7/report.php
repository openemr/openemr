<?php

/**
 * gad-7 report.php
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
use OpenEMR\Common\Forms\Gad7Labels;

require_once("gad7.inc.php");

function gad7_report($pid, $encounter, $cols, $id): void
{
    $str_difficulty_values = [0 => xl('Not at all') . ' (0)',1 => xl('Somewhat difficult') . ' (1)', 2 => xl('Very difficult') . ' (2)', 3 => xl('Extremely difficult') . ' (3)', 'undef' => xl('not answered')];

    $labels = new Gad7Labels();

    $count = 0;
    $value = 0;
    $gad7_total = 0; /* initialise back to zero */

    $str_issues = ["nervous_score" => xl('Feeling nervous'),"control_worry_score" => xl('Not controlling worry'),"worry_score" => xl('Worrying'),"relax_score" => xl('Trouble relaxing'),"restless_score" => xl('Being restless'),"irritable_score" => xl('Being irritable'),"fear_score" => xl('Feeling afraid'), "difficulty" => xl('Difficulty working etc.'),"total" => xl('Total GAD-7 score')];

    $str_score_analysis = [0 => xl('No anxiety disorder'), 5 => xl('Mild anxiety disorder'), 15 => xl('Severe anxiety disorder')];

    $data = formFetch("form_gad7", $id);

    if ($data) {
        print "<table><tr>";
        foreach ($data as $key => $value) {
            // include scores_array and total for backward compatibility
            if (in_array($key, ["id", "pid", "user", "groupname", "authorized", "activity", "date"]) || Utilities::isDateEmpty($value) || $key == "scores_array" || $key == "total") {
                continue;
            }
            if ($key == "difficulty") {
                print "<td><span class=bold>" . text($str_issues[$key]) . ": </span><span class=text>" . text((is_int($value) || is_string($value)) ? ($str_difficulty_values[$value] ?? '') : '') . "</span></td>";
            } else {
                print "<td><span class=bold>" . text($str_issues[$key]) . ": </span><span class=text>" . text((is_int($value) || is_string($value)) ? ($labels->values[$value] ?? '') : '') . "</span></td>";
                // only count supported integer scores (0-3); anything else (1e30, 2.5, -5) is ignored
                if ((is_int($value) || is_string($value)) && isset($labels->values[$value])) {
                    $gad7_total += (int)$value;
                }
            }
            $count++;
            if ($count == $cols) {
                $count = 0;
                print "</tr><tr>\n";
            }
        }
        // print the total
        $exp = match (intdiv($gad7_total, 5)) {
            0 => $str_score_analysis[0],
            1, 2 => $str_score_analysis[5],
            default => $str_score_analysis[15],
        };

          print "<td><span class=bold>" . text($str_issues["total"]) . ": </span><span class=text>" . text((string) $gad7_total) . " - " . text($exp) . "</span></td>";
    }


    print "</tr></table>";
}
