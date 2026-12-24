<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Dror Golan <drorgo@matrix.co.il>
 * @copyright Copyright (c) 2016 matrix israel
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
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
