<?php

/**
 * Contains all the methods for creation of ESign object
 * components for the Encounter module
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

require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/FactoryIF.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Encounter/Configuration.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Encounter/Signable.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Encounter/Button.php';
require_once OEGlobalsBag::getInstance()->getSrcDir() . '/ESign/Encounter/Log.php';

class EncounterFactory implements FactoryIF
{
    public function __construct(protected $_encounterId)
    {
    }

    public function createConfiguration(): ConfigurationIF
    {
        return new EncounterConfiguration();
    }

    public function createSignable(): SignableIF
    {
        return new EncounterSignable($this->_encounterId);
    }

    public function createButton(): ButtonIF
    {
        return new EncounterButton($this->_encounterId);
    }

    public function createLog(): LogIF
    {
        return new EncounterLog($this->_encounterId);
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(EncounterFactory::class, 'ESign\\Encounter_Factory');
