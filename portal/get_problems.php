<?php

/**
 * @package OpenEMR
 * @author  Cassian LUP <cassi.lup@gmail.com>
 * @author  Jerry Padgett <sjpadgett@gmail.com>
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2016-2024 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2011 Cassian LUP <cassi.lup@gmail.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("verify_session.php");

$sql = "SELECT * FROM lists WHERE pid = ? AND type = 'medical_problem' ORDER BY begdate";

$res = sqlStatement($sql, [$pid]);

if (sqlNumRows($res) > 0) { ?>
<table class="table table-sm table-striped">
    <tr class="header">
        <th><?php echo xlt('Title'); ?></th>
        <th><?php echo xlt('Reported Date'); ?></th>
        <th><?php echo xlt('Start Date'); ?></th>
        <th><?php echo xlt('End Date'); ?></th>
    </tr>
    <?php
    $even = false;
    while ($row = sqlFetchArray($res)) {
        echo "<tr class='" . text($class ?? '') . "'>";
        echo "<td>" . text($row['title']) . "</td>";
        echo "<td>" . text($row['date']) . "</td>";
        echo "<td>" . text($row['begdate']) . "</td>";
        echo "<td>" . text($row['enddate']) . "</td>";
        echo "</tr>";
    }

    echo "</table>";
} else {
    echo xlt("No Results");
}
?>
