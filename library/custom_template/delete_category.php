<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eldho Chacko <eldho@zhservices.com>
 * @author    Jacob T Paul <jacob@zhservices.com>
 * @copyright Copyright (c) 2011 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../interface/globals.php");

use OpenEMR\Common\Http\QueryString;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;

$res = sqlStatement("SELECT * FROM customlists as cl left outer join users as u on cl_creator=u.id WHERE cl_list_type=3 AND cl_deleted=0");
?>
<html>
    <head>
        <title><!-- Insert your title here --></title>
        <?php Header::setupHeader('opener'); ?>
        <script src="<?php echo attr(OEGlobalsBag::getInstance()->getWebRoot() . '/library/js/ajax_functions_writer.js?' . QueryString::build(['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')])); ?>"></script>

        <script>
        function delete_full_category(id){
                top.restoreSession();
                $.ajax({
                type: "POST",
                url: "ajax_code.php",
                dataType: "html",
                data: {
                     templateid: id,
                     source: "delete_full_category"
                },
                success: function(thedata){
                            alert(<?php echo xlj('Deleted Successfully.'); ?>);
                            document.location.reload();
                            },
                error:function(){
                }
               });
               return;
        }
        function delete_category(id){
            top.restoreSession();
            if(confirm(<?php echo xlj('Do you want to delete?'); ?>)){
                $.ajax({
                type: "POST",
                url: "ajax_code.php",
                dataType: "html",
                data: {
                     templateid: id,
                     source: "delete_category"
                },
                success: function(thedata){
                            if(thedata){
                                alert(<?php echo xlj('There are currently other users of the category you are trying to delete. Please contact them and ask them to delete it. Categories may not be deleted while in use. This Categories are currently used by'); ?> + "\n" + thedata);
                            }
                            else{
                                delete_full_category(id);
                            }
                            },
                error:function(){
                }
               });

               return;
            }
        }
        </script>
    </head>
    <body class="body_top">
    <form name="myform">
        <table align="center">
            <tr class="text reportTableHeadRow">
                <th><?php echo htmlspecialchars('Sl.No', ENT_QUOTES);?></th>
                <th><?php echo htmlspecialchars(xl('Category'), ENT_QUOTES);?></th>
                <th><?php echo htmlspecialchars(xl('Context'), ENT_QUOTES);?></th>
                <th><?php echo htmlspecialchars(xl('Creator'), ENT_QUOTES);?></th>
                <th><?php echo htmlspecialchars(xl('Delete'), ENT_QUOTES);?></th>
            </tr>
    <?php
    $i = 0;
    while ($row = sqlFetchArray($res)) {
        $context = sqlQuery("SELECT * FROM customlists WHERE cl_list_slno=?", [$row['cl_list_id']]);
        $i++;
        $class = (($class ?? '') == 'reportTableOddRow') ? 'reportTableEvenRow' : 'reportTableOddRow';
        echo "<tr class='text " . htmlspecialchars($class, ENT_QUOTES) . "'>";
        echo "<td>" . $i . "</td>";
        echo "<td>" . htmlspecialchars((string) $row['cl_list_item_long'], ENT_QUOTES) . "</td>";
        echo "<td>" . htmlspecialchars((string) $context['cl_list_item_long'], ENT_QUOTES) . "</td>";
        echo "<td>" . htmlspecialchars($row['fname'] . " " . $row['mname'] . " " . $row['lname'], ENT_QUOTES) . "</td>";
        echo "<td><a href=#>";
        echo "<img src='../../interface/pic/Delete.gif' border=0 title='Delete This Row' onclick=delete_category('" . htmlspecialchars((string) $row['cl_list_slno'], ENT_QUOTES) . "')>";
        echo "</a></td>";
        echo "</tr>";
    }
    echo "</table>";
    ?>
