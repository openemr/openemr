<?php

/**
 * C_HL7 Class.
 *
 * @package OpenEMR
 * @link    https://www.open-emr.org
 * @author Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2021 Stephen Waite <stephen.waite@cmsvt.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Hl7;

use OpenEMR\Core\Controller;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Hl7\ParserHl7V2;

class Hl7Controller extends Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->assign("STYLE", OEGlobalsBag::getInstance()->get('style'));
    }

    public function default_action(): string
    {
        return $this->fetch(OEGlobalsBag::getInstance()->get('template_dir') . "hl7/" . $this->template_mod . "_parse.html");
    }

    public function default_action_process()
    {
        $msg = '';
        if ($_POST['process'] == "true") {
            $msg = $_POST['hl7data'];
        }

        $hp = new ParserHl7V2($msg);
        $this->assign("hl7_array", $hp->parse());
        return;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(Hl7Controller::class, 'C_Hl7');
