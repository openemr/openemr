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

use OpenEMR\Core\Header;

$list_id = $_REQUEST['list_id'];
?>
<html>
    <head>
        <?php Header::setupHeader(); ?>
        <script>
        function add_template(){
                top.restoreSession();
                len = document.getElementById('provider').options.length;
                sel_len=0;
                val="";
                for(i=0;i<len;i++){
                   if(document.getElementById('provider').options[i].selected==true){
                    sel_len++;
                    val+=document.getElementById('provider').options[i].value+"|";
                   }
                }
                if(sel_len>0){
                $.ajax({
                type: "POST",
                url: "ajax_code.php",
                dataType: "html",
                data: {
                     list_id: <?php echo js_escape($list_id); ?>,
                     multi: val,
                     source: "save_provider"
                },
                async: false,
                success: function(thedata){

                            },
                error:function(){
                    alert("fail");
                }
                });
                dlgclose();
                return;
                }
                else{
                    alert(<?php echo xlj('You should select at least one Provider');?>);
                }

        }
        </script>
    </head>
    <body class="body_top">
        <form >
            <table>
                <tr class="text">
                    <td>
                        <select multiple name="provider[]" id="provider" size="5">
                            <?php
                            $query = "SELECT id, lname, fname FROM users WHERE authorized = 1 AND username != '' " .
                                    "AND active = 1 AND ( info IS NULL OR info NOT LIKE '%Inactive%' ) ORDER BY lname, fname";
                            $res = sqlStatement($query);
                            $sel_query = "SELECT tu_user_id FROM template_users WHERE tu_template_id=?";
                            $row_sel = sqlQuery($sel_query, [$list_id]);
                            while ($row = sqlFetchArray($res)) {
                                foreach ($row_sel as $value) {
                                    $sel = $value == $row['id'] ? "selected" : '';
                                }
                                echo "<option value='" . attr($row['id']) . "' $sel>" . text($row['lname'] . "," . $row['fname']) . "</option>";
                            }
                            ?>
                        </select>
                    </td>
                    <td>
                    <a href="#" onclick="add_template()" class="btn btn-primary"><span><?php echo xlt('Save');?></span></a>
                    </td>
                </tr>
            </table>
        </form>
    </body>
</html>
