<?php

/**
 * Patient Portal Amendments
 *
 * @package   OpenEMR
 * @author    Hema Bandaru <hemab@drcloudemr.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2014 Ensoftek
 * @copyright Copyright (c) 2016-2017 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("verify_session.php");

$query = "SELECT a.*,lo.title AS AmendmentBy,lo1.title AS AmendmentStatus FROM amendments a
	INNER JOIN list_options lo ON a.amendment_by = lo.option_id AND lo.list_id='amendment_from'
	LEFT JOIN list_options lo1 ON a.amendment_status = lo1.option_id AND lo1.list_id='amendment_status'
	WHERE a.pid = ? ORDER BY amendment_date DESC";
$res = sqlStatement($query, [$pid]);
if (sqlNumRows($res) > 0) { ?>
    <table class="table table-striped">
        <tr class="header">
            <th><?php echo xlt('Date'); ?></th>
            <th><?php echo xlt('Requested By'); ?></th>
            <th><?php echo xlt('Description'); ?></th>
            <th><?php echo xlt('Status'); ?></th>
        </tr>
    <?php
        $even = false;
    while ($row = sqlFetchArray($res)) {
        echo "<tr class='" . $class . "'>";
        echo "<td>" . text($row['amendment_date']) . "</td>";
        echo "<td>" . text($row['AmendmentBy']) . "</td>";
        echo "<td>" . text($row['amendment_desc']) . "</td>";
        echo "<td>" . text($row['AmendmentStatus']) . "</td>";
        echo "</tr>";
    }

        echo "</table>";
} else {
    echo xlt("No Results");
}
?>
