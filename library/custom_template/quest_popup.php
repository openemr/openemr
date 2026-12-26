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

$content = $_REQUEST['content'];
?>
<!DOCTYPE html>
<html>
    <head>
        <?php Header::setupHeader('opener'); ?>
        <script>
            function showWhereInTextarea() {
                opener.restoreSession();
                var textarea = document.getElementById('quest');
                start = textarea.value.indexOf("??");
                len = 2;
                if (textarea.setSelectionRange) {
                    textarea.setSelectionRange(parseInt(start), (parseInt(start) + parseInt(len)));
                } else {
                    var range = textarea.createTextRange();
                    range.collapse(true);

                    range.moveStart('character', parseInt(start));
                    range.moveEnd('character', parseInt(len));
                    range.select();
                }
                document.getElementById('quest').focus();
            }

            function replace_quest(val) {
                opener.restoreSession();
                var textarea = document.getElementById('quest').value;
                textarea = textarea.replace(/\?\?/i, val);
                document.getElementById('quest').value = textarea;
            }

            function save_this() {
                opener.restoreSession();
                var textFrom = document.getElementById('quest').value;
                if (window.opener.updateEditorContent) {
                    window.opener.updateEditorContent(textFrom);
                } else {
                    alert(xl("A system error occurred in updating your content. Please try again. If the problem persists, please contact the system administrator."));
                    console.error("updateEditorContent not found in parent window");
                }
                window.close();
            }
        </script>
    </head>
    <body class="body_top" onload="showWhereInTextarea()">
        <table>
            <tr class="text">
                <td>
                    <?php
                    $res = sqlStatement("SELECT * FROM list_options WHERE list_id = 'nation_notes_replace_buttons' AND activity = 1 ORDER BY seq");
                    while ($row = sqlFetchArray($res)) {
                        ?>
                    <a href="#" onclick="replace_quest('<?php echo htmlspecialchars((string) $row['option_id'], ENT_QUOTES);?>')" class="btn btn-primary"><span><?php echo htmlspecialchars((string) $row['title'], ENT_QUOTES);?></span></a>
                        <?php
                    }
                    ?>
                </td>
            </tr>
            <tr class="text">
                <td>
                <textarea name="quest" id="quest" rows="12" cols="70"><?php echo htmlspecialchars((string) $content, ENT_QUOTES);?></textarea>
                </td>
            </tr>
            <tr>
                <td colspan="2" align="center">
                    <input type="button" name="save" value="<?php echo htmlspecialchars(xl('Save'), ENT_QUOTES);?>" onclick="save_this()">
                    <input type="button" name="cancel" value="<?php echo htmlspecialchars(xl('Cancel'), ENT_QUOTES);?>" onclick="javascript:window.close()">
                </td>
            </tr>
        </table>

    </body>
</html>
