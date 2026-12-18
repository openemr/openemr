<?php

/* +-----------------------------------------------------------------------------+
* Copyright 2016 matrix israel
* LICENSE: This program is free software; you can redistribute it and/or
* modify it under the terms of the GNU General Public License
* as published by the Free Software Foundation; either version 3
* of the License, or (at your option) any later version.
* This program is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
* GNU General Public License for more details.
* You should have received a copy of the GNU General Public License
* along with this program. If not, see
* http://www.gnu.org/licenses/licenses.html#GPL
*    @author  Dror Golan <drorgo@matrix.co.il>
* +------------------------------------------------------------------------------+
 *
 *
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
namespace Patientvalidation\Controller;

use Application\Listener\Listener;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use Patientvalidation\Model\PatientDataTable;

class PatientvalidationController extends BaseController
{
    private readonly Listener $listenerObject;

    /**
     * PatientvalidationController constructor.
     */
    public function __construct(private readonly PatientDataTable $PatientDataTable)
    {
        parent::__construct();
        $this->listenerObject = new Listener();
    }

    private function getAllRealatedPatients()
    {
        //Collect all of the data received from the new patient form
        $patientParams = $this->getRequestedParamsArray();
        $closeBeforeOpening = $patientParams["closeBeforeOpening"] ?? '';

        //clean the mf_
        foreach ($patientParams as $key => $item) {
                $keyArr = explode("mf_", (string) $key);
                $patientParams[$keyArr[1]] = $item;
                unset($patientParams[$key]);
        }


        $patientData = $this->getPatientDataTable()->getPatients($patientParams);


        if (isset($patientData)) {
            foreach ($patientData as $data) {
                if ($data['pubpid'] == $patientParams['pubpid']) {
                    return ["status" => "failed","list" => $patientData,"closeBeforeOpening" => $closeBeforeOpening];
                }
            }

            return ["status" => "ok","list" => $patientData,"closeBeforeOpening" => $closeBeforeOpening];
        }
    }
    /**
     * @return \Laminas\Stdlib\ResponseInterface the index action
     */

    public function indexAction()
    {
        if (!AclMain::aclCheckCore('patients', 'demo')) {
            AccessDeniedHelper::denyWithTemplate("ACL check failed for patients/demo: Patient validation", $this->listenerObject->z_xlt("Patient validation"));
        }

        $this->getJsFiles();
        $this->getCssFiles();
        $this->layout()->setVariable('jsFiles', $this->jsFiles);
        $this->layout()->setVariable('cssFiles', $this->cssFiles);
        $this->layout()->setVariable("title", $this->listenerObject->z_xlt("Patient validation"));
        $this->layout()->setVariable("translate", $this->translate);

         $relatedPatients =  $this->getAllRealatedPatients();



        return ["related_patients" => $relatedPatients['list'],"translate" => $this->translate,"closeBeforeOpening" => $relatedPatients['closeBeforeOpening'],"status" => $relatedPatients['status']];
    }
    /**
     * get instance of Patientvalidation
     *
     * @return array|object
     */
    private function getPatientDataTable()
    {

        return $this->PatientDataTable;
    }
}
