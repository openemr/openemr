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

?>
<html>
    <head>
        <?php Header::setupHeader(); ?>
    </head>
    <body class="body_top">
        <form>
            <table>
                <tr class="text">
                    <td>
                        <input type="text" name="saveas" id="saveas">
                    </td>
                    <td>
                        <a href="#" class="btn btn-primary"><span><?php echo htmlspecialchars(xl('OK'), ENT_QUOTES);?></span></a>
                    </td>
                </tr>
            </table>
        </form>
    </body>
</html>
