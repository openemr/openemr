<?php

/**
 * @package OpenEMR
 * @author  Amiel Elboim <amielel@matrix.co.il>
 * @link    https://www.open-emr.org
 * @copyright Copyright (c) 2018 Amiel Elboim <amielel@matrix.co.il>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace PrescriptionTemplates\Controller;

/**
 * Class HtmlTemplatesController
 * Here you can add custom html template for print prescription.
 * How to -
 * 1. create new action function (syntax <VIEW_NAME>Action) in this controller that load custom view
 * 2. in the 'globals settings' screen go to 'Rx' tab and save your action in the 'Name of zend template for html print' label
 *
 * @package PrescriptionTemplates\Controller
 */
class HtmlTemplatesController extends PrescriptionTemplatesController
{
    public function defaultAction()
    {
        $id = $this->params()->fromQuery('id');
        return $this->getDefaultTemplate($id);
    }
}
