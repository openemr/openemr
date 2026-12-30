<?php

/**
 * Implementation of the SignableIF interface for the Encounter
 * module.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://www.open-emr.org/wiki/index.php/OEMR_wiki_page OEMR
 * @author    Ken Chapple <ken@mi-squared.com>
 * @author    Medical Information Integration, LLC
 * @copyright Copyright (c) 2013 OEMR
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace ESign;

use OpenEMR\Core\OEGlobalsBag;

require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/DbRow/Signable.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/SignableIF.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Form/Factory.php';

class EncounterSignable extends DbRowSignable implements SignableIF
{
    public function __construct(private $_encounterId)
    {
        parent::__construct($this->_encounterId, 'form_encounter');
    }

    /**
     * Implementatinon of getData() for encounters.
     *
     * We get all forms under the encounter, and then get all the data
     * from the individual form tables.
     *
     * @see SignableIF::getData()
     */
    public function getData(): array
    {
        $encStatement = "SELECT F.id, F.date, F.encounter, F.form_name, F.form_id, F.pid, F.user, F.formdir FROM forms F ";
        $encStatement .= "WHERE F.encounter = ? ";
        $data = [];
        $res = sqlStatement($encStatement, [ $this->_encounterId ]);
        while ($encRow = sqlFetchArray($res)) {
            $formFactory = new FormFactory($encRow['id'], $encRow['formdir'], $this->_encounterId);
            $signable = $formFactory->createSignable();
            $data[] = $signable->getData();
        }

        return $data;
    }

    public function isLocked()
    {
        $locked = false;
        if (OEGlobalsBag::getInstance()->getBoolean('lock_esign_all')) {
            $locked = parent::isLocked();
        }

        return $locked;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(EncounterSignable::class, 'ESign\\Encounter_Signable');
