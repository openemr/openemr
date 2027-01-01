<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ensoftek
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Cqm;

 // This program implements the XML Writer to generate PQRI 2009 XML.


use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;

class PQRIXml extends XmlWriterOemr
{
    public function __construct($indent = '  ')
    {
        parent::__construct($indent);
    }

    public function open_submission()
    {

        $this->push('submission', ['type' => 'PQRI-REGISTRY', 'option' => 'payment',
           'xmlns:xsi' => 'http://www.w3.org/2001/XMLSchema-instance', 'xsi:noNamespaceSchemaLocation' => 'Registry_Payment.xsd']);
    }

    public function close_submission()
    {
        $this->pop();
    }


    public function add_file_audit_data()
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $res = sqlQuery("select * from users where username=?", [$session->get('authUser')]);


        $this->push('file_audit_data');
        $this->element('create-date', date("m-d-Y"));
        $this->element('create-time', date("H:i"));
        $this->element('create-by', $res["fname"] . ' ' . $res["lname"]);
        $this->element('version', '1.0');
        $this->element('file-number', '1');
        $this->element('number-of-files', '1');
        $this->pop();
    }

    public function add_registry($submission_method)
    {

        $this->push('registry');
        $this->element('registry-name', OEGlobalsBag::getInstance()->getString('pqri_registry_name'));
        $this->element('registry-id', OEGlobalsBag::getInstance()->getString('pqri_registry_id'));
        $this->element('submit-method', $submission_method);
        $this->pop();
    }

    public function add_measure_group_stats($arrStats)
    {
        $this->push('measure-group-stat');

        foreach ($arrStats as $key => $value) {
            $this->element($key, $value);
        }

        $this->pop();
    }

    public function add_pqri_measures($arrStats)
    {
        $this->push('pqri-measure');

        foreach ($arrStats as $key => $value) {
            $this->element($key, $value);
        }

        $this->pop();
    }


    public function open_provider($arrStats)
    {
        $this->push('provider');

        foreach ($arrStats as $key => $value) {
            $this->element($key, $value);
        }
    }

    public function close_provider()
    {
        $this->pop();
    }

    public function open_measure_group($id)
    {
        $this->push('measure-group', ['ID' => $id]);
    }

    public function close_measure_group()
    {
        $this->pop();
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(PQRIXml::class, 'PQRIXml');
