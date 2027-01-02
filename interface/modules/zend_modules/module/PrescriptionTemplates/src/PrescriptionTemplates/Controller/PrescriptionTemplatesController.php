<?php

/**
 * @package   OpenEMR
 * @author    Amiel Elboim <amielel@matrix.co.il>
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2018 Amiel Elboim <amielel@matrix.co.il>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace PrescriptionTemplates\Controller;

use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\ViewModel;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Rx\Prescription;

class PrescriptionTemplatesController extends AbstractActionController
{
    /**
     * Create html page for 'default' template (match also for pdf)
     */
    protected function getDefaultTemplate($id): ViewModel
    {
        $ids = preg_split('/::/', substr((string) $id, 1, strlen((string) $id) - 2), -1, PREG_SPLIT_NO_EMPTY);
        $prescriptions = [];
        $p = null;
        foreach ($ids as $id) {
            $p = new Prescription($id);

            $prescriptions[$p->provider->id] ??= [];

            $prescriptions[$p->provider->id][] = $p;
        }
        $patient = $p?->patient;

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $defaultHtml = new ViewModel(['patient' => $patient, 'prescriptions' => $prescriptions, 'langDir' => $session->get('language_direction')]);
        $defaultHtml->setTemplate("prescription-templates/default.phtml");

        return $defaultHtml;
    }
}
