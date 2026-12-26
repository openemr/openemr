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
        <?php Header::setupHeader('opener'); ?>
        <script>
        function add_template(){
            top.restoreSession();
            mainform=window.opener.opener.document;
            if(document.getElementById('template_name').value){
                len = document.getElementById('multi_context').options.length;
                sel_len=0;
                val="";
                for(i=0;i<len;i++){
                   if(document.getElementById('multi_context').options[i].selected==true){
                    sel_len++;
                    val+=document.getElementById('multi_context').options[i].value+"|";
                   }
                }
                if(sel_len>0){
                $.ajax({
                type: "POST",
                url: "ajax_code.php",
                dataType: "html",
                data: {
                     templateid: document.getElementById('template_name').value,
                     list_id: <?php echo js_escape($list_id);?>,
                     multi: val,
                     source: "add_template"
                },
                async: false,
                success: function(thedata){
                        if(thedata=="Fail"){
                            alert(document.getElementById('template_name').value + " " + <?php echo xlj('already exists'); ?>);
                            return false;
                        }
                        else{
                            mainform.getElementById('templateDD').innerHTML = thedata;
                            alert(<?php echo xlj('Successfully added category'); ?> + " " + document.getElementById('template_name').value);
                            //window.opener.opener.location.reload();
                            dlgclose();
                        }
                            },
                error:function(){

                }
                });
                }
                else{
                    alert(<?php echo xlj('You should select at least one context'); ?>);
                }
            }
            else{
                alert(<?php echo xlj('Category name is empty'); ?>);
                return false;
            }
        }
        </script>
    </head>
    <body class="body_top">
        <form >
            <table>
                <tr class="text">
                    <td>
                        <select multiple name="multi_context[]" id="multi_context" size="5">
                            <?php
                            $res = sqlStatement("SELECT * FROM customlists WHERE cl_list_type=2 AND cl_deleted=0");
                            while ($row = sqlFetchArray($res)) {
                                echo "<option value='" . htmlspecialchars((string) $row['cl_list_id'], ENT_QUOTES) . "'>" . htmlspecialchars((string) $row['cl_list_item_long'], ENT_QUOTES) . "</option>";
                            }
                            ?>
                        </select>
                    </td>
                    <td>
                    <input type="text" name="template_name" id="template_name">
                    </td>
                    <td>
                    <a href="#" onclick="add_template()" class="btn btn-primary"><span><?php echo htmlspecialchars(xl('ADD'), ENT_QUOTES);?></span></a>
                    </td>
                </tr>
            </table>
        </form>
    </body>
</html>
